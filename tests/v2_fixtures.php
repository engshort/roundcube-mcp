<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !str_starts_with(RCUBE_CONFIG_DIR,'/tmp/tmp.')) exit(1);
final class V2App extends rcmail {
    public $contacts;
    public function get_address_book($id,$writeable=false,$fallback=true){return $this->contacts;}
}
final class TestContacts extends rcube_contacts {
    public array $people=[];
    function __construct(){}
    function search($fields,$value,$mode=0,$select=true,$nocount=false,$required=[]){
        return (object)['records'=>array_filter($this->people,fn($p)=>$p['email']===$value)];
    }
    function insert($data,$check=false){$this->people[1]=['ID'=>1]+$data;return 1;}
    function get_record($id,$assoc=false){return $this->people[$id]??false;}
    function update($id,$cols){$this->people[$id]=['ID'=>$id]+$cols;return true;}
    function reset(){}
}
final class TestSender {
    public array $sent=[];
    public bool $ok=true;
    function send_mail($sender,$targets,$headers,$body,$options){$this->sent[]=compact('sender','targets','headers','body');return $this->ok;}
    function get_response(){return $this->ok?[]:["Expected simulated SMTP failure"]; }
    function get_error(){return null;}
    function disconnect(){}
}
final class V2User extends rcube_user {
    function list_identities($sql_add='',$formatted=false) {
        return [['identity_id'=>1,'email'=>'pilot@example.test','name'=>'Pilot','signature'=>'Hälsningar','standard'=>1]];
    }
}
final class V2Store extends rcube_imap {
    public array $boxes=['Drafts'=>[],'INBOX'=>[],'Sent'=>[],'Trash'=>[],'Archive'=>[]];
    public string $query='';
    public bool $move=true,$saveSent=true;
    public int $seq=0;
    public function check_connection(){return true;}
    function get_capability($cap){return $cap==='UIDPLUS'||($cap==='MOVE' && $this->move);}
    function get_hierarchy_delimiter(){return '.';}
    function folder_namespace($folder){return $folder==='Shared'?'shared':'personal';}
    function folder_data($folder){return ['UIDVALIDITY'=>123];}
    function folder_exists($folder,$subscription=false){return isset($this->boxes[$folder]);}
    function create_folder($folder,$subscribe=false,$type=null,$noselect=false){$this->boxes[$folder]=[];return true;}
    function rename_folder($folder,$new_name){$this->boxes[$new_name]=$this->boxes[$folder];unset($this->boxes[$folder]);return true;}
    function get_special_folders($forced=false){return ['Trash','Drafts','INBOX','Sent'];}
    function search($folder='',$search='ALL',$charset=null,$sort_field=null){
        $this->query=$search;
        return new rcube_result_index($folder,'* SEARCH '.implode(' ',array_keys($this->boxes[$folder])));
    }
    function search_once($folder=null,$str='ALL'){return $this->search($folder,$str);}
    function save_message($folder,&$message,$headers='',$is_file=false,$flags=[],$date=null,$binary=false){
        if (!$this->saveSent && $folder==='Sent') return false;
        $uid=++$this->seq;
        $this->boxes[$folder][$uid]=['raw'=>$message,'flags'=>array_fill_keys($flags,true)];
        return $uid;
    }
    function set_flag($uids,$flag,$folder=null,$skip_cache=false){
        $this->boxes[$folder][$uids]['flags'][$flag]=true;
        return true;
    }
    function unset_flag($uids,$flag,$folder=null){
        unset($this->boxes[$folder][$uids]['flags'][$flag]);return true;
    }
    function move_message($uids,$to_mbox,$from_mbox=''){
        $this->boxes[$to_mbox][++$this->seq]=$this->boxes[$from_mbox][$uids];
        unset($this->boxes[$from_mbox][$uids]);
        $this->conn->data['COPYUID']=[$uids,(string)$this->seq];return true;
    }
    function delete_message($uids,$folder=''){
        if ($folder!=='Drafts') throw new Exception('Unexpected deletion');
        unset($this->boxes[$folder][$uids]);return true;
    }
    function get_raw_headers($uid,$part=null){return explode("\r\n\r\n",$this->boxes[$this->folder][$uid]['raw'])[0];}
    function get_message_headers($uid,$folder=null,$force=false){return $this->get_message($uid,$folder);}
    function get_message($uid,$folder=null){
        $row=$this->boxes[$folder??$this->folder][$uid]??null;
        if (!$row) return false;
        $h=new rcube_message_header();
        $h->uid=$uid;$h->flags=$row['flags'];$h->size=strlen($row['raw']);$h->charset='UTF-8';
        $h->timestamp=time();
        $h->structure=(new rcube_mime_decode())->decode($row['raw']);
        $h->structure->mime_id='1';
        foreach (['subject','from','cc','to','date','references','messageID'=>'message-id','replyto'=>'reply-to'] as $k=>$field) {
            $prop=is_int($k)?$field:$k;
            $h->$prop=$h->structure->headers[$field]??'';
        }
        foreach ($h->structure->parts??[] as $i=>$part) {
            $part->mime_id=(string)($i+1);
            if ($part->filename) $part->size=strlen(base64_encode($part->body));
        }
        return $h;
    }
    function get_message_part($uid,$part=1,$o_part=null,$print=null,$fp=null,$skip_charset_conv=false,$max_bytes=0,$formatted=true){
        return base64_encode($this->get_message($uid)->structure->parts[$part-1]->body);
    }
}
