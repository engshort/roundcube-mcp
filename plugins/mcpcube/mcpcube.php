<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/mcpcube_policy.php';
require_once __DIR__ . '/lib/mcpcube_crypto.php';
require_once __DIR__ . '/lib/mcpcube_mcp_protocol.php';
require_once __DIR__ . '/lib/mcpcube_auth_context.php';
require_once __DIR__ . '/lib/mcpcube_session.php';
require_once __DIR__ . '/lib/mcpcube_grant.php';
require_once __DIR__ . '/lib/mcpcube_device_flow.php';
require_once __DIR__ . '/lib/mcpcube_oauth.php';
require_once __DIR__ . '/lib/mcpcube_ticket.php';
require_once __DIR__ . '/lib/mcpcube_file.php';
require_once __DIR__ . '/lib/mcpcube_download.php';
require_once __DIR__ . '/lib/mcpcube_plugin_tools.php';
require_once __DIR__ . '/lib/mcpcube_api_mail.php';

foreach (['scopes','tools','operations','folders','drafts','attachments','send','contacts','rules'] as $module) {
    require_once __DIR__ . '/lib/mcpcube_' . $module . '.php';
}

class mcpcube extends rcube_plugin
{
    public $task = 'login|settings|mail|oauth|mcp';

    private const PAIR_ACTION = 'plugin.mcpcube-pair';
    private const AGENTS_ACTION = 'plugin.mcpcube-agents';
    private const AGENTS_REVOKE_ACTION = 'plugin.mcpcube-agents-revoke';

    public function init(): void
    {
        if (!mcpcube_policy::onOrigin()) return;
        if (!mcpcube_policy::active() || !rcmail::get_instance()->plugins->get_plugin('twofactor_gauthenticator')) {
            $this->add_hook('startup', static function (array $args): array {
                $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
                if (in_array($path, [mcpcube_oauth::PLUGIN_PATH, '/oauth/authorize', '/oauth/token',
                    '/oauth/register', mcpcube_oauth::PRM_PATH, mcpcube_oauth::AS_PATH,
                    mcpcube_oauth::PRM_PATH . mcpcube_oauth::PLUGIN_PATH,
                    mcpcube_oauth::PLUGIN_PATH . mcpcube_oauth::PRM_PATH], true)) {
                    mcpcube_oauth::json(['error'=>'access_denied'], 403);
                }
                return $args;
            });
            return;
        }
        $config = [];
        require __DIR__ . '/config.inc.php';
        foreach ($config as $key => $value) {
            rcmail::get_instance()->config->set($key, $value, true);
        }
        if (rcmail::get_instance()->task === 'settings') {
            $this->add_texts('localization/');
            $this->include_stylesheet('assets/access.css');
        }

        // Roundcube renders the login page before normal action dispatch when
        // there is no authenticated web session. Dispatch our independently
        // authenticated machine endpoints from startup so they are actually
        // reachable without weakening the settings/login wall.
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('authenticate', [mcpcube_session::class, 'rememberPair']);
        $this->add_hook('ready', [mcpcube_session::class, 'resumePair']);

        // Human-facing pages, reachable under task=settings so Roundcube's
        // normal auth wall requires a real login first.
        $this->register_action(self::PAIR_ACTION, [$this, 'pair']);
        $this->register_action(self::AGENTS_ACTION, [$this, 'agentsSettings']);
        $this->register_action(self::AGENTS_REVOKE_ACTION, [$this, 'revokeAgent']);

        $this->add_hook('settings_actions', [$this, 'settingsActions']);
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    public function startup(array $args): array
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (isset($_SERVER['MCPCUBE_TICKET']) && $path === '/mcp/attachment') {
            mcpcube_download::serve();
        }
        match ($path) {
            '/mcp' => mcpcube_oauth::json(['error' => 'not_found'], 404),
            mcpcube_oauth::PLUGIN_PATH => $this->serveMcp(),
            mcpcube_oauth::PRM_PATH . mcpcube_oauth::PLUGIN_PATH,
            mcpcube_oauth::PLUGIN_PATH . mcpcube_oauth::PRM_PATH => mcpcube_oauth::json(mcpcube_oauth::metadata(true)),
            mcpcube_oauth::PLUGIN_PATH . '/.well-known/openid-configuration' => mcpcube_oauth::json(['error' => 'not_found'], 404),
            '/oauth/authorize' => $this->oauthAuthorize(),
            '/oauth/register' => $this->oauthRegister(),
            '/oauth/token' => $this->oauthToken(),
            mcpcube_oauth::PRM_PATH => mcpcube_oauth::json(mcpcube_oauth::metadata(true)),
            '/.well-known/openid-configuration' => mcpcube_oauth::json(['error' => 'not_found'], 404),
            mcpcube_oauth::AS_PATH => mcpcube_oauth::json(mcpcube_oauth::metadata()),
            default => null,
        };

        return $args;
    }

