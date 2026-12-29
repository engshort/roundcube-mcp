<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('ROUNDCUBE_CONFIG_DIR')) exit(1);
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e->getMessage()." at ".$e->getFile()." line ".$e->getLine().PHP_EOL); exit(1); });
function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException("Failed: $test");
    echo "OK $test\n";
}
define('RCUBE_PLUGINS_DIR', getenv('ROUNDCUBE_CONFIG_DIR') . '/plugins/');
require getenv('ROUNDCUBE_ROOT') . '/program/include/iniset.php';
$mode = $argv[1];
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = $mode === 'wronghost' ? 'other.example.test' : 'webmail.example.test';
$_SERVER['REQUEST_METHOD'] = $mode === 'missing' ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = match($mode) {
    'metadata' => '/.well-known/oauth-protected-resource/mcp/abeon',
    'auth' => '/.well-known/oauth-authorization-server',
    'legacy' => '/mcp',
    default => '/mcp/abeon',
};
$_SESSION = ['language'=>'en_US'];
if ($mode==='v2') require __DIR__.'/v2_fixtures.php';
if ($mode === 'downloads') require __DIR__.'/mocks.php';
$app = (new ReflectionClass($mode === 'v2' ? V2App::class : ($mode === 'downloads' ? DownloadTestApp::class : rcmail::class)))->newInstanceWithoutConstructor();
(new ReflectionProperty(rcube::class, 'instance'))->setValue(null, $app);
$app->plugins = rcube_plugin_api::get_instance();
$app->config = new rcube_config();
$app->task = $mode === 'tools' ? 'settings' : 'login';
$app->output = new rcmail_output_cli();
$app->db = new stdClass();
$app->user = new rcube_user();
if (str_starts_with($mode,'enroll')) {
    $app->task='settings';
    $app->user=new rcube_user(1,['user_id'=>1,'language'=>'en_US',
        'username'=>$mode==='enroll_other'?'other@example.test':'pilot@example.test','preferences'=>'']);
    if ($mode==='enroll_alias') $_SERVER['HTTP_HOST']='other.example.test';
}
if ($mode === 'multi') {
    $app->task='settings';
    $app->user=new rcube_user(3,['user_id'=>3,'language'=>'en_US','username'=>$argv[2],'preferences'=>'']);
    $_SERVER['HTTP_HOST']=$argv[5]??'webmail.example.test';
}
if (in_array($mode, ['otp','saved','unconfigured','routes','webmail'],true)) {
    $app->task=in_array($mode,['otp','webmail'],true)?'mail':'settings';
    $now=time();
    require_once RCUBE_PLUGINS_DIR.'twofactor_gauthenticator/PHPGangsta/GoogleAuthenticator.php';
    $secret=(new PHPGangsta_GoogleAuthenticator())->createSecret();
    $prefs=in_array($mode,['unconfigured','webmail'],true)?[]:[
        'twofactor_gauthenticator'=>$app->encrypt(json_encode(['activate'=>true,'secret'=>$secret,'recovery_codes'=>[]]))
    ];
    $app->user=new rcube_user(12,['user_id'=>12,'language'=>'en_US','username'=>'new@future.example','preferences'=>serialize($prefs)]);
    $_SESSION+=['user_id'=>12,'login_time'=>$now,'password'=>$app->encrypt('test-pass'),
        'twofactor_gauthenticator_login'=>$now];
    if ($mode==='saved') $_SESSION['twofactor_gauthenticator_2FA_login']=$now;
    if ($mode==='otp') {
        $_SERVER['REQUEST_METHOD']='POST';
        $_POST['_code_2FA']=(new PHPGangsta_GoogleAuthenticator())->getCode($secret);
    }
}
$app->plugins->load_plugins(str_starts_with($mode,'closed') ? ['mcpcube'] : ['twofactor_gauthenticator', 'mcpcube']);
$app->plugins->init($app, $app->task);
$plugin = $app->plugins->get_plugin('mcpcube');
if ($mode==='v2') {require __DIR__.'/v2.php';exit;}
if ($mode==='downloads') {
    require __DIR__.'/downloads.php';
    exit;
}
if ($mode==='webmail') {
    $args=$app->plugins->exec_hook('ready',['task'=>'mail','action'=>'']);
    check($args['task']==='mail' && !mcpcube_session::verified() && !$app->config->get('force_enrollment_users'),'ordinary webmail without enrollment');
    exit;
}
if ($mode==='otp') {
    register_shutdown_function(static function() {
        if (!mcpcube_session::verified()) exit(1);
        $_SESSION['user_id']=13;
        if (mcpcube_session::verified()) exit(1);
        echo "OK TOTP login verified and linked to correct user ID\n";
    });
    $app->plugins->exec_hook('ready',['task'=>'mail','action'=>'']);
    exit(1);
}
if ($mode==='saved'||$mode==='unconfigured') {
    register_shutdown_function(static function() {if (http_response_code()!==403) exit(1);});
    $plugin->pair();
    exit(1);
}
if ($mode==='routes') {
    check(mcpcube_policy::active() && !mcpcube_policy::allowed('') && !mcpcube_policy::allowed(' '), 'empty usernames rejected');
    check(mcpcube_auth_context::imapEndpoint()==='ssl://127.0.0.1:993', 'default route for new users');
    check(mcpcube_auth_context::imapEndpoint('support@route.test')==='ssl://mail.example.test:993', 'existing alternate IMAP route');
    check(mcpcube_auth_context::imapEndpoint('other@route.test')==='ssl://127.0.0.1:993', 'routing limited to designated account');
    check(mcpcube_oauth::metadata()['scopes_supported']===['mail.read'], 'only mail.read');
    exit;
}
if ($mode === 'multi') {
    $actions=(new ReflectionProperty(rcube_plugin_api::class,'actions'))->getValue($app->plugins);
    $two=isset($actions['plugin.twofactor_gauthenticator']);
    $settings=$app->plugins->exec_hook('settings_actions',['actions'=>[]]);
    $mcp=in_array('plugin.mcpcube-agents',array_column($settings['actions'],'action'),true);
    if ($two !== (bool)$argv[3] || $mcp !== (bool)$argv[4]) throw new RuntimeException('Unexpected account policy');
    exit;
}
if (str_starts_with($mode, 'grant_')) require __DIR__.'/grant.php';
if ($mode === 'enroll_check') {
    $ga=new PHPGangsta_GoogleAuthenticator();
    $secret=$ga->createSecret();
    $_SERVER['REQUEST_METHOD']='POST';
    $_COOKIE[ini_get('session.name')]='fixture';
    $_POST=['_token'=>$app->get_request_token(),'code'=>$ga->getCode($secret),'secret'=>$secret];
    register_shutdown_function(static function() {
        if (($_SESSION['mcpcube_pending_factor'][0]??null)!==1) exit(1);
    });
    $app->plugins->exec_action('plugin.twofactor_gauthenticator-checkcode');
    exit(1);
}
if (str_starts_with($mode,'enroll')) {
    $actions=(new ReflectionProperty(rcube_plugin_api::class,'actions'))->getValue($app->plugins);
    check(isset($actions['plugin.twofactor_gauthenticator'])===($mode==='enroll'),$mode.' settings visibility');
    check(!mcpcube_policy::active() && !isset($actions['plugin.mcpcube-pair']), 'MCP closed during enrollment');
    exit;
}
if ($mode === 'closed_request' || $mode === 'pilot_403') {
    register_shutdown_function(static function() {
        if (http_response_code() !== 403) exit(1);
    });
    $app->plugins->exec_hook('startup',['task'=>'login','action'=>'']);
    exit(1);
}
if ($mode === 'closed') {
    $_SERVER['REQUEST_URI']='/';
    check($app->plugins->exec_hook('startup',['task'=>'login','action'=>''])['task']==='login', 'webmail startup unchanged');
    check(!mcpcube_policy::active() && !mcpcube_policy::allowed('pilot@example.test'), 'empty allowlist closes access');
    exit;
}
if ($mode !== 'tools') {
    $app->plugins->exec_hook('startup', ['task'=>'login','action'=>'']);
    echo json_encode(['closed'=>!mcpcube_policy::active()]);
    exit;
}
check(mcpcube_policy::active() && mcpcube_policy::allowed('pilot@example.test')
    && mcpcube_policy::allowed('other@example.test') === mcpcube_policy::allUsers(), 'account policy');
