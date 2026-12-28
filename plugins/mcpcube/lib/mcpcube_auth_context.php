<?php

declare(strict_types=1);

/** Thrown when a request's bearer token is missing, invalid, expired, revoked, or unusable. */
final class mcpcube_auth_error extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 401)
    {
        parent::__construct($message);
    }
}

final class mcpcube_auth_context
{
    private bool $closed = false;

    /** @param list<string> $scopes */
    private function __construct(
        private readonly rcmail $rcmail,
        private readonly int $agentId,
        private readonly int $userId,
        private readonly string $credentialKey,
        private readonly string $tokenHash,
        private readonly string $label,
        private readonly array $scopes,
        private readonly array $originalSession,
    ) {
    }

    /** Use the server's own login route. Never accept a host from an OAuth client. */
    public static function imapEndpoint(?string $username = null): string
    {
        $app = rcmail::get_instance();
        $username ??= (string) $app->user->get_username();
        $host = $app->config->get('imap_host');
        if (trim($username) === '' || !is_string($host)) {
            throw new mcpcube_auth_error('server_error', 'Configure one default IMAP host.', 500);
        }
        // Only administrator-defined routes may replace the default Roundcube endpoint.
        $resolved = mcpcube_policy::imapHost($username, $host);
        if (!preg_match('~^ssl://[a-zA-Z0-9.-]+:[0-9]{1,5}$~D', $resolved)
            || !parse_url($resolved, PHP_URL_PORT)) {
            throw new mcpcube_auth_error('server_error', 'Configure an IMAPS endpoint with an explicit port.', 500);
        }
        return $resolved;
    }

    public static function from_bearer_token(string $token): self
    {
        if (!mcpcube_oauth::isPluginToken($token) || strlen($token) > 200) {
            throw new mcpcube_auth_error('invalid_token', 'Malformed bearer token');
        }

        $deadline = explode('.', $token, 2)[1] ?? '';
        if (!ctype_digit($deadline) || (int) $deadline <= time()) {
            throw new mcpcube_auth_error('invalid_token', 'Access token expired. Refresh the token.');
        }
        return self::connect(mcpcube_crypto::hash_token($token), null);
    }

    /** Redeem a single-use pointer to a particular grant, never a saved OAuth token. */
    public static function forDownload(string $token): array
    {
        $ref = mcpcube_ticket::consume($token);
        $ctx = self::connect(null, $ref);
        return [$ctx, $ref];
    }

    public function downloadBinding(): array
    {
        return ['agent'=>$this->agentId, 'user'=>$this->userId, 'key'=>$this->credentialKey];
    }

