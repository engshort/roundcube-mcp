<?php
declare(strict_types=1);

/** Single-use pointers. Only the SHA-256 digest of the random URL token names the encrypted record. */
final class mcpcube_ticket
{
    public const TTL = 300;

    public static function directory(): string
    {
        $dir = PHP_SAPI === 'cli' && defined('MCPCUBE_TEST_DOWNLOADS')
            ? MCPCUBE_TEST_DOWNLOADS : '/run/mcpcube-downloads';
        if (realpath($dir) !== $dir || !is_dir($dir) || fileowner($dir) !== posix_geteuid()
            || (fileperms($dir) & 0777) !== 0700) {
            throw new mcpcube_tool_error('Download storage unavailable.');
        }
        return $dir;
    }

    public static function issue(array $reference): string
    {
        $token = bin2hex(random_bytes(32));
        $id = hash('sha256', $token);
        $reference['expires'] = time() + self::TTL;
        $payload = mcpcube_crypto::encrypt_secret(json_encode($reference, JSON_THROW_ON_ERROR),
            'attachment:' . $id, mcpcube_crypto::config_key());
        $path = self::directory() . '/' . $id . '.ticket';
        $mask = umask(0077);
        try {
            $fp = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$fp) throw new mcpcube_tool_error('Cannot issue download link.');
        try {
            if (fwrite($fp, $payload) !== strlen($payload) || !fflush($fp)) {
                @unlink($path);
                throw new mcpcube_tool_error('Cannot save download link.');
            }
        } finally {
            fclose($fp);
        }
        return $token;
    }

    public static function consume(string $token): array
    {
        $error = new mcpcube_tool_error('Invalid or expired link.');
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) throw $error;
        $id = hash('sha256', $token);
        $path = self::directory() . '/' . $id . '.ticket';
        // Same filesystem, atomic move: exactly one competing GET can claim it.
        $claimed = $path . '.' . bin2hex(random_bytes(12)) . '.used';
        if (!@rename($path, $claimed)) throw $error;
        try {
            if (is_link($claimed) || !is_file($claimed) || (fileperms($claimed)&0777) !== 0600
                || fileowner($claimed) !== posix_geteuid() || filesize($claimed) > 32768) throw $error;
            $payload = file_get_contents($claimed);
        } finally {
            @unlink($claimed);
        }
        $json = mcpcube_crypto::decrypt_secret((string) $payload, 'attachment:' . $id, mcpcube_crypto::config_key());
        $ref = json_decode($json ?? '', true);
        if (!is_array($ref) || !is_int($ref['expires'] ?? null) || $ref['expires'] <= time()
            || $ref['expires'] > time() + self::TTL) throw $error;
        return $ref;
    }
}
