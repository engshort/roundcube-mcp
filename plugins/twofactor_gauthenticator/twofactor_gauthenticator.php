<?php

/**
 * Two-factor Google Authenticator for RoundCube
 *
 * This RoundCube plugin adds the 2-step verification(OTP) to the login proccess
 *
 * @version 2.2.0
 * @author Alexandre Espinosa <aemenor@gmail.com>
 *
 * Some ideas and code: Ricardo Signes <rjbs@cpan.org>, Ricardo Iván Vieitez Parra (https://github.com/corrideat), Justin Buchanan (https://github.com/jusbuc2k)
 * 	, https://github.com/pokrface, Peter Tobias, Víctor R. Rodríguez Domínguez (https://github.com/vrdominguez), etc.
 * Date: 2013-11-30
 */
require_once __DIR__ . '/PHPGangsta/GoogleAuthenticator.php';

require_once __DIR__ . '/CIDR.php';

require_once __DIR__ . '/Passkeys.php';

class twofactor_gauthenticator extends rcube_plugin
{
    private const ACTION = 'plugin.twofactor_gauthenticator-auth';
    private const SETTINGS = 'plugin.twofactor_gauthenticator';
    private bool $canManage = false;

    public function init()
    {
        $app = rcmail::get_instance();
        $this->load_config();
        $file = RCUBE_CONFIG_DIR . 'mcpcube-2fa-enabled';
        $name = (string) $app->user->get_username();
        $this->canManage = !empty($app->user->ID) && trim($name) !== ''
            && class_exists('mcpcube_policy') && mcpcube_policy::onOrigin()
            && is_readable($file) && (mcpcube_policy::allUsers()
                || in_array($name, file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], true))
            && $this->__pluginAllowedByConfig();

        $this->add_hook('login_after', [$this, 'login_after']);
        $this->add_hook('ready', [$this, 'ready']);
        if (!$this->canManage) {
            return;
        }

