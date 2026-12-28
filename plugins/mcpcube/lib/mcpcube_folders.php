<?php
declare(strict_types=1);

final class mcpcube_folders
{
    private $storage;
    private $config;
    public function __construct(private mcpcube_auth_context $ctx)
    {
        $this->storage=$ctx->rcmail()->get_storage();
        $this->config=$ctx->rcmail()->config;
    }

    public function header(array $ref)
    {
        $folder=$ref['folder'];
        $s=$this->storage;
        // Roundcube only adds Message-ID, References and In-Reply-To with all_headers.
        $s->set_options(['all_headers'=>true]);
        if ($s->folder_namespace($folder)!=='personal' || (int)($s->folder_data($folder)['UIDVALIDITY']??0)!==$ref['uidvalidity']
            || !($h=$s->get_message_headers($ref['uid'],$folder,true)) || (int)$h->uid!==$ref['uid'] || !empty($h->flags['DELETED'])) {
            throw new mcpcube_tool_error('Stale or unavailable message. Refresh the selection.');
        }
        return $h;
    }

    public function target(string $name,bool $exists=true,bool $special=false): string
    {
        $s=$this->storage;
        $sep=$s->get_hierarchy_delimiter();
        if ($name==='' || $name!==trim($name) || strpbrk($name,"*%\r\n\0")!==false || $s->folder_namespace($name)!=='personal'
            || ($sep && array_intersect(['','.','..'],explode($sep,$name)))
            || ($exists && !$s->folder_exists($name))) throw new mcpcube_tool_error('Invalid personal folder.');
        if (!$special) {
            foreach (['trash_mbox','junk_mbox','drafts_mbox'] as $key) {
                $f=$this->config->get($key);
                if ($f && ($name===$f || str_starts_with($name,$f.$sep))) throw new mcpcube_tool_error('Protected folder.');
            }
        }
        return $name;
    }

    private function folder(string $name,array $a): array
    {
        $s=$this->storage;
        $rename=$name==='rename_folder';
        $target=$this->target($rename?$a['target']:$a['folder'],false);
        if ($s->folder_exists($target)) throw new mcpcube_tool_error('Folder already exists.');
        $special=array_filter(array_merge(['INBOX',$this->config->get('archive_mbox')],array_values($s->get_special_folders())));
        $d=$s->get_hierarchy_delimiter();
        foreach ($special as $protected) {
            if (strcasecmp($protected,$target)===0 || ($rename && (strcasecmp($a['folder'],$protected)===0
                || str_starts_with($protected,$a['folder'].$d)))) throw new mcpcube_tool_error('System folder.');
        }
        $ok=$rename ? $s->rename_folder($this->target($a['folder']),$target) : $s->create_folder($target,true);
        if (!$ok) throw new mcpcube_tool_error('Folder operation failed.');
        return ['folder'=>$target];
    }

    private function archive(string $src,$header): string
    {
        $base=$this->target((string)$this->config->get('archive_mbox'));
        $sep=$this->storage->get_hierarchy_delimiter();
        if ($base===$src || str_starts_with($src,$base.$sep)) throw new mcpcube_tool_error('Already archived.');
        $year=$this->ctx->rcmail()->format_date($header->timestamp,'Y');
        $month=$this->ctx->rcmail()->format_date($header->timestamp,'m');
        $suffix=match((string)$this->config->get('archive_type','')) {
            ''=>'', 'year'=>$year, 'month'=>$year.$sep.$month, 'tbmonth'=>$year.$sep.$year.'-'.$month,
            'folder'=>$src, 'folderyear'=>$year.$sep.$src, 'foldermonth'=>$year.$sep.$month.$sep.$src,
            default=>throw new mcpcube_tool_error('Unsupported archive layout. Select an explicit folder.'),
        };
        return $suffix===''?$base:$base.$sep.$suffix;
    }

