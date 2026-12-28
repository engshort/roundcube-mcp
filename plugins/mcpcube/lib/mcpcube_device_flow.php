<?php

declare(strict_types=1);

final class mcpcube_device_flow
{
    private static function text(string $key): string
    {
        return rcmail::get_instance()->gettext($key, 'mcpcube');
    }

    public function consent(): void
    {
        $rcmail = rcmail::get_instance();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->consent_submit();
            return;
        }

        $code = rcube_utils::get_input_string('_user_code', rcube_utils::INPUT_GET)
            ?: rcube_utils::get_input_string('user_code', rcube_utils::INPUT_GET);
        $userCode = mcpcube_crypto::normalize_user_code($code);
        $row = $userCode === '' ? null : $this->find_pending_device_code($userCode);

        $this->register_handler('plugin.body', function () use ($row, $userCode) {
            return $this->render_consent_body($row, $userCode);
        });
        $rcmail->output->set_pagetitle(self::text('authorize'));
        $rcmail->output->send('plugin');
    }

    private function consent_submit(): void
    {
        $rcmail = rcmail::get_instance();

        if (!$rcmail->check_request(rcube_utils::INPUT_POST)) {
            $this->render_done(self::text('invalidrequest'));
            return;
        }

        $userCode = mcpcube_crypto::normalize_user_code((string) rcube_utils::get_input_value('_user_code', rcube_utils::INPUT_POST));
        $decision = (string) rcube_utils::get_input_value('_decision', rcube_utils::INPUT_POST);
        $row = $userCode === '' ? null : $this->find_pending_device_code($userCode);

        $db = $rcmail->get_dbh();
        $table = $db->table_name('mcpcube_device_codes', true);

        if ($row === null) {
            $this->render_done(self::text('invalidcode'));
            return;
        }

        if (!in_array($decision, ['approve', 'deny'], true)) {
            $this->render_done(self::text('invaliddecision'));
            return;
        }

        if ($decision === 'deny') {
            $db->query("UPDATE {$table} SET `status` = " . $db->quote('denied')
                . ' WHERE `id` = ? AND `status` = ' . $db->quote('pending'), $row['id']);
            $this->render_done(self::text('denied'));
            return;
        }

        $start = time();
        // Bind approval to the duration actually displayed, including across deployments.
        $terms = mcpcube_grant::terms($start);
        $requested = $_POST['_grant_seconds'] ?? null;
        if (!is_string($requested) || !isset($terms[$requested])) {
            $this->render_done(self::text('invalidrequest'));
            return;
        }
        $ttl = $terms[$requested] - $start;

        try {
            $oauthCode = $this->approve($row, $start, $ttl);
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500,
                'type' => 'php',
                'message' => 'MCPcube consent approval failed: ' . preg_replace('/[\r\n]+/', ' ', $e->getMessage()),
            ], true, false);
            $this->render_done(self::text('failed'));
            return;
        }

        if ($oauthCode !== null) {
            $db = $rcmail->get_dbh();
            $oauthTable = $db->table_name('mcpcube_oauth_requests', true);
            $requestResult = $db->query("SELECT * FROM {$oauthTable} WHERE `request_id` = ?", $row['oauth_request_id']);
            $request = $db->fetch_assoc($requestResult);
            if (is_array($request) && filter_var($request['redirect_uri'], FILTER_VALIDATE_URL)) {
                mcpcube_oauth::redirect($request['redirect_uri'], $request['state'], ['code' => $oauthCode]);
            }
        }

        $this->render_done(self::text('approved'));
    }

    /** @param array<string, mixed> $row */
    private function approve(array $row, int $start, int $ttl): ?string
    {
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();

        if (!$rcmail->user || !$rcmail->user->ID) {
            throw new RuntimeException('No authenticated Roundcube user in session');
        }

        if (!isset(mcpcube_grant::terms($start)[$ttl])
            || !mcpcube_policy::allowed((string) $rcmail->user->get_username())
            || empty($row['oauth_request_id']) || !mcpcube_scopes::valid($row['requested_scopes'])) {
            throw new RuntimeException('Invalid grant');
        }
        $granted = mcpcube_scopes::select($row['requested_scopes'], $_POST['_scopes'] ?? []);
        $userId = (int) $rcmail->user->ID;
        $maxAgents = max(1, (int) $rcmail->config->get('mcpcube_max_agents_per_user', 10));
        $agentsTable = $db->table_name('mcpcube_agents', true);
        $deviceTable = $db->table_name('mcpcube_device_codes', true);

        if (!$db->startTransaction()) {
            throw new RuntimeException('Could not start approval transaction');
        }

        try {
            $claim = $db->query(
                "UPDATE {$deviceTable} SET `status` = " . $db->quote('approving')
                    . ' WHERE `id` = ? AND `status` = ' . $db->quote('pending'),
                $row['id']
            );
            if ($db->is_error($claim) || $db->affected_rows($claim) !== 1) {
                throw new RuntimeException('This device code was already approved or denied');
            }

            $countResult = $db->query(
                "SELECT COUNT(*) AS c FROM {$agentsTable} WHERE `user_id` = ? AND `revoked` IS NULL AND `expires` > " . 'UTC_TIMESTAMP()',
                $userId
            );
            $countRow = $db->fetch_assoc($countResult);
            if (is_array($countRow) && (int) $countRow['c'] >= $maxAgents) {
                throw new RuntimeException("User already has the maximum of {$maxAgents} authorized agents");
            }

            // Roundcube itself keeps the IMAP password symmetric-encrypted in
            // the session so storage can reconnect without prompting again.
            $sessionPassword = is_string($_SESSION['password'] ?? null) ? $_SESSION['password'] : null;
            $password = $sessionPassword !== null ? $rcmail->decrypt($sessionPassword) : null;
            if (!is_string($password) || $password === '') {
                throw new RuntimeException('Could not read the current session\'s IMAP password');
            }

            $key = mcpcube_crypto::config_key();
            $credentialKey = mcpcube_crypto::random_hex(32);
            $encryptedPassword = mcpcube_crypto::encrypt_secret($password, 'imap-password:' . $credentialKey, $key);
            $request = null;
            if (!empty($row['oauth_request_id'])) {
                $oauthTable = $db->table_name('mcpcube_oauth_requests', true);
                $requestResult = $db->query("SELECT * FROM {$oauthTable} WHERE `request_id` = ?", $row['oauth_request_id']);
                $request = $db->fetch_assoc($requestResult);
                if (!is_array($request) || $request['resource'] !== mcpcube_oauth::pluginResource()
                    || $request['scope'] !== $row['requested_scopes'] || strtotime($request['expires'] . ' UTC') <= time()) {
                    throw new RuntimeException('Could not load the OAuth authorization request');
                }
            }
            $rawToken = mcpcube_crypto::random_bearer_token(($request['resource'] ?? null) === mcpcube_oauth::pluginResource());
            $accessTtl = min($ttl, mcpcube_grant::accessLifetime());
            if (!empty($row['oauth_request_id'])) {
                $rawToken .= '.' . ($start + $accessTtl);
            }
            $tokenHash = mcpcube_crypto::hash_token($rawToken);
            $host = mcpcube_auth_context::imapEndpoint();
            [$server, $scheme, $port] = rcube_utils::parse_host_uri($host, 143, 993);
            if (rcube_utils::idn_to_ascii($server) !== $_SESSION['storage_host']
                || (int) $port !== (int) $_SESSION['storage_port']
                || ($scheme ?: false) !== $_SESSION['storage_ssl']
            ) {
                throw new RuntimeException('IMAP configuration differs from the signed-in mailbox');
            }

            $insertResult = $db->query(
                "INSERT INTO {$agentsTable} (`user_id`, `credential_key`, `token_hash`,"
                    . ' `imap_host`, `label`, `scopes`, `created`, `expires`)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                $userId,
                $credentialKey,
                $tokenHash,
                $host,
                (string) $row['client_label'],
                $granted,
                gmdate('Y-m-d H:i:s', $start),
                gmdate('Y-m-d H:i:s', $start + $ttl)
            );

            if ($db->is_error($insertResult)) {
                throw new RuntimeException('Could not store the new agent credential');
            }

            mcpcube_policy::save($credentialKey, $encryptedPassword);
            $saved = true;
            $update = $db->query(
                "UPDATE {$deviceTable} SET `status` = " . $db->quote('approved')
                    . ', `user_id` = ? WHERE `id` = ? AND `status` = ' . $db->quote('approving'),
                $userId,
                $row['id']
            );
            if ($db->is_error($update) || $db->affected_rows($update) !== 1) {
                throw new RuntimeException('Could not finalize agent approval');
            }

            $oauthCode = null;
            if (!empty($row['oauth_request_id'])) {
                $oauthCode = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $codeTable = $db->table_name('mcpcube_oauth_codes', true);
                $ciphertext = mcpcube_crypto::encrypt_secret($rawToken, 'oauth-access:' . $row['oauth_request_id'], $key);
                $codeInsert = $db->query("INSERT INTO {$codeTable} (`code_hash`,`request_id`,`client_id`,`redirect_uri`,`code_challenge`,`scope`,`access_ciphertext`,`access_expires`,`expires`,`used`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)",
                    hash('sha256', $oauthCode), $row['oauth_request_id'], $request['client_id'], $request['redirect_uri'], $request['code_challenge'], $granted, $ciphertext,
                    $accessTtl, gmdate('Y-m-d H:i:s', time() + 60));
                if ($db->is_error($codeInsert)) {
                    throw new RuntimeException('Could not store the OAuth authorization code');
                }
            }

            if (!$db->endTransaction()) {
                throw new RuntimeException('Could not commit agent approval');
            }

            return $oauthCode;
        } catch (Throwable $e) {
            $db->rollbackTransaction();
            if (!empty($saved)) mcpcube_policy::forget($credentialKey);
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    private function find_pending_device_code(string $userCode): ?array
    {
        $db = rcmail::get_instance()->get_dbh();
        $table = $db->table_name('mcpcube_device_codes', true);
        $result = $db->query(
            "SELECT * FROM {$table} WHERE `user_code` = ? AND `status` = " . $db->quote('pending')
                . ' AND `expires` > ' . 'UTC_TIMESTAMP()',
            $userCode
        );
        $row = $db->is_error($result) ? null : $db->fetch_assoc($result);
        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed>|null $row */
    private function render_consent_body(?array $row, string $userCode): string
    {
        if ($row === null) {
            return $this->render_page(null, self::text($userCode === '' ? 'entercode' : 'invalidcode'), true);
        }
        return $this->render_page($row);
    }

    private function render_page(?array $row, string $message = '', bool $enterCode = false): string
    {
        $app = rcmail::get_instance();
        $t = static fn (string $key): string => html::quote(self::text($key));
        $logo = $app->output->get_skin_file('/images/logo.svg');
        $brand = $app->config->get('mcpcube_consent_brand', $app->config->get('product_name', 'Roundcube'));
        $scopes = array_values(array_unique(array_filter(array_map('trim', explode(',', $row['requested_scopes'] ?? '')))));
        $scopes = array_intersect($scopes, mcpcube_scopes::available());
        $readOnly = !array_diff($scopes, ['mail.read', 'contacts.read']);
        $oauth = !empty($row['oauth_request_id']);
        $terms = mcpcube_grant::terms(time());
        ob_start();
        require __DIR__ . '/consent.php';
        return (string) ob_get_clean();
    }

    private function render_done(string $message): void
    {
        $rcmail = rcmail::get_instance();
        $this->register_handler('plugin.body', fn () => $this->render_page(null, $message));
        $rcmail->output->set_pagetitle(self::text('module'));
        $rcmail->output->send('plugin');
    }

    private function register_handler(string $name, callable $callback): void
    {
        rcmail::get_instance()->output->add_handler($name, $callback);
    }
}