    public function oauthToken(): void { mcpcube_oauth::token(); }
    public function oauthRegister(): void { mcpcube_oauth::register(); }
    public function oauthAuthorize(): void { mcpcube_oauth::authorize(); }

    public function pair(): void
    {
        $app = rcmail::get_instance();
        if (!mcpcube_policy::allowed((string) rcmail::get_instance()->user->get_username())) {
            http_response_code(403);
            exit('Mailbox not enabled for MCP.');
        }
        $flow = new mcpcube_device_flow();
        if (!mcpcube_session::recent()) {
            $post = $_SERVER['REQUEST_METHOD'] === 'POST';
            $source = $post ? $_POST : $_GET;
            $code = $source['_user_code'] ?? $source['user_code'] ?? '';
            $factor = $app->plugins->get_plugin('twofactor_gauthenticator');
            if (is_string($code) && preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/D', $code)
                && (!$post || $app->check_request(rcube_utils::INPUT_POST))
                && $factor instanceof twofactor_gauthenticator && method_exists($factor, 'screen')
                && ($row = $flow->find_pending_device_code($code))) {
                // A stale POST is never replayed. Return to the original, still pending GET.
                if ($post) {
                    header('Location: ' . $app->url(['_task'=>'settings', '_action'=>self::PAIR_ACTION,
                        '_user_code'=>$code], true), true, 303);
                    exit;
                }
                $factor->screen($factor->hasActiveFactor() ? 'verify' : 'enroll', (string)$row['client_label']);
            }
            mcpcube_session::requireVerified();
            http_response_code(403);
            exit($app->gettext('invalidcode', 'mcpcube'));
        }
        $this->include_stylesheet('assets/consent.css');
        $flow->consent();
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    public function settingsActions(array $args): array
    {
        if (!mcpcube_policy::allowed((string) rcmail::get_instance()->user->get_username())) return $args;
        $args['actions'][] = [
            'action' => self::AGENTS_ACTION,
            'type' => 'link',
            'class' => 'mcpcube-access',
            'label' => 'mcpcube.module',
            'title' => 'mcpcube.module',
        ];

        return $args;
    }

    // -----------------------------------------------------------
    // The MCP JSON-RPC endpoint itself
    // -----------------------------------------------------------

    private function serveMcp(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            header('Allow: POST');
            $this->json_out(405, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Use POST']]);
        }

        $this->validate_origin();

        $token = mcpcube_auth_context::bearer_token_from_request();
        $base = rtrim((string) rcmail::get_instance()->config->get('mcpcube_public_url', ''), '/');
        $metadata = $base . mcpcube_oauth::PRM_PATH . mcpcube_oauth::PLUGIN_PATH;
        if ($token === null) {
            header('WWW-Authenticate: Bearer resource_metadata="' . $metadata . '", scope="mail.read"');
            $this->json_out(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => [
                'code' => -32001,
                'message' => 'Missing bearer token. Use MCP OAuth authorization with PKCE.',
            ]]);
        }

        try {
            if (!mcpcube_oauth::isPluginToken($token)) {
                throw new mcpcube_auth_error('invalid_token', 'Token belongs to another resource.');
            }
            $ctx = mcpcube_auth_context::from_bearer_token($token);
        } catch (mcpcube_auth_error $e) {
            if ($e->httpStatus === 401) {
                header('WWW-Authenticate: Bearer error="invalid_token", resource_metadata="' . $metadata . '"');
            }
            $this->json_out($e->httpStatus, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $e->getMessage()]]);
        }

        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            $this->json_out(415, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Content-Type must be application/json']]);
        }

        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1048576) {
            $this->json_out(413, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Request body is too large']]);
        }

        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || array_is_list($decoded)) {
            $this->json_out(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Invalid JSON']]);
        }

        $this->validate_protocol_header($decoded);

        $server = mcpcube_plugin_tools::server($ctx);
        $response = $server->handle($decoded, $ctx);
        if ($response === null) {
            $ctx->close();
            http_response_code(202);
            header('Cache-Control: no-store');
            exit;
        }

        $ctx->close();
        header('X-Accel-Buffering: no');
        $this->json_out(200, $response);
    }

    private function validate_origin(): void
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return;
        }

        $publicUrl = (string) rcmail::get_instance()->config->get('mcpcube_public_url', '');
        $parts = parse_url($publicUrl);
        $expected = is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
                . (isset($parts['port']) ? ':' . (int) $parts['port'] : '')
            : '';

        if ($expected === '' || !hash_equals($expected, strtolower(rtrim($origin, '/')))) {
            $this->json_out(403, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Forbidden Origin']]);
        }
    }

    /** @param array<string, mixed> $request */
    private function validate_protocol_header(array $request): void
    {
        if (($request['method'] ?? null) === 'initialize') {
            return;
        }

        $version = (string) ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '2025-03-26');
        if (!in_array($version, mcpcube_mcp_server::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            $this->json_out(400, ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'error' => [
                'code' => -32600,
                'message' => 'Unsupported MCP-Protocol-Version',
            ]]);
        }
    }

    private function json_out(int $status, array|object $body): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    // -----------------------------------------------------------
    // Settings: list / revoke authorized agents
    // -----------------------------------------------------------

    public function agentsSettings(): void
    {
        $rcmail = rcmail::get_instance();
        if (isset($_SESSION['mcpcube_action_result'])) {
            [$message, $success] = $_SESSION['mcpcube_action_result'];
            $rcmail->session->remove('mcpcube_action_result');
            $rcmail->output->show_message(
                $this->gettext($message),
                $success ? 'confirmation' : 'error'
            );
        }
        $this->include_stylesheet('assets/settings.css');
        $this->include_script('assets/settings.js');
        $this->register_output_handler('plugin.body', [$this, 'agentsSettingsBody']);
        $rcmail->output->set_pagetitle($this->gettext('module'));
        $rcmail->output->send('plugin');
    }

    public function agentsSettingsBody(): string
    {
        require_once __DIR__ . '/lib/mcpcube_settings.php';
        if (!mcpcube_session::verified()) {
            return mcpcube_settings::render([], false);
        }

        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();
        $table = $db->table_name('mcpcube_agents', true);
        $result = $db->query(
            "SELECT `id`, `label`, `scopes`, `created`, `expires`, `last_used`, `revoked` FROM {$table}"
                . ' WHERE `user_id` = ? ORDER BY `created` DESC',
            (int) $rcmail->user->ID
        );

        $agents = [];
        while (is_array($agent = $db->fetch_assoc($result))) {
            $agents[] = $agent;
        }

        return mcpcube_settings::render($agents, true);
    }

    public function revokeAgent(): void
    {
        mcpcube_session::requireVerified();
        $rcmail = rcmail::get_instance();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$rcmail->check_request(rcube_utils::INPUT_POST)) {
            $rcmail->output->show_message($this->gettext('invalidrequest'), 'error');
            $this->agentsSettings();
            return;
        }

        $id = (int) rcube_utils::get_input_value('_id', rcube_utils::INPUT_POST);
        $db = $rcmail->get_dbh();
        $table = $db->table_name('mcpcube_agents', true);
        $user = (int) $rcmail->user->ID;
        $active = 'id = ? AND user_id = ? AND revoked IS NULL AND expires > ' . 'UTC_TIMESTAMP()';
        $agent = $db->fetch_assoc($db->query("SELECT credential_key FROM {$table} WHERE {$active}", $id, $user));
        $result = $db->query("UPDATE {$table} SET revoked = " . 'UTC_TIMESTAMP()' . " WHERE {$active}", $id, $user);
        $success = !$db->is_error($result) && $db->affected_rows($result) === 1;
        if ($success && $agent) mcpcube_policy::forget($agent['credential_key']);
        $message = $success ? 'revokednotice' : 'revokeerror';

        $_SESSION['mcpcube_action_result'] = [$message, $success];
        $rcmail->output->redirect(['_task' => 'settings', '_action' => self::AGENTS_ACTION]);
    }

    private function register_output_handler(string $name, callable $callback): void
    {
        rcmail::get_instance()->output->add_handler($name, $callback);
    }
}
