<?php
declare(strict_types=1);
// No database or active accounts involved.
class rcmail {
    public static object $app;
    public static function get_instance() {return self::$app;}
    public function get_dbh() {return $this;}
    public function table_name($name,$quoted) {return $name;}
    public function get($name) {return 'unit test fixture';}
    public function query($sql,...$params) {return true;}
    public function is_error() {return false;}
    public function affected_rows() {return 0;}
    public $user,$config;
}
require 'plugins/twofactor_gauthenticator/Passkeys.php';
$app=rcmail::$app=new rcmail();
$app->config=$app;
$app->user=(object)['ID'=>11];
$keys=new RoundcubePasskeys('https://webmail.example.test', 'fixture');
$enrollment=(new ReflectionProperty($keys,'enrollment'))->getValue($keys);
$nonce=base64_encode(random_bytes(32));
$state=[$enrollment,'login',$nonce,time()+120];
foreach(['account','origin','replacement','expired','purpose','replay'] as $test) {
    $app->user->ID=$test==='account'?12:11;
    $service=new RoundcubePasskeys($test==='origin'?'https://second.example.test':'https://webmail.example.test', $test==='replacement'?'other':'fixture');
    $_SESSION['roundcube_webauthn']=$state;
    if ($test==='expired') $_SESSION['roundcube_webauthn'][3]=time()-1;
    try {
        $service->finish($test==='purpose'?'register':'login','{}','');
        throw new LogicException('should reject');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== ($test==='replay'?'Stale operation':'Invalid challenge') || isset($_SESSION['roundcube_webauthn'])) throw $e;
        echo "OK rejected $test\n";
    }
}
foreach (['en_US','sv_SE','pl_PL'] as $locale) {
    $_SESSION['language']=$locale;
    $strings=require 'plugins/twofactor_gauthenticator/security-text.php';
    if (count(array_filter($strings))!==count($strings)) throw new LogicException('missing text');
    echo "$locale ", count($strings), " labels\n";
}
