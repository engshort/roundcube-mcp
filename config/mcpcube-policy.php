<?php
// Admin-only file in Roundcube's config directory, outside the document root.
return [
    'origin' => 'https://webmail.example.test',
    'mailboxes' => [], // Exact usernames, no patterns.
    'all_users' => false,
    'imap_routes' => [], // Optional username => ssl://host:port. Mirror existing Roundcube login routes.
    'download_pilot' => [],
    // Set grant_days to 90 and credential_dir to /var/lib/mcpcube/credentials for persistent grants.
    'runtime' => '/run/mcpcube',
];
