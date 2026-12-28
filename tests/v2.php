<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($app) || !$app instanceof V2App) exit(1);
require __DIR__.'/db.php';
define('MCPCUBE_TEST_DOWNLOADS',RCUBE_CONFIG_DIR.'downloads');
mkdir(MCPCUBE_TEST_DOWNLOADS,0700);
$app->db=new FixtureDB();
$app->user=new V2User(1,['user_id'=>1,'username'=>'pilot@example.test','language'=>'en_US','preferences'=>'']);
$app->contacts=new TestContacts();
$s=$app->storage=new V2Store();
$smtp=$app->smtp=new TestSender();
foreach (['drafts_mbox'=>'Drafts','sent_mbox'=>'Sent','trash_mbox'=>'Trash','archive_mbox'=>'Archive'] as $k=>$val) $app->config->set($k,$val);
function context($app,$scopes,$user=1) {
    $class=new ReflectionClass(mcpcube_auth_context::class);
    $ctx=$class->newInstanceWithoutConstructor();
    $class->getConstructor()->invoke($ctx,$app,1,$user,'key','hash','fixture',$scopes,[]);
    return $ctx;
}
$available=mcpcube_scopes::available();
check(count($available)===11,'all scopes');
$app->output = new class extends rcmail_output_cli {
    function get_skin_file($path) {return null;}
};
$consent=(new ReflectionMethod(mcpcube_device_flow::class,'render_page'))->invoke(new mcpcube_device_flow(),[
    'user_code'=>'ABCD-EFGH','requested_scopes'=>'mail.read,mail.send','client_label'=>'Test client','oauth_request_id'=>'test'
]);
check(str_contains($consent,'value="mail.read" checked disabled') && str_contains($consent,'value="mail.send"')
    && !str_contains($consent,'value="mail.send" checked') && !str_contains($consent,'value="mail.flags"'),'consent shows requested permissions only with writes unchecked');
