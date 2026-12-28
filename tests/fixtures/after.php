<?php
// Admin-only file in Roundcube's config directory, outside the document root.
return [
    'origin' => 'https://webmail.example.test',
    'mailboxes' => ['first@example.test', 'second@alternate.test'], // Exact usernames, no patterns.
    'runtime' => '/run/mcpcube',
];
