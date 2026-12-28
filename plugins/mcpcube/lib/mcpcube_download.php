<?php
declare(strict_types=1);

final class mcpcube_download
{
    public static function enabled(string $username): bool
    {
        if (!mcpcube_policy::active() || !mcpcube_policy::allowed($username)) return false;
        $mode = trim((string) @file_get_contents(RCUBE_CONFIG_DIR . 'mcpcube-downloads'));
        return $mode === 'all' || ($mode === 'pilot' && mcpcube_policy::downloadPilot($username));
    }

    /** At most two IMAP transfers/encodes at once in the five-worker FPM pool. */
    private static function slot()
    {
        $dir = mcpcube_ticket::directory();
        for ($i=0; $i<2; $i++) {
            $fp = @fopen($dir . "/slot-$i", 'c');
            if ($fp && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
            if ($fp) fclose($fp);
        }
        throw new mcpcube_tool_error('Downloads busy. Try again shortly.');
    }

    public static function result(mcpcube_auth_context $ctx, array $args): array
    {
        if (!$ctx->has_scope('mail.read') || !self::enabled((string) $ctx->rcmail()->user->get_username())) {
            throw new mcpcube_tool_error('Downloads disabled.');
        }
        $slot = self::slot();
        try {
            [$meta, $bytes] = mcpcube_file::fetch($ctx, $args);
            if ($args['delivery'] === 'link') {
                $token = mcpcube_ticket::issue($ctx->downloadBinding() + ['args'=>$args, 'file'=>$meta]);
                return mcpcube_mcp_server::json_result($meta + [
                    'download_url'=>mcpcube_policy::origin().'/mcp/attachment/'.$token,
                    'expires_in'=>mcpcube_ticket::TTL, 'single_use'=>true,
                ]);
            }
            // Embed the bytes exactly once. Never duplicate base64 in text/structuredContent.
            $response = mcpcube_mcp_server::json_result($meta);
            $response['content'][] = ['type'=>'resource', 'resource'=>[
                'uri'=>'mcpcube://attachment/'.$meta['sha256'].'/'.rawurlencode($meta['filename']),
                'mimeType'=>$meta['mimetype'], 'blob'=>base64_encode($bytes),
            ]];
            return $response;
        } catch (mcpcube_tool_error $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new mcpcube_tool_error('Could not fetch attachment.');
        } finally {
            fclose($slot);
        }
    }

    public static function redeem(string $token): array
    {
        $slot = self::slot();
        try {
            [$ctx, $ref] = mcpcube_auth_context::forDownload($token);
            [$meta, $bytes] = mcpcube_file::fetch($ctx, $ref['args']);
            if ($ref['file'] !== $meta || $ref['expires'] <= time()) {
                throw new mcpcube_tool_error('File changed or link expired.');
            }
            return [$meta, $bytes];
        } finally {
            if (isset($ctx)) $ctx->close();
            fclose($slot);
        }
    }

    public static function serve(): never
    {
        $token = $_SERVER['MCPCUBE_TICKET'];
        unset($_SERVER['MCPCUBE_TICKET']);
        header_remove('Set-Cookie');
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('Content-Security-Policy: sandbox; default-src \'none\'');
        header('X-Content-Type-Options: nosniff');
        header('X-Accel-Buffering: no');
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !mcpcube_policy::active()) {
            http_response_code(404);
            exit;
        }
        try {
            [$meta, $bytes] = self::redeem($token);
        } catch (Throwable $e) {
            http_response_code(404);
            exit;
        }
        header_remove('Set-Cookie');
        header('Content-Type: '.$meta['mimetype']);
        header('Content-Disposition: attachment; filename="attachment.'.
            strtolower(pathinfo($meta['filename'], PATHINFO_EXTENSION)).'"; filename*=UTF-8\'\''.rawurlencode($meta['filename']));
        header('Content-Length: '.strlen($bytes));
        echo $bytes;
        exit;
    }
}
