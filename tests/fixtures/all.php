<?php
// Self-service enrollment. Each OAuth grant still requires a verified 2FA login and consent.
return [
    'origin' => 'https://webmail.example.test',
    'all_users' => true,
    'download_pilot' => ['first@example.test','second@alternate.test'],
    'imap_routes' => ['support@route.test'=>'ssl://mail.example.test:993'],
    'mailboxes' => [],
    'grant_days' => 90,
    'credential_dir' => '/var/lib/mcpcube/credentials',
    // Read existing short grants in place until their original expiry.
    'runtime' => '/run/mcpcube',
];
