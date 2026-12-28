<?php
declare(strict_types=1);

final class mcpcube_stale_draft extends mcpcube_tool_error {}

final class mcpcube_drafts
{
    private rcmail $app;
    private $storage;
    private string $folder;
    private mcpcube_folders $folders;

    public function __construct(private mcpcube_auth_context $ctx)
    {
        $this->app=$ctx->rcmail();
        $this->storage=$this->app->get_storage();
        $this->folder=(string)$this->app->config->get('drafts_mbox');
        $this->folders=new mcpcube_folders($ctx);
    }

    private function identity(?int $id=null,?string $from=null): array
    {
        foreach ($this->app->user->list_identities() as $row) {
            if (($id===null || $id===(int)$row['identity_id']) && ($from===null || strcasecmp($from,$row['email'])===0)
                && filter_var($row['email'],FILTER_VALIDATE_EMAIL)) return $row;
        }
        throw new mcpcube_tool_error('Choose a configured sender identity.');
    }

    private static function addresses(?string $header): array
    {
        return array_values(rcube_mime::decode_address_list($header??'',null,false,null,true));
    }

    private static function ids(?string $header): string
    {
        preg_match_all('/<[^<>\s"\\\\]{1,250}>/',$header??'',$m);
        return implode(' ',array_unique(array_slice($m[0],-12)));
    }

    private function load(array $a,array &$files): array
    {
        $ref=['folder'=>$this->folder,'uid'=>$a['uid'],'uidvalidity'=>$a['uidvalidity']];
        $h=$this->folders->header($ref);
        if ($h->size>24000000) throw new mcpcube_tool_error('Draft too large.');
        $this->storage->set_folder($this->folder);
        $raw=$this->storage->get_raw_headers($a['uid']);
        if (!$raw) throw new mcpcube_tool_error('Could not read draft headers.');
        $headers=rcube_mime::parse_headers($raw);
        $msg=new rcube_message((string)$a['uid'],$this->folder);
        $sender=self::addresses($headers['from']??'')[0]??'';
        $identity=$this->identity(null,$sender);
        $html=$msg->first_html_part();
        $body=$html!==null ? (new rcube_washtml())->wash($html) : $msg->first_text_part();
        if (!is_string($body) || mb_strlen($body)>100000) throw new mcpcube_tool_error('Unsupported draft body.');
        $data=['from'=>$identity['email'],'identity_id'=>(int)$identity['identity_id'],'subject'=>(string)$msg->subject,
            'body'=>$body,'html'=>$html!==null,'in_reply_to'=>self::ids($headers['in-reply-to']??''),
            'references'=>self::ids($headers['references']??''),'source'=>null];
        foreach (['to','cc','bcc'] as $k) $data[$k]=self::addresses($headers[$k]??'');
        if (isset($headers['x-mcp-source'])) {
            $clear=mcpcube_crypto::decrypt_secret(str_replace(' ','',$headers['x-mcp-source']),'source:'.$this->ctx->user_id(),mcpcube_crypto::config_key());
            if ($clear!==null) $data['source']=json_decode($clear,true);
        }
        $metadata=[];
        foreach ($msg->attachments as $part) {
            $id=(string)$part->mime_id;
            $attachment=mcpcube_file::fetch($this->ctx,$ref+['part_id'=>$id]);
            $metadata[]=$attachment[0]+['part_id'=>$id];
            if (($a['part_id']??null)!==$id) mcpcube_attachments::add($files,$attachment);
        }
        if (isset($a['part_id']) && !in_array($a['part_id'],array_column($metadata,'part_id'),true)) throw new mcpcube_tool_error('Attachment not found.');
        $data['attachments']=$metadata;
        $version=hash_hmac('sha256',json_encode([$this->ctx->user_id(),$ref,$data],JSON_THROW_ON_ERROR),mcpcube_crypto::config_key());
        if (isset($a['version']) && !hash_equals($version,$a['version'])) throw new mcpcube_stale_draft('Draft changed. Preview the latest version.');
        return $data+['version'=>$version];
    }

