<?php
declare(strict_types=1);

final class mcpcube_attachments
{
    // Resolve once, pin a public IPv4 address, use TLS only, never forward credentials or follow redirects.
    public static function upload(array $args): array
    {
        $file=$args['file'];
        $name=$file['file_name']??$args['filename']??'';
        $url=$file['download_url'];
        $host=strtolower((string)parse_url($url,PHP_URL_HOST));
        if (!$name || !preg_match('~^https://[a-z0-9.-]+/~iD',$url)
            || !preg_match('/^(?:[a-z0-9-]+\.)+oaiusercontent\.com$/D',$host)) {
            throw new mcpcube_tool_error('Select a named ChatGPT file or attach the file in Roundcube.');
        }
        $ip=gethostbyname($host);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) {
            throw new mcpcube_tool_error('File host unavailable.');
        }
        $bytes='';
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RESOLVE=>["$host:443:$ip"],CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_WRITEFUNCTION=>static function($ch,$buf) use (&$bytes) {
                if (strlen($bytes)+strlen($buf)>mcpcube_file::MAX_BYTES) return 0;
                $bytes.=$buf;
                return strlen($buf);
            }]);
        if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) {
            throw new mcpcube_tool_error('Upload unavailable or too large. Attach directly in Roundcube.');
        }
        return mcpcube_file::validate($name,$bytes);
    }

    public static function add(array &$files,array $file): void
    {
        $size=$file[0]['size'];
        foreach ($files as $old) $size+=$old[0]['size'];
        if ($size>15000000 || count($files)>=25) throw new mcpcube_tool_error('Draft attachment limit exceeded (25 files, 15 MB total).');
        $files[]=$file;
    }
}