check(mcpcube_scopes::select('mail.read,mail.send',[])==='mail.read','unchecked grants default read');
try {mcpcube_scopes::select('mail.read',['mail.send']);throw new Exception('escalation');} catch(RuntimeException){}
$ctx=context($app,$available);
$server=mcpcube_plugin_tools::server($ctx);
$rpc=fn($n,$a,$c=null)=>$server->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$n,'arguments'=>$a]],$c??$ctx);
$call=function($n,$a=[])use($rpc){
    $r=$rpc($n,$a);
    if (!isset($r['result']['structuredContent'])) throw new Exception($n.' '.json_encode($r));
    return $r['result']['structuredContent'];
};
$tools=$server->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],$ctx)['result']['tools'];
echo 'Registered '.count($tools)." tools\n";
check(count($tools)>=35 && count(array_unique(array_column($tools,'name')))===count($tools),'unique tools');
foreach ($tools as $t) {
    if (in_array($t['name'],['send_draft','trash_message','bulk_update_messages','create_rule','update_rule','set_rule_enabled','set_vacation','disable_vacation']))
        check(str_contains($t['description'],'explicit user confirmation in chat'),'chat instruction '.$t['name']);
}
$read=context($app,['mail.read']);
check(!empty($rpc('create_draft',[], $read)['result']['isError']),'cannot write with read token');
$req=fn()=>['request_id'=>bin2hex(random_bytes(10))];
$ref=['folder'=>'INBOX','uid'=>1,'uidvalidity'=>123];
$raw="Subject: Test\r\nMessage-ID: <test@example.test>\r\nDate: ".gmdate('r')."\r\nFrom: a@example.test\r\nTo: pilot@example.test, cc@example.test\r\nReply-To: reply@example.test\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello";
$s->save_message('INBOX',$raw);
check($call('search_messages',['seen'=>false,'since'=>'2026-03-01','from'=>'a@example.test'])['total']===1 && $s->query==='FROM "a@example.test" SINCE 01-Mar-2026 UNSEEN','filters');
check(!empty($rpc('search_messages',['before'=>'2026-02-29'])['result']['isError']),'invalid date');
check(count($call('read_thread',$ref)['messages'])===1,'thread');
check(!empty($rpc('set_message_flags',['uidvalidity'=>999,'seen'=>true]+$ref+$req())['result']['isError']),'stale UIDVALIDITY');
$call('set_message_flags',$ref+['flagged'=>true,'seen'=>false]+$req());
check(!empty($s->boxes['INBOX'][1]['flags']['FLAGGED']),'flag');
$reply=['body'=>"Hej!\nÅterkommer.",'reply_all'=>true,'signature'=>true]+$ref+$req();
$r=$call('create_reply_draft',$reply);
check($call('create_reply_draft',$reply)===$r && count($s->boxes['Drafts'])===1,'reply idempotency');
check(!isset($s->boxes['INBOX'][1]['flags']['ANSWERED']) && !$smtp->sent,'no send or reply flag on draft');
$draft=fn($r)=>array_intersect_key($r,['uid'=>1,'uidvalidity'=>1]);
$preview=$call('preview_draft',$draft($r));
check($preview['to']===['reply@example.test'] && $preview['cc']===['cc@example.test'] && str_contains($preview['body'],'Hälsningar') && $preview['in_reply_to']==='<test@example.test>','threaded reply, recipients and signature');
$v=$draft($r)+['version'=>$preview['version']];
check(!empty($rpc('update_draft',['version'=>str_repeat('f',64),'body'=>'new']+$v+$req())['result']['isError']),'stale draft version');
$updated=$call('update_draft',$v+['body'=>'Final','bcc'=>['blind@example.test']]+$req());
check(count($s->boxes['Drafts'])===1 && $r['uid']!==$updated['uid'],'draft replacement');
$preview=$call('preview_draft',$draft($updated));
$send=$draft($updated)+['version'=>$preview['version']];
check(!empty($rpc('send_draft',['version'=>str_repeat('f',64)]+$send)['result']['isError']) && !$smtp->sent,'changed send refused before SMTP');
$result=$call('send_draft',$send);
check($result['status']==='sent' && $result['sent_copy'] && $result['draft_removed'] && $result['original_flagged'],'SMTP and IMAP bookkeeping');
check($call('send_draft',$send)===$result && count($smtp->sent)===1,'no repeat send');
check(!str_contains($smtp->sent[0]['headers'],'blind@example.test') && in_array('blind@example.test',$smtp->sent[0]['targets']),'Bcc privacy');
$call('create_folder',['folder'=>'Clients']+$req());
$call('rename_folder',['folder'=>'Clients','target'=>'Customers']+$req());
check(!empty($rpc('rename_folder',['folder'=>'INBOX','target'=>'New']+$req())['result']['isError']),'protect INBOX');
$s->move=false;
check(!empty($rpc('move_message',$ref+['target'=>'Customers']+$req())['result']['isError']),'require MOVE');
$s->move=true;
$trashed=$call('trash_message',$ref+$req());
$restored=$call('restore_message',$trashed['destination']+['operation_id'=>$trashed['operation_id']]+$req());
check($restored['target']==='INBOX','restore by receipt');
$bulk=['messages'=>[$restored['destination']],'action'=>'move','target'=>'Customers']+$req();
check(!empty($rpc('bulk_update_messages',$bulk,$read)['result']['isError']),'bulk honors scope');
check($call('bulk_update_messages',$req()+$bulk)['status']==='completed','bulk move');
$c=$call('create_contact',['email'=>'a@example.test','name'=>'A']+$req());
$call('update_contact',['id'=>$c['id'],'name'=>'B']+$req());
$person=$call('get_contact',['id'=>1]);
check($person['name']==='B' && $person['email']===['a@example.test'],'contact edit retains email');
check(!empty($rpc('create_contact',['email'=>'a@example.test']+$req())['result']['isError']),'duplicate contact');
require_once '/var/lib/roundcube/plugins/managesieve/lib/Roundcube/rcube_sieve_script.php';
$app->config->set("timezone","Europe/Stockholm",true);
$rules=new mcpcube_rules($ctx);
$ext=['fileinto','imap4flags','vacation','date','relational'];
$transform=fn($n,$a,$raw)=>$rules->transform($n,$a+['version'=>hash('sha256',$raw)],$raw,$ext)['script'];
$rule=['action'=>'move','target'=>'Customers','name'=>'Test','field'=>'subject','contains'=>'Test'];
$one=$transform('create_rule',$rule,'');
$two=$transform('update_rule',['index'=>1,'action'=>'flag']+$rule,$one);
$three=$transform('set_rule_enabled',['index'=>1,'enabled'=>false],$two);
$four=$transform('set_vacation',['start'=>'2026-03-28','end'=>'2026-03-29','body'=>"Away\nBye."],$three);
$five=$transform('disable_vacation',[],$four);
foreach ([$one,$two,$three,$four,$five] as $idx=>$script) file_put_contents(RCUBE_CONFIG_DIR."$idx.sieve",$script);
check(str_contains($five,'if false') && str_contains($four,'2026-03-27T23:00:00') && str_contains($four,'2026-03-29T22:00:00'),'rule updates and vacation across DST');
try {$transform('create_rule',$rule,"if true { discard; }");throw new Exception('unsafe script');} catch(mcpcube_tool_error){}
check(!empty($app->db->query('SELECT * FROM mcpcube_audit_log')),'audit rows');
$original=$call('create_draft',['subject'=>'Dokument','body'=>"Första rad\nAndra rad",'to'=>['user@example.test']]+$req());
$mime=new Mail_mime(['eol'=>"\r\n",'head_charset'=>'UTF-8']);
$mime->setTXTBody('En fil');
$mime->addAttachment("pdf testtext\n",'text/plain','example.txt',false);
$mime->headers(['Subject'=>'Invoice','From'=>'example@example.test','To'=>'pilot@example.test','Message-ID'=>'<abc@example.test>']);
$message=$mime->getMessage();
$id=$s->save_message('INBOX',$message);
$src=['folder'=>'INBOX','uid'=>$id,'uidvalidity'=>123];
$ver=function($r)use($call,$draft){
    return $draft($r)+['version'=>$call('preview_draft',$draft($r))['version']];
};
$attached=$call('attach_to_draft',$ver($original)+['source'=>$src+['part_id'=>'2']]+$req());
$loaded=$call('preview_draft',$draft($attached));
check($loaded['attachments'][0]['filename']==='example.txt','attach selected part and preview');
$removed=$call('remove_draft_attachment',$ver($attached)+['part_id'=>'2']+$req());
check(!$call('preview_draft',$draft($removed))['attachments'],'remove attachment');
check(!empty($rpc('upload_attachment',$ver($removed)+['file'=>['file_id'=>'test','download_url'=>'https://invalid.example/file','file_name'=>'invoice.pdf']]+$req())['result']['isError']),'untrusted file source refused');
$forward=$call('create_forward_draft',$src+['to'=>['user@example.test']]+$req());
$view=$call('preview_draft',$draft($forward));
check(str_contains($view['body'],'En fil') && !$view['attachments'],'forward selects attachments explicitly');
$s->saveSent=false;
$args=$ver($forward);
$sent=$call('send_draft',$args);
check($sent['status']==='sent' && !$sent['sent_copy'] && $call('send_draft',$args)===$sent && count($smtp->sent)===2,'Sent failure cannot resend');
$s->saveSent=true;
$smtp->ok=false;
$args=$ver($removed);
$uncertain=$call('send_draft',$args);
check($uncertain['status']==='smtp_unconfirmed' && $call('send_draft',$args)===$uncertain && count($smtp->sent)===3,'uncertain delivery never retried');
check(!empty($rpc('create_draft',['subject'=>"x\r\nBcc: other@example.test",'body'=>'x']+$req())['result']['isError']),'header control characters refused');
check(!empty($rpc('bulk_update_messages',['messages'=>array_fill(0,101,$src),'action'=>'flag','seen'=>true]+$req())['result']['isError']),'101 targets refused');
check($call('archive_message',$src+$req())['target']==='Archive','user archive folder');
$readonly=mcpcube_plugin_tools::server($read)->handle(['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/list'],$read)['result']['tools'];
check(array_filter($readonly,fn($t)=>!$t['annotations']['readOnlyHint'])===[],'no write tool advertised on read grant');
try {(new mcpcube_operations(context($app,$available,2)))->receipt($trashed['operation_id']);throw new Exception('receipt isolation');}catch(mcpcube_tool_error){}
file_put_contents(RCUBE_CONFIG_DIR.'mcpcube-disabled',"mail.send\n");
check(!$ctx->has_scope('mail.send') && $ctx->has_scope('mail.drafts'),'send kill switch applies immediately');
unlink(RCUBE_CONFIG_DIR.'mcpcube-disabled');
foreach ([0,1,2,3,4] as $stage) {
    file_put_contents(RCUBE_CONFIG_DIR.'mcpcube-stage',(string)$stage);
    $active=mcpcube_plugin_tools::server($ctx)->handle(['jsonrpc'=>'2.0','id'=>3,'method'=>'tools/list'],$ctx)['result']['tools'];
    $names=array_column($active,'name');
    check(in_array('create_draft',$names)===($stage>=1) && in_array('move_message',$names)===($stage>=2)
        && in_array('send_draft',$names)===($stage>=3) && in_array('set_vacation',$names)===($stage>=4),"stage $stage");
}

$ht=$call('create_draft',['subject'=>'HTML','body'=>'<p>Text</p><script>hidden()</script>','html'=>true]+$req());
$html=$call('preview_draft',$draft($ht));
check($html['html'] && !str_contains($html['body'],'<script') && str_contains($html['body'],'Text'),'HTML sanitized');
$entry=$app->db->query('SELECT * FROM mcpcube_audit_log');
check(!str_contains(json_encode($entry),'@example.test') && !str_contains(json_encode($entry),'Återkommer'),'audit excludes recipients and bodies');
