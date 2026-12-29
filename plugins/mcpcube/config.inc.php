<?php
$config = [
    'mcpcube_public_url' => mcpcube_policy::origin(),
    'mcpcube_server_name' => mcpcube_policy::serverName(),
    'mcpcube_available_scopes' => mcpcube_scopes::available(),
    'mcpcube_default_scopes' => ['mail.read'],
    'mcpcube_token_ttl' => mcpcube_policy::lifetime(),
    'mcpcube_oauth_access_ttl' => 900,
    'mcpcube_max_agents_per_user' => 5,
];
