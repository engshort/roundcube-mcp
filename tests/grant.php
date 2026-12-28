<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($app)) exit(1);
require __DIR__.'/db.php';
$db=$app->db=new FixtureDB();
$verifier=str_repeat('a',64);
$common=['client_id'=>mcpcube_oauth::CHATGPT_CLIENT_ID,'redirect_uri'=>mcpcube_oauth::CHATGPT_REDIRECT,'resource'=>mcpcube_oauth::pluginResource()];
if ($mode==='grant_start') {
    $_GET=$common+['response_type'=>'code','code_challenge_method'=>'S256','code_challenge'=>mcpcube_oauth::challenge($verifier),'state'=>'sample'];
    if (getenv('TEST_SCOPE') !== false) $_GET['scope']=getenv('TEST_SCOPE');
    mcpcube_oauth::authorize();
}
if ($mode==='grant_approve' || $mode==='grant_consent') {
    $app->user=new rcube_user(1,['user_id'=>1,'language'=>'en_US','username'=>'pilot@example.test','preferences'=>'']);
    $_SESSION+=['password'=>$app->encrypt('test-pass'),'storage_host'=>'127.0.0.1','storage_port'=>993,'storage_ssl'=>'ssl'];
    $row=$db->query('SELECT * FROM mcpcube_device_codes ORDER BY id DESC LIMIT 1')[0];
    if ($mode==='grant_consent') {
        $app->output=new class extends rcmail_output_cli {
            function get_skin_file($path) {return null;}
        };
        echo (new ReflectionMethod(mcpcube_device_flow::class,'render_page'))->invoke(new mcpcube_device_flow(),$row);
        exit;
    }
    if ($selected=getenv('TEST_GRANT')) $_POST['_scopes']=explode(' ',$selected);
    $method=new ReflectionMethod(mcpcube_device_flow::class,'approve');
    echo $method->invoke(new mcpcube_device_flow(),$row,time(),mcpcube_policy::lifetime());
    exit;
}
$_SERVER['REQUEST_METHOD']='POST';
$data=trim(stream_get_contents(STDIN));
$_POST=$common+($mode==='grant_exchange'
    ? ['grant_type'=>'authorization_code','code_verifier'=>$verifier,'code'=>$data]
    : ['grant_type'=>'refresh_token','refresh_token'=>$data]);
mcpcube_oauth::token();
