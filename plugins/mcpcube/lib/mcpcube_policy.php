<?php
declare(strict_types=1);

final class mcpcube_policy
{
    private static function config(): array
    {
        static $policy;
        if ($policy === null) {
            $file = RCUBE_CONFIG_DIR . 'mcpcube-policy.php';
            $policy = is_readable($file) ? require $file : [];
            $local = RCUBE_CONFIG_DIR . 'mcpcube-local.php';
            if (is_file($local)) {
                $settings = require $local;
                $policy = array_replace($policy, array_intersect_key($settings, array_flip([
                    'server_name', 'imap_routes', 'imap_routes_ignore_case', 'download_pilot',
                ])));
            }
        }
        return $policy;
    }

    public static function imapHost(string $username, string $default): string
    {
        $policy = self::config();
        if (isset($policy['imap_routes'][$username])) return $policy['imap_routes'][$username];
        // Case folding is opt-in for routes matching a case-insensitive login hook.
        return $policy['imap_routes_ignore_case'][strtolower($username)] ?? $default;
    }

    public static function serverName(): string
    {
        return self::config()['server_name'] ?? 'Roundcube Mail';
    }

    public static function downloadPilot(string $username): bool
    {
        return in_array($username, self::config()['download_pilot'] ?? [], true);
    }

    public static function origin(): string
    {
        return self::config()['origin'] ?? '';
    }

    public static function allUsers(): bool
    {
        return (self::config()['all_users'] ?? false) === true;
    }

    public static function allowed(string $username): bool
    {
        return trim($username) !== '' && (self::allUsers()
            || in_array($username, self::config()['mailboxes'] ?? [], true));
    }

    public static function active(): bool
    {
        return self::onOrigin() && (self::allUsers() || !empty(self::config()['mailboxes']));
    }

    public static function onOrigin(): bool
    {
        $origin = self::origin();
        return preg_match('~^https://[a-z0-9.-]+$~D', $origin)
            && ($_SERVER['HTTPS'] ?? '') === 'on'
            && 'https://' . strtolower($_SERVER['HTTP_HOST'] ?? '') === $origin;
    }

    public static function permitsAgent(array $agent): bool
    {
        if (!mcpcube_scopes::valid($agent['scopes'] ?? '')) return false;
        $db = rcmail::get_instance()->get_dbh();
        $users = $db->table_name('users', true);
        $row = $db->fetch_assoc($db->query("SELECT username FROM {$users} WHERE user_id = ?", $agent['user_id']));
        return is_array($row) && self::allowed((string) $row['username']);
    }

    public static function lifetime(): int
    {
        return (self::config()['grant_days'] ?? null) === 90
            && !empty(self::config()['credential_dir']) ? 90 * 86400 : 3600;
    }

    private static function path(string $id, bool $legacy = false): string
    {
        $config = self::config();
        $dir = (!$legacy && self::lifetime() > 3600)
            ? $config['credential_dir'] : ($config['runtime'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $id) || !$dir || realpath($dir) !== $dir
            || !is_dir($dir) || (fileperms($dir) & 0777) !== 0700 || fileowner($dir) !== posix_geteuid()) {
            throw new RuntimeException('Invalid MCP credential directory or ID');
        }
        return $dir . '/' . $id;
    }

    public static function save(string $id, string $ciphertext): void
    {
        $path = self::path($id);
        $mask = umask(0077);
        try {
            $handle = fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$handle) throw new RuntimeException('Cannot create credential');
        try {
            if (fwrite($handle, $ciphertext) !== strlen($ciphertext) || !fflush($handle)) {
                throw new RuntimeException('Cannot store credential');
            }
        } catch (Throwable $e) {
            unlink($path);
            throw $e;
        } finally {
            fclose($handle);
        }
    }

    public static function read(string $id): string
    {
        $path = self::path($id);
        $ttl = self::lifetime();
        if (!is_file($path) && $ttl > 3600) {
            $path = self::path($id, true);
            $ttl = 3600;
        }
        if (!is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600
            || fileowner($path) !== posix_geteuid() || filemtime($path) + $ttl <= time()) return '';
        return (string) file_get_contents($path);
    }

    public static function forget(string $id): void
    {
        $path = self::path($id);
        if (is_file($path)) unlink($path);
        if (self::lifetime() > 3600) {
            $old = self::path($id, true);
            if (is_file($old)) unlink($old);
        }
    }
}