    private function plan(string $action,array $ref,array $a): array
    {
        $scope=$action==='restore'?'mail.trash':mcpcube_tools::bulkScopes()[$action];
        if (!$this->ctx->has_scope($scope)) throw new mcpcube_tool_error("Missing $scope.");
        $h=$this->header($ref);
        $src=$ref['folder'];
        $s=$this->storage;
        if ($action==='flag') {
            $flags=array_intersect_key($a,['seen'=>1,'flagged'=>1]);
            if (!$flags) throw new mcpcube_tool_error('Select a flag.');
            return compact('ref','flags');
        }
        if (!$s->get_capability('MOVE')) throw new mcpcube_tool_error('Direct IMAP MOVE required.');
        $trash=(string)$this->config->get('trash_mbox');
        if (($src===$trash)!==($action==='restore') || $src===$this->config->get('drafts_mbox') && $action!=='trash') {
            throw new mcpcube_tool_error('Invalid source folder.');
        }
        $target=$a['target']??'';
        if ($action==='restore' && isset($a['operation_id'])) {
            $r=(new mcpcube_operations($this->ctx))->receipt($a['operation_id']);
            $target='';
            foreach ($r['results']??[$r] as $entry) {
                $dest=$entry['destination']??null;
                if ($dest && $dest==$ref) $target=$entry['source']['folder'];
            }
        }
        if ($action==='archive') $target=$this->archive($src,$h);
        if ($action==='restore' && isset($a['target'],$a['operation_id'])) throw new mcpcube_tool_error('Specify either the receipt or the target.');
        if ($action==='trash') $target=$trash;
        $restoreDraft=$action==='restore' && isset($a['operation_id']) && $target===$this->config->get('drafts_mbox');
        $this->target($target,$action!=='archive',$action==='trash' || $restoreDraft);
        if ($src===$target) throw new mcpcube_tool_error('Already in target folder.');
        return compact('ref','target','action');
    }

    private function apply(array $plan): array
    {
        $r=$plan['ref'];
        $s=$this->storage;
        $this->header($r);
        if (isset($plan['flags'])) {
            foreach ($plan['flags'] as $flag=>$value) {
                $method=$value?'set_flag':'unset_flag';
                if (!$s->$method((string)$r['uid'],strtoupper($flag),$r['folder'])) throw new mcpcube_tool_error('Flag update failed. Refresh flags.');
            }
            return ['source'=>$r,'flags'=>$plan['flags']];
        }
        $to=$plan['target'];
        if ($plan['action']==='archive' && !$s->folder_exists($to) && !$s->create_folder($to,true)) {
            throw new mcpcube_tool_error('Archive subfolder unavailable.');
        }
        $validity=(int)($s->folder_data($to)['UIDVALIDITY']??0);
        $this->header($r);
        if (!$validity || !$s->get_capability('MOVE') || !$s->move_message((string)$r['uid'],$to,$r['folder'])) {
            throw new mcpcube_tool_error('Move failed. Refresh the folder.');
        }
        [$src,$uid]=$s->conn->data['COPYUID']??[null,null];
        $dest=null;
        if ((string)$src===(string)$r['uid'] && ctype_digit((string)$uid)
            && (int)($s->folder_data($to)['UIDVALIDITY']??0)===$validity && $s->get_message_headers($uid,$to,true)) {
            $dest=['folder'=>$to,'uid'=>(int)$uid,'uidvalidity'=>$validity];
        }
        return ['source'=>$r,'target'=>$to,'destination'=>$dest,'status'=>$dest?'moved':'verify_destination'];
    }

    public function run(string $name,array $a): array
    {
        if (in_array($name,['create_folder','rename_folder'],true)) return $this->folder($name,$a);
        $actions=['move_message'=>'move','archive_message'=>'archive','set_message_flags'=>'flag','trash_message'=>'trash','restore_message'=>'restore'];
        $ref=array_intersect_key($a,['folder'=>1,'uid'=>1,'uidvalidity'=>1]);
        if ($name!=='bulk_update_messages') return $this->apply($this->plan($actions[$name],$ref,$a));
        $plans=[];
        foreach ($a['messages'] as $r) {
            $key=$r['folder'].'/'.$r['uid'];
            if (isset($plans[$key])) throw new mcpcube_tool_error('Duplicate bulk target.');
            $plans[$key]=$this->plan($a['action'],$r,$a);
        }
        $results=[];
        foreach ($plans as $plan) {
            try { $results[]=$this->apply($plan); }
            catch (mcpcube_tool_error $e) { $results[]=['source'=>$plan['ref'],'error'=>$e->getMessage()]; }
        }
        return ['results'=>$results,'status'=>array_column($results,'error')?'partial':'completed'];
    }
}
