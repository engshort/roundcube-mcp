<?php
if (PHP_SAPI!=='cli' || !str_starts_with((string)getenv('ROUNDCUBE_CONFIG_DIR'), '/tmp/tmp.')) exit(1);
define('RCUBE_CONFIG_DIR',getenv('ROUNDCUBE_CONFIG_DIR').'/');
define('MCPCUBE_TEST_DOWNLOADS',RCUBE_CONFIG_DIR.'downloads');
require __DIR__.'/../plugins/mcpcube/lib/mcpcube_crypto.php';
require __DIR__.'/../plugins/mcpcube/lib/mcpcube_mcp_protocol.php';
require __DIR__.'/../plugins/mcpcube/lib/mcpcube_ticket.php';
try {
    mcpcube_ticket::consume(stream_get_contents(STDIN));
    exit(0);
} catch (mcpcube_tool_error $e) { exit(3); }
