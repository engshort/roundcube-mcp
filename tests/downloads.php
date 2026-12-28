<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($app) || !$app instanceof DownloadTestApp) exit(1);
require __DIR__.'/db.php';
$db=$app->db=new FixtureDB();
$storage=$app->storage=new FixtureMailbox();
mkdir(MCPCUBE_TEST_DOWNLOADS,0700);
$flag=RCUBE_CONFIG_DIR.'mcpcube-downloads';
$key=mcpcube_crypto::random_hex(32);
mcpcube_policy::save($key,mcpcube_crypto::encrypt_secret('test-pass','imap-password:'.$key,mcpcube_crypto::config_key()));
$db->query("DELETE FROM mcpcube_agents");
$token=mcpcube_crypto::random_bearer_token(true).'.'.(time()+900);
$db->query("INSERT INTO mcpcube_agents(user_id,credential_key,token_hash,imap_host,label,scopes,created,expires)
 VALUES (1,?,?,'ssl://127.0.0.1:993','fixture','mail.read',CURRENT_TIMESTAMP,datetime('now','+1 hour'))",
 $key,mcpcube_crypto::hash_token($token));
$ctx=mcpcube_auth_context::from_bearer_token($token);
function names($ctx) {
    $tools=mcpcube_plugin_tools::server($ctx)->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],$ctx);
    return array_column($tools['result']['tools'],'name');
}
check(count(names($ctx))===4,'downloads off by default');
file_put_contents($flag,'pilot');
check(count(names($ctx))===4 && mcpcube_download::enabled('second@alternate.test')
    && mcpcube_download::enabled('first@example.test')
    && !mcpcube_download::enabled('not-second@alternate.test'), 'pilot limited to both accounts');
file_put_contents($flag,'all');
check(names($ctx)===['list_mail_folders','list_messages','search_messages','read_message','download_attachment'], 'five tools for active mail.read grant');
$server=mcpcube_plugin_tools::server($ctx);
$call=fn($name,$args)=>$server->handle(['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/call',
    'params'=>['name'=>$name,'arguments'=>$args]],$ctx)['result'];
$args=['folder'=>'INBOX','uid'=>42,'uidvalidity'=>71,'part_id'=>'2'];
$get=fn($overrides=[])=>$call('download_attachment',$overrides+$args);
$pdf="%PDF-1.6\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
$storage->conn->wire=chunk_split(base64_encode($pdf));
$message=$call('read_message',['uid'=>42])['structuredContent']['message'];
check($message['attachments'][0]['part_id']==='2' && $message['uidvalidity']===71 && !isset($message['attachments'][0]['blob']), 'read_message returns folder version, no payload');
function verifyEmbedded($result, $data) {
    if (!empty($result['isError'])) throw new RuntimeException($result['content'][0]['text']);
    check($result['content'][1]['type']==='resource'
        && base64_decode($result['content'][1]['resource']['blob'],true)===$data
        && $result['structuredContent']['sha256']===hash('sha256',$data)
        && $result['structuredContent']['size']===strlen($data)
        && !isset($result['structuredContent']['blob']), 'byte match '.$result['structuredContent']['filename']);
}
verifyEmbedded($get(),$pdf);
check(str_contains($storage->conn->request,'UID FETCH 42 (BODY.PEEK[2]<0.'),'IMAP PEEK, no seen flag');
foreach ([['part_id'=>'1'],['part_id'=>'2.0'],['part_id'=>'2.3'],['uid'=>43],['uidvalidity'=>72],
    ['delivery'=>'other'],['mailbox'=>'other'],['folder'=>'other']] as $bad) {
    if (empty($get($bad)['isError'])) throw new RuntimeException('Unexpected acceptance '.json_encode($bad));
}
$storage->sizeError=1;
check(!empty($get()['isError']),'truncated response refused');
$storage->sizeError=0;
function linkToken($get) {
    $r=$get(['delivery'=>'link']);
    $meta=$r['structuredContent']??[];
    if (($meta['expires_in']??0)!==300 || $meta['single_use']!==true ||
        !preg_match('~^https://webmail\.example\.test/mcp/attachment/([a-f0-9]{64})$~D',$meta['download_url'],$m))
        throw new RuntimeException('Expected one-time link');
    return $m[1];
}
function rejected($ticket,$label) {
    try { mcpcube_download::redeem($ticket); }
    catch (mcpcube_auth_error|mcpcube_tool_error $e) {check(true,$label); return;}
    throw new RuntimeException($label);
}
$t=linkToken($get);
$ticketPath=fn($t)=>MCPCUBE_TEST_DOWNLOADS.'/'.hash('sha256',$t).'.ticket';
$payload=file_get_contents($ticketPath($t));
check((fileperms($ticketPath($t))&0777)===0600 && !str_contains($payload,'faktura') && !str_contains($payload,$key)
    && !str_contains($payload,$token) && !str_contains($payload,$t),'private encrypted ticket');