        $this->add_texts('localization/', true);
        $strings = require __DIR__ . '/security-text.php';
        $app->load_language($_SESSION['language'], ['twofactor_gauthenticator.security'=>$strings['security']]);
        $this->add_hook('settings_actions', function ($args) {
            $args['actions'][] = ['action'=>self::SETTINGS, 'type'=>'link', 'class'=>'twofactor_gauthenticator',
                'label'=>'twofactor_gauthenticator.security', 'title'=>'twofactor_gauthenticator.security'];
            return $args;
        });
        $this->register_action('twofactor_gauthenticator', [$this, 'settings']);
        $this->register_action(self::SETTINGS . '-checkcode', [$this, 'checkCode']);
    }

    public function ready(array $args): array
    {
        // Roundcube has already performed its CSRF check. Only the challenge endpoint
        // and the legacy TOTP submission may run before the second factor completes.
        if ($args['task'] === 'settings' && $args['action'] === self::ACTION) {
            $this->handle();
        }
        if ($this->hasActiveFactor() && !$this->__is2FAFresh()) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $args['task'] === 'mail' && !$args['action']
                && isset($_SESSION['twofactor_gauthenticator_login'], $_POST['_code_2FA'])) {
                $code = (string) $_POST['_code_2FA'];
                if (!$this->__isLockedOut() && $this->validCode($code, $this->__get2FAconfig()['secret'])) {
                    $this->verified('totp');
                    header('Location: ?_task=mail');
                    exit;
                }
                $this->__registerFailedAttempt();
            }
            $this->__exitSession();
        }
        return $args;
    }

    public function login_after($args)
    {
        unset($_SESSION['mcpcube_verified_user'], $_SESSION['twofactor_gauthenticator_2FA_login'],
            $_SESSION['mcpcube_pending_factor'], $_SESSION['roundcube_webauthn'], $_SESSION['rc_factor_method'],
            $_SESSION['rc_setup'], $_SESSION['rc_factor_time']);
        $_SESSION['twofactor_gauthenticator_login'] = time();
        if ($this->hasActiveFactor()) {
            $this->screen('login', $this->clientName());
        }
        return $args;
    }

    private function clientName(): string
    {
        return class_exists('mcpcube_session') ? mcpcube_session::pendingClient() : '';
    }

    public function settings(): void
    {
        $this->screen('settings', $this->clientName());
    }

    public function screen(string $mode, string $client = ''): void
    {
        $app = rcmail::get_instance();
        $login = $mode === 'login';
        if (!$login && !$this->canManage && !$this->hasActiveFactor()) {
            http_response_code(403);
            exit;
        }
        header('Cache-Control: no-store');
        $this->api->include_stylesheet('mcpcube/assets/access.css');
        $this->include_script('qrcode.min.js');
        $this->include_script('twofactor_gauthenticator.js');
        $this->add_texts('localization/', true);
        $text = require __DIR__ . '/security-text.php';
        $prefs = $this->__get2FAconfig();
        $active = $this->hasActiveFactor();
        $keys = [];
        $available = $this->onOrigin() && is_file(__DIR__ . '/vendor/autoload.php');
        if ($active && $available) {
            try {
                foreach ($this->passkeys()->keys() as $id => $row) {
                    $keys[] = ['id'=>$id, 'label'=>$row['label'], 'created'=>(int)$row['created_at'],
                        'last'=>(int)$row['last_used']];
                }
            } catch (Throwable $e) {
                $available = false;
            }
        }
        $app->output->set_pagetitle($text[$mode === 'settings' ? 'security' : 'verify']);
        $data = ['mode'=>$mode, 'active'=>$active, 'account'=>$app->user->get_username(),
            'client'=>$client, 'available'=>$available, 'keys'=>$login ? [] : $keys,
            'hasKeys'=>(bool)$keys, 'remaining'=>count($prefs['recovery_codes'] ?? []),
            'token'=>$app->get_request_token(), 'texts'=>$text,
            'endpoint'=>$app->url(['_task'=>'settings','_action'=>self::ACTION]),
            'agents'=>$this->onOrigin() && mcpcube_policy::allowed($app->user->get_username())
                ? $app->url(['_task'=>'settings','_action'=>'plugin.mcpcube-agents']) : ''];
        $body = '<section class="rc-security" id="rc-security" data-auth="'
            . htmlspecialchars(json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
            . '"></section>';
        if ($login) {
            $this->add_hook('loginform_content', static function ($form) use ($body) {
                $form['inputs'] = $form['buttons'] = [];
                $form['hidden'] = [$body];
                return $form;
            });
            $app->output->send('login');
        } else {
            $this->register_handler('plugin.body', static fn() => $body);
            $app->output->send('plugin');
        }
        exit;
    }

    private function onOrigin(): bool
    {
        return class_exists('mcpcube_policy') && mcpcube_policy::onOrigin();
    }

    private function passkeys(): RoundcubePasskeys
    {
        if (!$this->onOrigin()) {
            throw new RuntimeException('Unexpected origin');
        }
        return new RoundcubePasskeys(mcpcube_policy::origin(), $this->__get2FAconfig()['secret']);
    }

    private function verified(string $method): void
    {
        $this->__clearFailedAttempts();
        unset($_SESSION['roundcube_webauthn'], $_SESSION['mcpcube_verified_user']);
        $_SESSION['twofactor_gauthenticator_2FA_login'] = $_SESSION['rc_factor_time'] = time();
        $_SESSION['rc_factor_method'] = $method;
        if ($method !== 'recovery') {
            $_SESSION['mcpcube_verified_user'] = (int) rcmail::get_instance()->user->ID;
        }
    }

    private function validCode(string $code, string $secret): bool
    {
        return preg_match('/^[0-9]{6}$/D', $code) && (new PHPGangsta_GoogleAuthenticator())->verifyCode($secret, $code, 2);
    }

    private function reply(array $data = [], int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data + ['ok'=>$status === 200], JSON_THROW_ON_ERROR);
        exit;
    }

    private function fail(): never
    {
        $delay = $this->__registerFailedAttempt();
        if (!$this->__isLockedOut()) {
            // A read-only log directory must not allow unlimited retries in this session.
            $this->__exitSession();
        }
        header('Retry-After: ' . $delay);
        $this->reply(['error'=>'invalid'], 403);
    }

    private function handle(): never
    {
        $app = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$_POST || !$app->check_request(rcube_utils::INPUT_POST)
            || !$app->user->ID || (int)$app->user->ID !== (int)($_SESSION['user_id'] ?? 0)
            || empty($_SESSION['password']) || empty($_SESSION['twofactor_gauthenticator_login'])) {
            $this->reply([], 403);
        }
        $op = rcube_utils::get_input_string('op', rcube_utils::INPUT_POST);
        if ($op === 'cancel') {
            $app->kill_session();
            $this->reply(['redirect'=>'./']);
        }
        $active = $this->hasActiveFactor();
        $pending = $active && !$this->__is2FAFresh();
        $code = trim(rcube_utils::get_input_string('code', rcube_utils::INPUT_POST) ?? '');
        if ($this->__isLockedOut()) {
            $this->reply(['error'=>'locked'], 429);
        }
        try {
            if ($active && in_array($op, ['totp','recovery','assert-start','assert-finish'], true)) {
                if ($op === 'totp') {
                    if (!$this->validCode($code, $this->__get2FAconfig()['secret'])) {
                        $this->fail();
                    }
                    $this->verified('totp');
                } elseif ($op === 'recovery') {
                    if (!$pending || !$this->consume(strtoupper($code))) {
                        $this->fail();
                    }
                    $this->verified('recovery');
                } else {
                    $purpose = $pending ? 'login' : 'verify';
                    if ($op === 'assert-start') {
                        $this->reply(['options'=>$this->passkeys()->begin($purpose)]);
                    }
                    $this->passkeys()->finish($purpose, (string)($_POST['credential'] ?? ''), '');
                    $this->verified('passkey');
                }
                $this->reply(['redirect'=>$pending ? $app->url(['_task'=>'mail']) : '']);
            }
            if ($pending || !$this->canManage) {
                $this->reply([], 403);
            }
            $this->manage($op, $code, $active);
        } catch (Throwable $e) {
            if ($op === 'assert-finish') {
                $this->fail();
            }
            $this->reply(['error'=>'failed'], 400);
        }
    }

    private static function randomCode(int $length): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $code = '';
        for ($i=0; $i<$length; ++$i) {
            $code .= $alphabet[random_int(0, 31)];
        }
        return $code;
    }

    private function manage(string $op, string $code, bool $active): never
    {
        $app = rcmail::get_instance();
        $recovery = ($_SESSION['rc_factor_method'] ?? '') === 'recovery';
        if ($active && (($_SESSION['rc_factor_time'] ?? 0) < time()-300
            || ($_SESSION['rc_factor_time'] ?? 0) !== ($_SESSION['twofactor_gauthenticator_2FA_login'] ?? null)
            || ($recovery && !in_array($op, ['setup','activate'], true)))) {
            $this->reply(['error'=>'reauth'], 403);
        }
        $prefs = $this->__get2FAconfig();
        if ($op === 'setup') {
            $secret = self::randomCode(32);
            $_SESSION['rc_setup'] = [(int)$app->user->ID, $secret, time()+300, $prefs['secret'] ?? null];
            $this->reply(['secret'=>$secret]);
        }
        if ($op === 'activate') {
            $setup = $_SESSION['rc_setup'] ?? [];
            if (($setup[0] ?? 0) !== (int)$app->user->ID || $setup[2] <= time()
                || $setup[3] !== ($prefs['secret'] ?? null) || !$this->validCode($code, $setup[1])) {
                $this->fail();
            }
            unset($_SESSION['rc_setup']);
            if ($active) {
                $this->passkeys()->clear();
            }
            $prefs = ['secret'=>$setup[1], 'activate'=>true];
        } elseif (!$active) {
            $this->reply([], 403);
        }
        if ($op === 'activate' || $op === 'regenerate') {
            $codes = [];
            while (count($codes) < 4) {
                $codes[self::randomCode(10)] = true;
            }
            $prefs['recovery_codes'] = array_map('strval', array_keys($codes));
            if (!$this->__set2FAconfig($prefs)) {
                $this->reply([], 500);
            }
            if ($op === 'activate') {
                $this->verified('totp');
            }
            $this->reply(['codes'=>$prefs['recovery_codes']]);
        }
        if ($op === 'disable') {
            $this->passkeys()->clear();
            if (!$this->__set2FAconfig(['activate'=>false])) {
                $this->reply([], 500);
            }
            $app->kill_session();
            $this->reply(['redirect'=>'./']);
        }
        $id = (string)($_POST['id'] ?? '');
        $label = trim((string)($_POST['label'] ?? ''));
        if (in_array($op, ['register-finish','rename'], true)
            && ($label === '' || mb_strlen($label) > 80 || preg_match('/[[:cntrl:]]/', $label))) {
            $this->reply([], 400);
        }
        $passkeys = $this->passkeys();
        switch ($op) {
            case 'register-start':
                $this->reply(['options'=>$passkeys->begin('register')]);
            case 'register-finish':
                $passkeys->finish('register', (string)($_POST['credential'] ?? ''), $label);
                break;
            case 'rename':
            case 'remove':
                $passkeys->edit($id, $op === 'rename' ? $label : null);
                break;
            default:
                $this->reply([], 400);
        }
        $this->reply();
    }

    private function consume(string $code): bool
    {
        $app = rcmail::get_instance();
        $db = $app->get_dbh();
        if (!$db->startTransaction()) {
            return false;
        }
        try {
            $users = $db->table_name('users', true);
            $row = $db->fetch_assoc($db->query("SELECT preferences FROM $users WHERE user_id=? FOR UPDATE", $app->user->ID));
            // Reject a concurrent preference change instead of restoring an already spent code.
            if (!$row || $row['preferences'] !== $app->user->data['preferences']) {
                return false;
            }
            $prefs = $this->__get2FAconfig();
            if (!in_array($code, $prefs['recovery_codes'] ?? [], true)) {
                return false;
            }
            $prefs['recovery_codes'] = array_values(array_diff($prefs['recovery_codes'], [$code]));
            $saved = $this->__set2FAconfig($prefs) && $db->endTransaction();
            return $saved;
        } finally {
            if (empty($saved)) {
                $db->rollbackTransaction();
            }
        }
    }

    public function __pluginAllowedByConfig()
    {
        $rcmail = rcmail::get_instance();

        $this->load_config();

        // users allowed to use plugin (not showed for others!).
        //	-- From config.inc.php file.
        //  -- You can use regexp: admin.*@domain.com
        $users = $rcmail->config->get('users_allowed_2FA');
        if (is_array($users)) {		// exists "users" from config.inc.php
            foreach ($users as $u) {
                if (isset($rcmail->user->data['username'])) {
                    preg_match("/$u/", $rcmail->user->data['username'], $matches);

                    if (isset($matches[0])) {
                        return true;
                    }
                }
            }

            // not allowed for all, except explicit
            return false;
        }

        // by default, all users have plugin activated
        return true;
    }

    public function checkCode()
    {
        $app = rcmail::get_instance();
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        if (empty($app->user->ID) || $_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST)
            || !$app->check_request(rcube_utils::INPUT_POST)) {
            http_response_code(403);
            exit;
        }
        unset($_SESSION['mcpcube_pending_factor']);
        $code = rcube_utils::get_input_string('code', rcube_utils::INPUT_POST);
        $secret = rcube_utils::get_input_string('secret', rcube_utils::INPUT_POST);

        // EMENDA 4: an explicit secret is required. Never verify against the real stored
        // secret (that would turn this endpoint into a verification oracle for tests).
        if (!preg_match('/^[A-Z2-7]{16,64}$/D', $secret) || !preg_match('/^[0-9]{6}$/D', $code)) {
            echo $this->gettext('code_ko');
            exit;
        }

        // EMENDA 4: while blocked, never return a verdict — wait the remaining block, then ko.
        if ($this->__isLockedOut()) {
            $this->__waitSeconds($this->__blockedRemaining());
            echo $this->gettext('code_ko');
            exit;
        }

        if ($this->validCode($code, $secret)) {
            $_SESSION['mcpcube_pending_factor'] = [(int) $app->user->ID, hash('sha256', $secret), time() + 300];
            $this->__clearFailedAttempts();
            echo $this->gettext('code_ok');
        } else {
            $wait = $this->__registerFailedAttempt();
            $this->__waitSeconds($wait);
            echo $this->gettext('code_ko');
        }
        exit;
    }

    //------------- private methods

    /**
     * Returns true if $ip matches any entry in the trusted-proxy list.
     * Malformed entries never match (CIDR::match returns false for them) => fail closed.
     */
    private function __isTrustedProxy($ip, array $trusted): bool
    {
        foreach ($trusted as $entry) {
            if (CIDR::match($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve the client IP for the whitelist decision and the rate-limit key.
     * Default: REMOTE_ADDR (the real TCP peer) only. X-Forwarded-For is parsed ONLY
     * when the direct peer REMOTE_ADDR is itself a configured trusted proxy, and then
     * only the first untrusted hop (scanning from the proxy-nearest side) is used.
     */
    private function __getClientIP(): string
    {
        $rcmail  = rcmail::get_instance();
        $remote  = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $trusted = $rcmail->config->get('twofactor_trusted_proxies', array());

        if (is_array($trusted) && count($trusted) > 0 && $this->__isTrustedProxy($remote, $trusted)) {
            $xff = filter_input(INPUT_SERVER, 'HTTP_X_FORWARDED_FOR');
            if (is_string($xff) && $xff !== '') {
                $hops = array_map('trim', explode(',', $xff));
                // scan RIGHT->LEFT: the rightmost hop is the trusted proxy's immediate peer.
                // The first hop that is NOT itself a trusted proxy is the originating client.
                // A client-supplied leading (left) value is therefore never used unless every
                // hop to its right is a proxy we explicitly trust.
                for ($i = count($hops) - 1; $i >= 0; $i--) {
                    if ($hops[$i] === '') {
                        continue;
                    }
                    if (!$this->__isTrustedProxy($hops[$i], $trusted)) {
                        // Never trust an unvalidated/malformed forwarded value; CIDR::match
                        // is the final arbiter, and it returns false for a malformed IP (default deny).
                        return $hops[$i];
                    }
                }
            }
        }
        return $remote;
    }

    /**
     * Shared freshness invariant: 2FA is complete only when the 2FA login marker is set
     * and >= the password-auth login marker. Isset-guarded for PHP 8 (no undefined-key warnings).
     */
    private function __is2FAFresh(): bool
    {
        if (!isset($_SESSION['twofactor_gauthenticator_login'])) {
            return false;
        }
        if (!isset($_SESSION['twofactor_gauthenticator_2FA_login'])) {
            return false;
        }
        $login = $_SESSION['twofactor_gauthenticator_login'];
        $verified = $_SESSION['twofactor_gauthenticator_2FA_login'];
        return (int)($_SESSION['user_id'] ?? 0) === (int)rcmail::get_instance()->user->ID
            && is_int($login) && is_int($verified) && !empty($_SESSION['login_time'])
            && $login >= $_SESSION['login_time'] - 1 && $verified >= $login;
    }

    /**
     * Composite rate-limit key: the canonical resolver IP (no attacker-controllable header)
     * plus the authenticated username.
     */
    private function __clientFailureKey(): string
    {
        $rcmail   = rcmail::get_instance();
        $ip       = $this->__getClientIP();
        $username = $rcmail->user->data['username'] ?? '';
        return md5($ip . '|' . $username);
    }

    /**
     * Incremental wait (seconds) applied after the N-th accumulated failure (level N).
     * Reads `twofactor_lockout_delays` (default [1,2,5,20,60,300,600]); non-array or empty
     * -> default. Each value is clamped to >= 1; levels beyond the array length use the LAST
     * value.
     */
    private function __failureDelay(int $level): int
    {
        $rcmail = rcmail::get_instance();
        $delays = $rcmail->config->get('twofactor_lockout_delays', array(1, 2, 5, 20, 60, 300, 600));
        if (!is_array($delays) || empty($delays)) {
            $delays = array(1, 2, 5, 20, 60, 300, 600);
        }
        $idx = min($level, count($delays)) - 1;
        return max(1, (int) $delays[$idx]);
    }

    /**
     * Path to the per-key JSON fail-state file at {log_dir}/twofactor_gauth_fail_{md5key}.json.
     * Returns null (silent degrade: logout-on-failure still enforced by callers) when log_dir
     * is unset, missing, or not writable.
     */
    private function __failStatePath(string $key): ?string
    {
        $rcmail  = rcmail::get_instance();
        $log_dir = (string) $rcmail->config->get('log_dir');
        if ($log_dir === '' || !is_dir($log_dir) || !is_writable($log_dir)) {
            return null;   // cannot persist: logout-on-failure still enforced by callers
        }
        return rtrim($log_dir, '/') . '/twofactor_gauth_fail_' . $key . '.json';
    }

    /**
     * Read the per-key JSON fail state. Returns null if the file is missing, unreadable,
     * or does not decode to an array.
     */
    private function __readFailState(string $key): ?array
    {
        $path = $this->__failStatePath($key);
        if (!$path || !is_file($path)) {
            return null;
        }
        $data  = @file_get_contents($path);
        $state = $data !== false ? json_decode($data, true) : null;
        return is_array($state) ? $state : null;
    }

    /**
     * Write the per-key JSON fail state (locked exclusive write). Silent if log_dir unusable.
     */
    private function __writeFailState(string $key, array $state): void
    {
        $path = $this->__failStatePath($key);
        if ($path) {
            @file_put_contents($path, json_encode($state), LOCK_EX);
        }
    }

    /**
     * Remove the per-key JSON fail state file, if present.
     */
    private function __removeFailState(string $key): void
    {
        $path = $this->__failStatePath($key);
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Record a failed 2FA attempt in the persistent per-key JSON state file keyed by
     * (IP, username). State: ['level' => int, 'last' => int, 'blocked_until' => int].
     * Resets the level to 0 if the last failure is older than `twofactor_lockout` (default
     * 900), increments the level, and sets the blocked window to now + __failureDelay(level).
     * NO eviction here: the caller owns teardown. Degrades silently if log_dir is unusable.
     */
    private function __registerFailedAttempt(): int   // returns the applied wait (seconds)
    {
        $rcmail  = rcmail::get_instance();
        $key     = $this->__clientFailureKey();
        $lockout = (int) $rcmail->config->get('twofactor_lockout', 900);
        $now     = time();

        $state = $this->__readFailState($key);
        $level = (int) ($state['level'] ?? 0);
        if (($state['last'] ?? 0) > 0 && ($now - $state['last']) > $lockout) {
            $level = 0;                                // stale counter -> reset before counting
        }

        $level++;
        $blocked_until = $now + $this->__failureDelay($level);
        $this->__writeFailState($key, array(
            'level'         => $level,
            'last'          => $now,
            'blocked_until' => $blocked_until,
        ));
        return max(0, $blocked_until - $now);
    }

    /**
     * True only while the (IP, username) is blocked: a non-stale state array exists and
     * `blocked_until` is in the future. Returns false if there is no state file, no state
     * array, or the state is stale (last failure older than `twofactor_lockout`).
     */
    private function __isLockedOut(): bool
    {
        return $this->__blockedRemaining() > 0;
    }

    /**
     * Seconds still blocked for the current (IP, username); 0 when no state, stale, or expired.
     */
    private function __blockedRemaining(): int
    {
        $rcmail = rcmail::get_instance();
        $state  = $this->__readFailState($this->__clientFailureKey());
        if (!is_array($state)) {
            return 0;
        }
        if (($state['last'] ?? 0) > 0 && (time() - $state['last']) > (int) $rcmail->config->get('twofactor_lockout', 900)) {
            return 0;                                  // stale -> not blocked
        }
        return max(0, (int) ($state['blocked_until'] ?? 0) - time());
    }

    /**
     * Physical (felt) wait: block the HTTP response for $seconds. Capped at 600s (the scale
     * maximum) so a single request can never hang longer than the longest configured delay.
     */
    private function __waitSeconds(int $seconds): void
    {
        $seconds = min(max(0, $seconds), 600);
        if ($seconds > 0) {
            usleep($seconds * 1000000);
        }
    }

    /**
     * Reset the failed-attempt counter for the current (IP, username) composite on success
     * by removing the per-key JSON fail-state file.
     */
    private function __clearFailedAttempts(): void
    {
        $this->__removeFailState($this->__clientFailureKey());
    }

    /**
/**
     * Clear the plugin 30-day "remember me" cookie (name derived identically to __cookie()).
     */
    private function __clearRememberMeCookie(): void
    {
        $rcmail   = rcmail::get_instance();
        $username = $rcmail->user->data['username'] ?? null;
        if (!$username) {
            return;
        }
        $name = hash_hmac('md5', $username, $rcmail->config->get('des_key'));
        rcube_utils::setcookie($name, '-del-', time() - 60);
    }

    private function __exitSession()
    {
        $rcmail = rcmail::get_instance();

        // 1. Clear the plugin remember-me cookie (needs username/secret-derived name) first.
        $this->__clearRememberMeCookie();

        // 2. Full server-side teardown via the Roundcube API (rcmail.php ~1007):
        //    rcmail::kill_session() -> rcube_session::kill() (rcube_session.php ~410) which
        //    destroys the stored session, invalidates the session ID (cannot be resumed),
        //    clears the Roundcube session cookie, and resets $_SESSION to language+temp.
        $rcmail->kill_session();

        // 3. Belt-and-suspenders: drop the plugin markers explicitly. The V-1 failure
        //    counter lives in the per-key JSON state file in log_dir (NOT in $_SESSION)
        //    and MUST survive this teardown to keep rate-limiting across logins.
        unset($_SESSION['twofactor_gauthenticator_login']);
        unset($_SESSION['twofactor_gauthenticator_2FA_login']);

        // 4. UI courtesy redirect only. Teardown already happened server-side; the redirect is
        //    not the destruction mechanism and needs no request token here.
        header('Location: ?_task=login');
        exit;
    }

    public function hasActiveFactor(): bool
    {
        $current = $this->__get2FAconfig();
        return !empty($current['activate']) && !empty($current['secret']);
    }

    private function __get2FAconfig()
    {
        $rcmail = rcmail::get_instance();
        $user = $rcmail->user;

        $arr_prefs = $user->get_prefs();
        $data = $arr_prefs['twofactor_gauthenticator'] ?? array();
        //decrypt
        if (!is_array($data) && $rcmail->config->get('twofactor_pref_encrypt'))
        {
            $cdata = json_decode($rcmail->decrypt($data));
            if ($cdata == null)
            {
                http_response_code(503);
                exit('Unable to read two-factor settings. Contact support.');
            }
            $data = (array)$cdata;
        }
        return $data;
    }

    // we can set array to NULL to remove
    private function __set2FAconfig($data)
    {
        $rcmail = rcmail::get_instance();
        $user = $rcmail->user;

        $arr_prefs = $user->get_prefs();
        if ($data['activate'] != true) {
            // if deactivated, remove all data (secret was still generated and couldn't be removed)
            $data = array();
        }
        //encrypt
        if ($data && $rcmail->config->get('twofactor_pref_encrypt'))
        {
            $edata = $rcmail->encrypt(json_encode($data));
            if (!$edata) return false;
            $data = $edata;
        }
        $arr_prefs['twofactor_gauthenticator'] = $data;
        rcube::write_log('twofactor_gauthenticator',"WARN: 2FA may have changed!");
        return $user->save_prefs($arr_prefs, true);
    }

}