    private function compose(string $name,array $a,array $data): array
    {
        $identity=$this->identity($a['identity_id']??$data['identity_id']??null);
        $data['identity_id']=(int)$identity['identity_id'];
        $data['from']=$identity['email'];
        $data+=['to'=>[],'cc'=>[],'bcc'=>self::addresses($identity['bcc']??''),'body'=>'','subject'=>'','source'=>null,'html'=>false];
        foreach (['to','cc','bcc','body','subject','html'] as $k) if (isset($a[$k])) $data[$k]=$a[$k];
        if (isset($a['body'])) $data['html']=$a['html']??false;
        $reply=$name==='create_reply_draft';
        if ($reply || $name==='create_forward_draft') {
            $ref=array_intersect_key($a,['folder'=>1,'uid'=>1,'uidvalidity'=>1]);
            $h=$this->folders->header($ref);
            $m=new rcube_message((string)$ref['uid'],$ref['folder']);
            if (!$m->headers) throw new mcpcube_tool_error('Original message unavailable.');
            $h=$m->headers;
            $data['source']=$ref+['flag'=>$reply?'ANSWERED':'FORWARDED'];
            $subject=(string)$m->subject;
            if ($reply) {
                $data['to']=self::addresses($h->replyto ?: $h->from);
                if (!$data['to']) throw new mcpcube_tool_error('No reply address.');
                if (!empty($a['reply_all'])) {
                    $exclude=array_map('strtolower',array_merge($data['to'],array_column($this->app->user->list_identities(),'email')));
                    $others=array_merge(self::addresses($h->to),self::addresses($h->cc));
                    $data['cc']=array_values(array_diff(array_unique(array_map('strtolower',$others)),$exclude));
                }
                $data['subject']=preg_match('/^re:/i',$subject)?$subject:'Re: '.$subject;
                $data['in_reply_to']=self::ids($h->messageID);
                $data['references']=self::ids($h->references.' '.$data['in_reply_to']);
            } else {
                $data['subject']=$a['subject']??'Fwd: '.$subject;
                $original="\n\n----- Forwarded message -----\nFrom: ".$h->from."\nDate: ".$h->date."\nSubject: ".$subject."\n\n".$m->first_text_part();
                $data['body'].=$data['html']?nl2br(htmlspecialchars($original)):$original;
            }
        }
        if (!empty($a['signature']) && !empty($identity['signature'])) {
            $sig=$identity['signature'];
            if (!empty($identity['html_signature']) && !$data['html']) $sig=(new rcube_html2text($sig))->get_text();
            if (empty($identity['html_signature']) && $data['html']) $sig=nl2br(htmlspecialchars($sig));
            $data['body'].=($data['html']?'<br><br>':"\n\n").$sig;
        }
        if ($data['html']) $data['body']=(new rcube_washtml())->wash($data['body']);
        if (mb_strlen($data['body'])>100000) throw new mcpcube_tool_error('Message too long.');
        return $data;
    }

    public function mime(array $d,array $files,bool $sending): Mail_mime
    {
        if (preg_match('/[\r\n\x00]/',$d['subject'])) throw new mcpcube_tool_error('Invalid subject.');
        $headers=['From'=>$d['from'],'Subject'=>$d['subject'],'Date'=>gmdate('r'),'Message-ID'=>$this->app->gen_message_id($d['from'])];
        foreach (['to','cc','bcc'] as $k) {
            foreach ($d[$k] as $addr) {
                if (!filter_var($addr,FILTER_VALIDATE_EMAIL) || strpbrk($addr,",;\r\n")!==false) throw new mcpcube_tool_error('Use valid, bare email addresses.');
            }
            if ($d[$k]) $headers[ucfirst($k)]=implode(', ',$d[$k]);
        }
        if (!empty($d['in_reply_to'])) $headers['In-Reply-To']=$d['in_reply_to'];
        if (!empty($d['references'])) $headers['References']=$d['references'];
        if (!$sending && $d['source']) {
            $headers['X-MCP-Source']=mcpcube_crypto::encrypt_secret(json_encode($d['source'],JSON_THROW_ON_ERROR),
                'source:'.$this->ctx->user_id(),mcpcube_crypto::config_key());
        }
        $mime=new Mail_mime(['eol'=>"\r\n",'head_charset'=>'UTF-8','text_charset'=>'UTF-8','html_charset'=>'UTF-8']);
        if ($d['html']) {
            $mime->setHTMLBody($d['body']);
            $mime->setTXTBody((new rcube_html2text($d['body']))->get_text());
        } else $mime->setTXTBody($d['body']);
        foreach ($files as [$meta,$bytes]) {
            if ($mime->addAttachment($bytes,$meta['mimetype'],$meta['filename'],false)!==true) throw new mcpcube_tool_error('Could not encode attachment.');
        }
        $mime->headers($headers);
        return $mime;
    }