$db->query('UPDATE mcpcube_agents SET token_hash=?',hash('sha256','rotated'));
check(mcpcube_download::redeem($t)[1]===$pdf,'single GET after access token rotation');
rejected($t,'second GET denied');
$t=linkToken($get);
file_put_contents($flag,'off');
rejected($t,'disabled switch invalidates tickets');
check(!empty($get()['isError']),'disabled switch also checked on call');
file_put_contents($flag,'all');
$t=linkToken($get);
$app->factor=false;
rejected($t,'factor removed');
$app->factor=true;
$t=linkToken($get);
$db->query('UPDATE mcpcube_agents SET revoked=CURRENT_TIMESTAMP');
rejected($t,'revoked grant');
$db->query('UPDATE mcpcube_agents SET revoked=NULL');
$t=linkToken($get);
$storage->validity++;
rejected($t,'folder recreated');
$storage->validity--;
$t=linkToken($get);
$storage->conn->wire=base64_encode($pdf."\n");
rejected($t,'file changed');
$t=linkToken($get);
$path=$ticketPath($t);
$aad='attachment:'.hash('sha256',$t);
$ref=json_decode(mcpcube_crypto::decrypt_secret(file_get_contents($path),$aad,mcpcube_crypto::config_key()),true);
$ref['expires']=time();
file_put_contents($path,mcpcube_crypto::encrypt_secret(json_encode($ref),$aad,mcpcube_crypto::config_key()));
rejected($t,'expired after 300 seconds');
$t=linkToken($get);
$db->query("UPDATE mcpcube_agents SET expires=datetime('now','-1 second')");
rejected($t,'expired grant');
$db->query("UPDATE mcpcube_agents SET expires=datetime('now','+1 hour')");
$t=linkToken($get);
file_put_contents($ticketPath($t), 'damaged');
rejected($t,'corrupted encrypted reference');
$storage->name='rapport.csv';
$storage->encoding='quoted-printable';
$csv="namn,belopp\r\nÅsa,27\r\n";
$storage->conn->wire=quoted_printable_encode($csv);
verifyEmbedded($get(),$csv);
$storage->encoding='8bit';
$storage->name='förslag.txt';
$storage->conn->wire="Hej världen!\n";
verifyEmbedded($get(), $storage->conn->wire);
foreach (['png','gif','jpeg','webp'] as $ext) {
    $im=imagecreatetruecolor(5,5);
    ob_start();
    ('image'.$ext)($im);
    $storage->name='bild.'.$ext;
    $storage->conn->wire=ob_get_clean();
    verifyEmbedded($get(), $storage->conn->wire);
}
function document(string $ext,bool $macro=false): string {
    $path=MCPCUBE_TEST_DOWNLOADS.'/test.zip';
    $z=new ZipArchive();
    $z->open($path, ZipArchive::CREATE|ZipArchive::OVERWRITE);
    $main=$ext==='xlsx'?'xl/workbook.xml':'word/document.xml';
    $type=$ext==='xlsx'?'spreadsheetml.sheet':'wordprocessingml.document';
    $z->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/'.$main.'" ContentType="application/vnd.openxmlformats-officedocument.'.$type.'.main+xml"/></Types>');
    $z->addFromString($main,'<test/>');
    if ($macro) $z->addFromString('word/vbaProject.bin','fixture');
    $z->close();
    $bytes=file_get_contents($path);
    unlink($path);
    return $bytes;
}
foreach (['docx','xlsx'] as $ext) {
    $storage->name='rapport.'.$ext;
    $storage->conn->wire=document($ext);
    verifyEmbedded($get(), $storage->conn->wire);
}
foreach ([['macro.docx',document('docx',true)],['fake.xlsx',document('docx')],['bad.pdf',"MZ\0exe"],['../bad.pdf',$pdf],
    ['malicious.exe',$pdf],['script.txt','<html><script>1</script></html>'],['spreadsheet.xlsm',document('xlsx')],["file\r\n.pdf",$pdf],
    ['not-image.jpeg',$pdf],['zip.txt',document('xlsx')],['fake.pdf',document('docx')]] as [$filename,$data]) {
    $storage->name=$filename;
    $storage->conn->wire=$data;
    if (empty($get()['isError'])) throw new RuntimeException('Unexpected file accepted: '.json_encode($filename));
}
check(!glob(MCPCUBE_TEST_DOWNLOADS.'/office-*'),'type mismatches, macro, path and executable rejected, no temp files left');
$storage->name='stor.pdf';
$storage->encoding='base64';
$storage->conn->wire=chunk_split(base64_encode('%PDF-1.6'.str_repeat('a',10000001-13).'%%EOF'));
check(!empty($get()['isError']), '10,000,001 decoded bytes refused');
$storage->conn->wire='';
$bytes='%PDF-1.6'.str_repeat('a',10000000-13).'%%EOF';
$storage->conn->wire=chunk_split(base64_encode($bytes));
$r=$get();
verifyEmbedded($r,$bytes);
check(strlen(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)) < 13336000,'10 MB embedded only once, serialized under 128 MiB memory limit');
unset($r,$bytes);
echo 'Peak memory ',memory_get_peak_usage(true)," bytes\n";
$storage->conn->wire=base64_encode($pdf);
$storage->name='faktura.pdf';
$locks=[];
for ($i=0;$i<2;$i++) {
    $locks[$i]=fopen(MCPCUBE_TEST_DOWNLOADS.'/slot-'.$i,'c');
    flock($locks[$i], LOCK_EX);
}
check(!empty($get()['isError']),'third simultaneous download refused');
foreach ($locks as $fp) fclose($fp);
$t=linkToken($get);
$jobs=[];
for ($i=0; $i<2; $i++) {
    $jobs[]=proc_open(['php',__DIR__.'/claim.php'],[0=>['pipe','r'],1=>['file','/dev/null','w'],2=>STDERR],$pipes);
    fwrite($pipes[0],$t);
    $inputs[]=$pipes[0];
}
foreach ($inputs as $input) fclose($input);
$codes=array_map('proc_close',$jobs);
sort($codes);
check($codes===[0,3] && !glob(MCPCUBE_TEST_DOWNLOADS.'/*.ticket*'),'only one process can consume a ticket');
mcpcube_policy::forget($key);
echo "Download tests passed\n";