    private static function connect(?string $tokenHash, ?array $ref): self
    {
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();
        $agents = $db->table_name('mcpcube_agents', true);
        $users = $db->table_name('users', true);

        $sql = "SELECT a.id, a.user_id, a.credential_key, a.imap_host, a.token_hash,"
            . " a.label, a.scopes, a.expires, a.revoked, u.username, u.mail_host"
            . " FROM {$agents} a JOIN {$users} u ON (u.user_id = a.user_id)";
        $result = $ref === null
            ? $db->query($sql . ' WHERE a.token_hash = ?', $tokenHash)
            : $db->query($sql . ' WHERE a.id = ? AND a.user_id = ? AND a.credential_key = ?',
                $ref['agent'], $ref['user'], $ref['key']);

        if ($db->is_error($result)) {
            throw new mcpcube_auth_error('server_error', 'Agent lookup failed', 500);
        }

        $row = $db->fetch_assoc($result);
        if (!is_array($row)) {
            throw new mcpcube_auth_error('invalid_token', 'This bearer token is not recognized. It may have been revoked; ask the user for a new login link.');
        }

        if (!mcpcube_policy::allowed((string) $row['username']) || !mcpcube_scopes::valid($row['scopes'])) {
            throw new mcpcube_auth_error('invalid_token', 'Access is disabled.');
        }
        if ($row['revoked'] !== null) {
            throw new mcpcube_auth_error('invalid_token', 'This agent has been revoked by the user.');
        }

        if ($ref !== null && !mcpcube_download::enabled($row['username'])) {
            throw new mcpcube_auth_error('invalid_token', 'Downloads disabled.');
        }

        if (strtotime($row['expires'] . ' UTC') <= time()) {
            throw new mcpcube_auth_error('invalid_token', 'This agent\'s authorization has expired. Ask the user for a new login link.');
        }

        $ciphertext = mcpcube_policy::read($row['credential_key']);
        if ($ciphertext === '') {
            throw new mcpcube_auth_error('invalid_token', 'Connection expired. Please reconnect.');
        }
        $password = mcpcube_crypto::decrypt_secret(
            $ciphertext,
            'imap-password:' . $row['credential_key'],
            mcpcube_crypto::config_key()
        );

        if ($password === null || $password === '') {
            throw new mcpcube_auth_error('server_error', 'The stored mailbox credential could not be decrypted. Ask the user to re-pair this agent.', 500);
        }

        $host = self::imapEndpoint((string) $row['username']);
        if ($row['imap_host'] !== $host || $row['mail_host'] !== parse_url($host, PHP_URL_HOST)) {
            throw new mcpcube_auth_error('invalid_token', 'The mailbox server changed. Pair the agent again.');
        }

        if (!empty($_SESSION['user_id'])) {
            throw new mcpcube_auth_error('invalid_request', 'Use a separate MCP client session.', 400);
        }

        $originalSession = $_SESSION;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        $_SESSION = [];
        $rcmail->config->set('create_default_folders', false, true);
        $rcmail->config->set('auto_create_user', false, true);
        if (!$rcmail->login((string) $row['username'], $password, $host)
            || (int) $rcmail->user->ID !== (int) $row['user_id']) {
            $_SESSION = $originalSession;
            // Deliberately not auto-revoking here: a transient IMAP outage
            // should not permanently kill a valid pairing. If the stored
            // password itself has gone stale (user changed it outside
            // Roundcube), every call will fail the same way until the user
            // revokes and re-pairs from Settings > MCPcube Agents.
            throw new mcpcube_auth_error('imap_auth_failed', 'The stored mailbox credential was rejected by the mail server. Ask the user to revoke and re-pair this agent from Settings.', 502);
        }

        if (!mcpcube_session::factorEnabled() || $rcmail->user->get_username() !== $row['username']) {
            $_SESSION = $originalSession;
            throw new mcpcube_auth_error('invalid_token', 'Two-factor authentication is required for MCP access.');
        }

        self::touch_last_used($db, (int) $row['id']);

        $scopes = array_values(array_filter(array_map('trim', explode(',', (string) $row['scopes']))));

        $context = new self(
            $rcmail,
            (int) $row['id'],
            (int) $row['user_id'],
            (string) $row['credential_key'],
            (string) $row['token_hash'],
            (string) $row['label'],
            $scopes,
            $originalSession
        );
        register_shutdown_function([$context, 'close']);

        return $context;
    }

    private static function touch_last_used(rcube_db $db, int $agentId): void
    {
        $table = $db->table_name('mcpcube_agents', true);
        $db->query("UPDATE {$table} SET `last_used` = " . 'UTC_TIMESTAMP()' . ' WHERE `id` = ?', $agentId);
    }

    public function has_scope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true) && in_array($scope, mcpcube_scopes::available(), true);
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return $this->scopes;
    }

    public function rcmail(): rcmail
    {
        return $this->rcmail;
    }

    public function user_id(): int
    {
        return $this->userId;
    }

    public function agent_id(): int
    {
        return $this->agentId;
    }

    public function agent_label(): string
    {
        return $this->label;
    }

    public function token_hash(): string
    {
        return $this->tokenHash;
    }

    /** Prevent a bearer-authenticated MCP call from becoming a browser session. */
    public function close(): void
    {
        if (!$this->closed) {
            $_SESSION = $this->originalSession;
            $this->closed = true;
        }
    }

    /**
     * Reads the raw `Authorization` header, tolerating the handful of ways
     * PHP/Apache/nginx/FPM mangle it depending on SAPI and config.
     */
    public static function bearer_token_from_request(): ?string
    {
        $header = null;

        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $header = $value;
                    break;
                }
            }
        }

        if ($header === null) {
            $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        }

        if (!is_string($header) || !preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            return null;
        }

        return $m[1];
    }
}