    public function run(string $name,array $a): array
    {
        if ($name==='list_sender_identities') {
            return ['identities'=>array_map(fn($i)=>array_intersect_key($i,array_flip(['identity_id','email','name','standard'])),
                $this->app->user->list_identities())];
        }
        if (in_array(strtolower($this->folder), array_map('strtolower', ['inbox',
            (string)$this->app->config->get('trash_mbox'),(string)$this->app->config->get('junk_mbox'),
            (string)$this->app->config->get('sent_mbox')]), true)) throw new mcpcube_tool_error('Separate draft folder required.');
        $this->folders->target($this->folder,true,true);
        if ($name==='list_drafts') return ['messages'=>(new mcpcube_api_mail($this->ctx))->listMessages($this->folder,$a['limit']??10,$a['offset']??0)];
        $files=[];
        if ($name==='update_draft' && !array_diff_key($a,['uid'=>1,'uidvalidity'=>1,'version'=>1])) throw new mcpcube_tool_error('Choose a field to edit.');
        $existing=!str_starts_with($name,'create_');
        $data=$existing?$this->load($a,$files):[];
        if ($name==='preview_draft') return $data+['account'=>$this->app->user->get_username()];
        if ($name==='attach_to_draft') mcpcube_attachments::add($files,mcpcube_file::fetch($this->ctx,$a['source']));
        if ($name==='upload_attachment') mcpcube_attachments::add($files,mcpcube_attachments::upload($a));
        $send=$name==='send_draft';
        if (!$send) $data=$this->compose($name,$a,$data);
        $mime=$this->mime($data,$files,$send);
        unset($files);
        $raw=$mime->getMessage();
        $max=parse_bytes($this->app->config->get('max_message_size','25M'));
        if (!is_string($raw) || strlen($raw)>min($max?:24000000,24000000)) throw new mcpcube_tool_error('Message too large or could not encode.');
        if ($existing) $this->folders->header($a+['folder'=>$this->folder]);
        if ($send) {
            unset($raw);
            return (new mcpcube_send($this->ctx))->send($mime,$data,$a);
        }
        $validity=(int)($this->storage->folder_data($this->folder)['UIDVALIDITY']??0);
        if (!$validity || !$this->storage->get_capability('UIDPLUS')) throw new mcpcube_tool_error('Draft saving requires UIDPLUS.');
        $uid=$this->storage->save_message($this->folder,$raw,'',false,['SEEN','DRAFT']);
        if (!ctype_digit((string)$uid) || is_bool($uid)) throw new mcpcube_tool_error('Could not verify saved draft. Check Drafts.');
        $ref=['folder'=>$this->folder,'uid'=>(int)$uid,'uidvalidity'=>$validity];
        $this->folders->header($ref);
        if ($existing) {
            if ($a['uidvalidity']!==$validity || (int)$uid===$a['uid']) {
                $ref['warning']='Folder changed. Verify both drafts.';
            } elseif (!$this->storage->delete_message((string)$a['uid'],$this->folder)) {
                $ref['warning']='Old draft retained.';
            }
        }
        return $ref;
    }
}
