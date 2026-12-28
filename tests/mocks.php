<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !str_starts_with((string)getenv('ROUNDCUBE_CONFIG_DIR'), '/tmp/tmp.')) exit(1);
define('MCPCUBE_TEST_DOWNLOADS', getenv('ROUNDCUBE_CONFIG_DIR').'/downloads');

final class DownloadTestApp extends rcmail
{
    public bool $factor = true;
    public function login($username, $password, $host = null, $cookiecheck = false)
    {
        if ($password !== 'test-pass' || $host !== 'ssl://127.0.0.1:993') return false;
        $prefs = $this->factor ? ['twofactor_gauthenticator'=>$this->encrypt(json_encode(
            ['activate'=>true, 'secret'=>'fixture']))] : [];
        $this->user = new rcube_user(1, ['user_id'=>1,'language'=>'en_US',
            'username'=>$username,'preferences'=>serialize($prefs)]);
        return true;
    }
}

// Exercise Roundcube's real IMAP FETCH builder and transfer decoder, without a mail server.
final class MemoryImap extends rcube_imap_generic
{
    public string $wire = '';
    public string $request = '';
    private array $lines;
    public function select($mailbox, $qresync_data = null) { return $mailbox === 'INBOX'; }
    protected function hasCapability($name) { return true; }
    protected function putLine($string, $endln = true, $anonymized = false)
    {
        $this->request = $string;
        $tag = explode(' ', $string)[0];
        $this->lines = ['* 1 FETCH (UID 42 BODY[2]<0> {'.strlen($this->wire).'}', ')', "$tag OK"];
        return true;
    }
    protected function readLine($size = 1024) {return array_shift($this->lines);}
    protected function readBytes($bytes) {return substr($this->wire,0,$bytes);}
    protected function startsWith($string,$match,$error=false,$nonempty=false){return str_starts_with($string,$match);}
}

final class FixtureMailbox extends rcube_imap
{
    public string $name = 'faktura.pdf';
    public string $encoding = 'base64';
    public int $sizeError = 0;
    public int $validity = 71;
    public function __construct(){parent::__construct(); $this->conn=new MemoryImap();}
    public function check_connection(){return true;}
    public function folder_data($folder){return ['UIDVALIDITY'=>$this->validity];}
    public function get_message($uid,$folder=null)
    {
        if ((int)$uid !== 42 || $this->folder !== 'INBOX') return null;
        $h=new rcube_message_header();
        $h->uid=$uid; $h->charset='UTF-8'; $h->from='example@example.test';
        $root=new rcube_message_part();
        $root->ctype_primary='multipart'; $root->ctype_secondary='mixed'; $root->mimetype='multipart/mixed';
        $body=new rcube_message_part();
        $body->mime_id='1'; $body->body='Se bilaga.'; $body->charset='UTF-8'; $body->size=strlen($body->body);
        $file=new rcube_message_part();
        $file->mime_id='2'; $file->filename=$this->name; $file->ctype_primary='application';
        $file->ctype_secondary='octet-stream'; $file->mimetype='application/octet-stream';
        $file->disposition='attachment'; $file->encoding=$this->encoding;
        $file->size=strlen($this->conn->wire)+$this->sizeError;
        $root->parts=[$body,$file]; $h->structure=$root;
        return $h;
    }
}
