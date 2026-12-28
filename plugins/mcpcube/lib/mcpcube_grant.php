<?php

declare(strict_types=1);

final class mcpcube_grant
{
    public static function terms(int $start): array
    {
        $ttl = (int) rcmail::get_instance()->config->get('mcpcube_token_ttl', 3600);
        $ttl = max(1, min(mcpcube_policy::lifetime(), $ttl));
        return [$ttl => $start + $ttl];
    }

    public static function accessLifetime(): int
    {
        $ttl = (int) rcmail::get_instance()->config->get('mcpcube_oauth_access_ttl', 900);
        return max(1, min(900, $ttl));
    }

}