check(!mcpcube_session::verified(), 'absent 2FA refused');
$now = time();
$_SESSION += ['user_id'=>1, 'login_time'=>$now, 'password'=>'test',
    'twofactor_gauthenticator_login'=>$now, 'twofactor_gauthenticator_2FA_login'=>$now];
$prefs = ['twofactor_gauthenticator'=>$app->encrypt(json_encode(['activate'=>true,'secret'=>'fixture']))];
$app->user = new rcube_user(1,['user_id'=>1,'language'=>'en_US','username'=>'pilot@example.test','preferences'=>serialize($prefs)]);
check(!mcpcube_session::verified(), 'factor enrollment alone insufficient');
$_SESSION['mcpcube_verified_user']=1;
check(mcpcube_session::verified(), 'encrypted factor and verified session timestamps');
$_SESSION['twofactor_gauthenticator_2FA_login']--;
check(!mcpcube_session::verified(), 'stale 2FA refused');
$_SESSION['twofactor_gauthenticator_2FA_login']++;
check(!mcpcube_session::recent(), 'pre-upgrade session must step up');
$_SESSION['rc_factor_time']=$now;
foreach (['totp', 'passkey', 'recovery'] as $method) {
    $_SESSION['rc_factor_method']=$method;
    check(mcpcube_session::recent() === ($method !== 'recovery'), $method.' consent policy');
}
$_SESSION['rc_factor_method']='passkey';
foreach (['login_time','twofactor_gauthenticator_login','twofactor_gauthenticator_2FA_login','rc_factor_time'] as $field) {
    $_SESSION[$field]=$now-301;
}
check(mcpcube_session::verified() && !mcpcube_session::recent(), 'five-minute limit independent of web session');
foreach (['login_time','twofactor_gauthenticator_login','twofactor_gauthenticator_2FA_login','rc_factor_time'] as $field) {
    $_SESSION[$field]=$now;
}
$long = mcpcube_policy::allUsers();
$ttl = $long ? 7776000 : 3600;
check(mcpcube_grant::terms($now) === [$ttl=>$now+$ttl], "grant cap in seconds: $ttl");
check(mcpcube_grant::accessLifetime() === 900, 'access token limited to 15 minutes');
$key = mcpcube_crypto::config_key();
$id = mcpcube_crypto::random_hex(32);
mcpcube_policy::save($id, mcpcube_crypto::encrypt_secret('test-password','imap-password:'.$id,$key));
$dir = getenv('ROUNDCUBE_CONFIG_DIR');
$path = $dir . ($long ? '/disk/' : '/runtime/') . $id;
check(is_file($path) && (fileperms($path)&0777)===0600 && !str_contains(file_get_contents($path),'test-password'), 'encrypted and restricted credential');
touch($path,$now-$ttl+120);
clearstatcache();
check(mcpcube_crypto::decrypt_secret(mcpcube_policy::read($id),'imap-password:'.$id,$key)==='test-password','usable just before expiry');
touch($path,$now-$ttl);
clearstatcache();
check(mcpcube_policy::read($id)==='', 'credential expiry');
mcpcube_policy::forget($id);
check(!file_exists($path), 'credential removal');
if ($long) {
    $old = "$dir/runtime/$id";
    file_put_contents($old,'fixture');
    chmod($old,0600);
    check(mcpcube_policy::read($id)==='fixture', 'old one-hour grant remains readable');
    touch($old,$now-3601);
    clearstatcache();
    check(mcpcube_policy::read($id)==='', 'no extension for old grant');
    mcpcube_policy::forget($id);
}
require RCUBE_PLUGINS_DIR.'mcpcube/lib/mcpcube_settings.php';
check(str_contains(mcpcube_settings::render([],true),'https://webmail.example.test/mcp/abeon'), 'settings URL');
check(str_contains(mcpcube_settings::render([],false),'Sign out of webmail'), 'enrolled account gets sign-in instructions');
$app->output = new class extends rcmail_output_cli {
    function get_skin_file($path) {return null;}
};
$consent=(new ReflectionMethod(mcpcube_device_flow::class,'render_page'))->invoke(new mcpcube_device_flow(),[
    'user_code'=>'ABCD-EFGH','requested_scopes'=>'mail.read','client_label'=>'Test client','oauth_request_id'=>'test'
]);
check(str_contains($consent,'name="_grant_seconds" value="'.$ttl.'"') && !str_contains($consent,'name="_months"')
    && str_contains($consent,'pilot@example.test') && str_contains($consent,'encrypted copy of your IMAP password') === $long
    && str_contains($consent,'90 days') === $long, 'consent duration, mailbox and storage notice');
