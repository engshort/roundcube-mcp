<?php
declare(strict_types=1);
// Drive both the real tool dispatcher and web startup hook using an isolated database and IMAP fixture.
if (PHP_SAPI !== 'cli' || !str_starts_with((string)getenv('ROUNDCUBE_CONFIG_DIR'), '/tmp/tmp.')) exit(1);
define('RCUBE_PLUGINS_DIR', getenv('ROUNDCUBE_CONFIG_DIR') . '/plugins/');
require getenv('ROUNDCUBE_ROOT') . '/program/include/iniset.php';
require __DIR__.'/mocks.php';
$_SERVER['HTTPS']='on';
$_SERVER['HTTP_HOST']='webmail.example.test';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/mcp/attachment';
$_SESSION=['language'=>'en_US'];
$app=(new ReflectionClass(DownloadTestApp::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(rcube::class,'instance'))->setValue(null,$app);
$app->plugins=rcube_plugin_api::get_instance();
$app->config=new rcube_config();
$app->task='login';
$app->output=new rcmail_output_cli();
$app->user=new rcube_user();
require __DIR__.'/db.php';
$db=$app->db=new FixtureDB();
$app->plugins->load_plugins(['twofactor_gauthenticator','mcpcube']);
$app->plugins->init($app,'login');
$storage=$app->storage=new FixtureMailbox();
$storage->conn->wire=chunk_split(base64_encode(stream_get_contents(STDIN)));
$storage->name='testfaktura.pdf';
if (!is_dir(MCPCUBE_TEST_DOWNLOADS)) mkdir(MCPCUBE_TEST_DOWNLOADS,0700);
file_put_contents(RCUBE_CONFIG_DIR.'mcpcube-downloads','all');
if ($argv[1]==='replay') {
    $_SERVER['MCPCUBE_TICKET']=file_get_contents(RCUBE_CONFIG_DIR.'fixture.token');
    register_shutdown_function(static function() {if (http_response_code()!==404) exit(3);});
} else {
    $id=mcpcube_crypto::random_hex(32);
    mcpcube_policy::save($id,mcpcube_crypto::encrypt_secret('test-pass','imap-password:'.$id,mcpcube_crypto::config_key()));
    $token=mcpcube_crypto::random_bearer_token(true).'.'.(time()+900);
    $db->query("INSERT INTO mcpcube_agents(user_id,credential_key,token_hash,imap_host,label,scopes,created,expires)
         VALUES (1,?,?,'ssl://127.0.0.1:993','fixture','mail.read',CURRENT_TIMESTAMP,datetime('now','+1 hour'))",
         $id,mcpcube_crypto::hash_token($token));
    $ctx=mcpcube_auth_context::from_bearer_token($token);
    $tool=mcpcube_plugin_tools::server($ctx);
    $call=fn($name,$args)=>$tool->handle(['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/call',
        'params'=>['name'=>$name,'arguments'=>$args]],$ctx)['result'];
    $msg=$call('read_message',['uid'=>42])['structuredContent']['message'];
    $result=$call('download_attachment',['folder'=>$msg['folder'],'uid'=>$msg['uid'],'uidvalidity'=>$msg['uidvalidity'],
        'part_id'=>$msg['attachments'][0]['part_id'],'delivery'=>$argv[1]]);
    $ctx->close();
    if ($argv[1]==='embedded') {
        echo base64_decode($result['content'][1]['resource']['blob'],true);
        exit;
    }
    $_SERVER['MCPCUBE_TICKET']=basename($result['structuredContent']['download_url']);
    file_put_contents(RCUBE_CONFIG_DIR.'fixture.token',$_SERVER['MCPCUBE_TICKET']);
}
$app->plugins->exec_hook('startup',['task'=>'login','action'=>'']);
exit(2);
