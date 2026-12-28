<?php
declare(strict_types=1);

final class mcpcube_file
{
    public const MAX_BYTES = 10000000;
    private const TYPES = [
        'pdf'=>'application/pdf', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
        'webp'=>'image/webp', 'gif'=>'image/gif', 'txt'=>'text/plain', 'csv'=>'text/csv',
        'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** Read BODY.PEEK without charset, line ending or formatting transformations.
     * BODYSTRUCTURE reports encoded octets, not the size of the original file.
     */
    public static function fetch(mcpcube_auth_context $ctx, array $args): array
    {
        $app = $ctx->rcmail();
        $storage = $app->get_storage();
        $folder = $args['folder'];
        $id = $args['part_id'];
        if (!preg_match('/^[1-9][0-9]*(?:\.[1-9][0-9]*)*$/D', $id)
            || (int) ($storage->folder_data($folder)['UIDVALIDITY'] ?? 0) !== $args['uidvalidity']) {
            throw new mcpcube_tool_error('Invalid part or stale folder. Use read_message again.');
        }

        $app->config->set('tnef_decode', false, true);
        $message = new rcube_message((string) $args['uid'], $folder);
        $part = $message->attachments[$id] ?? null;
        if (!$message->headers || !$part instanceof rcube_message_part || (string) $part->mime_id !== $id
            || !empty($part->parts) || $part->ctype_primary === 'message') {
            throw new mcpcube_tool_error('Attachment not found. Use read_message again.');
        }

        $name = (string) $part->filename;
        self::extension($name);
        $encoding = strtolower((string) $part->encoding);
        $limit = match ($encoding) {
            'base64' => 15000000,
            'quoted-printable' => 32000000,
            'binary', '8bit', '7bit', '' => self::MAX_BYTES,
            default => throw new mcpcube_tool_error('Unsupported transfer encoding.'),
        };
        $octets = (int) $part->size;
        if ($octets < 1 || $octets > $limit) {
            throw new mcpcube_tool_error('Empty or oversized attachment. Limit 10 MB.');
        }
        // Request wire octets even on BINARY-capable servers to detect short or truncated reads.
        $wire = clone $part;
        $wire->encoding = '8bit';
        $storage->set_folder($folder);
        $raw = $storage->get_message_part($args['uid'], $id, $wire, null, null, true, $octets + 1, false);
        if (!is_string($raw) || strlen($raw) !== $octets
            || (int) ($storage->folder_data($folder)['UIDVALIDITY'] ?? 0) !== $args['uidvalidity']) {
            throw new mcpcube_tool_error('Incomplete attachment or folder changed.');
        }
        $bytes = match ($encoding) {
            'base64' => base64_decode($raw, true),
            'quoted-printable' => quoted_printable_decode($raw),
            default => $raw,
        };
        unset($raw);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new mcpcube_tool_error('Invalid or oversized attachment. Limit 10 MB.');
        }
        return self::validate($name, $bytes);
    }

    private static function extension(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$ext]) || strlen($name) > 255 || !mb_check_encoding($name,'UTF-8')
            || strpbrk($name, "/\\:") !== false || preg_match('/[\p{Cc}\p{Cf}]/u', $name)
            || $name[0] === '.' || $name !== trim($name)) {
            throw new mcpcube_tool_error('Unsupported file extension or invalid filename.');
        }
        return $ext;
    }

    public static function validate(string $name,string $bytes): array
    {
        if ($bytes === '' || strlen($bytes)>self::MAX_BYTES) throw new mcpcube_tool_error('File size outside limits.');
        $ext=self::extension($name);
        $mime = self::TYPES[$ext];
        if (!self::matches($bytes, $ext, $mime)) {
            throw new mcpcube_tool_error('File content does not match an allowed type.');
        }
        return [['filename'=>$name, 'mimetype'=>$mime, 'size'=>strlen($bytes),
            'sha256'=>hash('sha256', $bytes)], $bytes];
    }

    private static function matches(string $bytes, string $ext, string $mime): bool
    {
        $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 65536));
        if ($ext === 'pdf') {
            return $detected === $mime && str_starts_with($bytes,'%PDF-')
                && str_contains(substr($bytes, -2048), '%%EOF');
        }
        if (str_starts_with($mime, 'image/')) {
            return $detected === $mime && (@getimagesizefromstring($bytes)['mime'] ?? '') === $mime;
        }
        if ($ext === 'txt' || $ext === 'csv') {
            return in_array($detected, ['text/plain','text/csv','text/tab-separated-values'], true)
                && !preg_match('/[\x00-\x08\x0B\x0E-\x1F]/', $bytes);
        }
        return str_starts_with($bytes, "PK\x03\x04") && self::office($bytes, $ext);
    }

    /** Inspect ZIP directory and the bounded content-type manifest only. No extraction. */
    private static function office(string $bytes, string $ext): bool
    {
        $dir = mcpcube_ticket::directory();
        $path = tempnam($dir, 'office-');
        if (!$path) return false;
        $zip = new ZipArchive();
        $opened = false;
        try {
            if (dirname($path) !== $dir || file_put_contents($path, $bytes) !== strlen($bytes)
                || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) return false;
            $opened = true;
            if ($zip->numFiles > 4096) return false;
            $seen = [];
            for ($i=0; $i<$zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat || ($stat['encryption_method'] ?? 0) !== 0) return false;
                $name = strtolower($stat['name']);
                if (isset($seen[$name]) || str_contains($name,'\\') || str_starts_with($name,'/')
                    || preg_match('~(?:^|/)(?:\.\.|activex|embeddings|macrosheets)(?:/|$)|vba(project|data)|\.(?:exe|dll|cmd|bat|js|ps1|vbs|com|msi)$~', $name)) return false;
                $seen[$name] = true;
            }
            $main = $ext === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
            $type = $ext === 'docx' ? 'wordprocessingml.document' : 'spreadsheetml.sheet';
            $manifest = $zip->statName('[Content_Types].xml');
            if (!$zip->statName($main) || !$manifest || $manifest['size'] > 262144) return false;
            $xml = $zip->getFromName('[Content_Types].xml', 262145);
            if (!$xml || str_contains($xml, "\x00") || stripos($xml, '<!DOCTYPE') !== false || preg_match('/macroEnabled|vbaProject|activeX/i',$xml)) return false;
            $doc = new DOMDocument();
            if (!@$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) return false;
            $found = false;
            foreach ($doc->getElementsByTagName('*') as $node) {
                $ct = $node->getAttribute('ContentType');
                if (preg_match('/macroEnabled|vbaProject|activeX/i', $ct)) return false;
                if ($node->localName === 'Override' && $node->getAttribute('PartName') === '/'.$main
                    && $ct === "application/vnd.openxmlformats-officedocument.$type.main+xml") $found = true;
            }
            return $found;
        } finally {
            if ($opened) $zip->close();
            @unlink($path);
        }
    }
}