$app->storage = new class {
    function folder_data($folder){return ['UIDVALIDITY'=>7];}
    function get_hierarchy_delimiter(){return '/';}
    function list_folders_subscribed(){return ['INBOX'];}
    function count($folder,$which){return $which==='ALL'?3:1;}
    function set_folder($folder){}
    function set_options($options){}
    function search($folder,$query){return new rcube_result_index($folder,match($query) {
        'ALL'=>'* SEARCH 1 4 8','TEXT "Roundcube"'=>'* SEARCH 4',default=>throw new RuntimeException('unexpected query')});}
    function get_message_headers($uid,$folder){return $this->get_message($uid);}
    function get_message($uid){
        $h=new rcube_message_header();
        $h->uid=$uid; $h->subject='Roundcube'; $h->charset='UTF-8'; $h->from='example@example.test';
        return $h;
    }
    function get_body($uid){return str_repeat('å',12001);}
};
$ctx = (new ReflectionClass(mcpcube_auth_context::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($ctx,'rcmail'))->setValue($ctx,$app);
$server=mcpcube_plugin_tools::server();
$call=fn($name,$args=[])=>$server->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call',
    'params'=>['name'=>$name,'arguments'=>$args]],$ctx);
$tools=$server->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],$ctx)['result']['tools'];
check(array_column($tools,'name')===['list_mail_folders','list_messages','search_messages','read_message'], 'only four tools');
foreach ($tools as $t) if (!$t['annotations']['readOnlyHint'] || $t['securitySchemes'][0]['scopes']!==['mail.read']) throw new RuntimeException('scope');
check($call('execute_script')['error']['code']===-32602 && $call('send_message')['error']['code']===-32602,'script and send unavailable');
(new ReflectionProperty($ctx,'scopes'))->setValue($ctx,['mail.read']);
check($call('list_mail_folders')['result']['structuredContent']['folders'][0]['total']===3, 'folder count');
check(array_column($call('list_messages',['offset'=>1])['result']['structuredContent']['messages'],'uid')===[4,1], 'message order and paging');
check($call('search_messages',['query'=>'Roundcube'])['result']['structuredContent']['messages'][0]['uid']===4, 'search');
check($call('read_message',['uid'=>4,'offset'=>12000])['result']['structuredContent']['message']['body_text']==='å', 'Roundcube message and UTF-8 paging');
check($call('list_messages',['limit'=>51])['result']['isError'] && $call('read_message',['uid'=>1,'mailbox'=>'other@example.test'])['result']['isError'], 'input bounds and account isolation');
echo 'Roundcube ',RCMAIL_VERSION,' PHP ',PHP_VERSION,' Peak ',memory_get_peak_usage(true),' bytes',PHP_EOL;

require __DIR__.'/protocol_smoke.php';
