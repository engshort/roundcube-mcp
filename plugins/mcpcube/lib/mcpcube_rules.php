<?php
declare(strict_types=1);

final class mcpcube_rules
{
    private const VACATION = 'MCP vacation';
    public function __construct(private mcpcube_auth_context $ctx) {}

    private function connection(): rcube_sieve
    {
        require_once 'Net/Sieve.php';
        foreach (['rcube_sieve_script','rcube_sieve','rcube_sieve_engine'] as $class) {
            require_once RCUBE_PLUGINS_DIR.'managesieve/lib/Roundcube/'.$class.'.php';
        }
        $app=$this->ctx->rcmail();
        $app->config->set('managesieve_debug',false,true);
        $engine=new class(null) extends rcube_sieve_engine {
            public function client(): rcube_sieve { return $this->sieve; }
        };
        if ($engine->connect($app->user->get_username(),$app->get_user_password())) {
            throw new mcpcube_tool_error('ManageSieve connection unavailable.');
        }
        return $engine->client();
    }

    private static function normalized(string $raw): string
    {
        return trim(str_replace("\r\n","\n",$raw));
    }

    private static function editable(array $r): bool
    {
        $test=$r['tests'][0]??[];
        $actions=array_column($r['actions']??[],'type');
        return count($r['tests']??[])===1 && empty($test['not'])
            && in_array($test['test']??'', ['header','address'],true)
            && is_string($test['arg1']??null) && in_array(strtolower($test['arg1']),['from','to','subject'],true)
            && in_array($actions,[['fileinto'],['fileinto','stop'],['addflag'],['addflag','stop']],true)
            && empty($r['actions'][0]['copy']);
    }

    private function zone(): DateTimeZone
    {
        $tz=$this->ctx->rcmail()->config->all()['timezone']??'auto';
        return new DateTimeZone(!$tz || $tz==='auto'?'Europe/Stockholm':$tz);
    }

    private function vacation(array $a): array
    {
        $zone=$this->zone();
        $tests=[];
        foreach (['start'=>'value-ge','end'=>'value-lt'] as $key=>$op) {
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$a[$key],$zone);
            if (!$date || $date->format('Y-m-d')!==$a[$key] || $a['end']<$a['start']) throw new mcpcube_tool_error('Invalid vacation dates.');
            if ($key==='end') $date=$date->modify('+1 day');
            $tests[]=['test'=>'currentdate','zone'=>'+0000','type'=>$op,'part'=>'iso8601',
                'arg'=>$date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP')];
        }
        $body=str_replace(["\r\n","\r"],"\n",$a['body']);
        return ['name'=>self::VACATION,'disabled'=>false,'join'=>true,'tests'=>$tests,
            'actions'=>[['type'=>'vacation','days'=>1,'reason'=>$body]]];
    }

    // Work on a copy. Decline any write where Roundcube cannot preserve the entire source.
    public function transform(string $name,array $a,string $raw,array $exts): array
    {
        $script=new rcube_sieve_script($raw,$exts);
        $safe=self::normalized($raw)===self::normalized($script->as_text());
        $version=hash('sha256',$raw);
        $list=[];
        $vac=[];
        foreach ($script->content as $i=>$rule) {
            $isVacation=in_array('vacation',array_column($rule['actions']??[],'type'),true);
            if ($isVacation) $vac[$i]=$rule;
            $list[$i]=['index'=>$i+1,'name'=>$rule['name']??'','enabled'=>empty($rule['disabled']),
                'editable'=>$safe && self::editable($rule)];
            if (!$isVacation) $list[$i]['details']=$rule;
        }
        $meta=['version'=>$version,'roundtrip_safe'=>$safe];
        $idx=($a['index']??0)-1;
        if ($name==='list_rules') return $meta+['rules'=>$list];
        if ($name==='get_rule') return $meta+['rule'=>$list[$idx]??throw new mcpcube_tool_error('No such rule.')];
        if ($name==='get_vacation') return $meta+['timezone'=>$this->zone()->getName(),'vacations'=>array_values($vac)];
        if (!$safe || !hash_equals($version,$a['version'])) throw new mcpcube_tool_error('Script changed or contains unsupported syntax. Review it in Roundcube.');
        foreach ($a as $v) {
            if (is_string($v) && str_contains($v,'$' . '{')) throw new mcpcube_tool_error('Dynamic Sieve expressions are unsupported.');
        }
        if ($name==='set_vacation' || $name==='disable_vacation') {
            if (count($vac)>1) throw new mcpcube_tool_error('Review multiple vacation rules in Roundcube.');
            $old=reset($vac);
            if ($old && count($old['actions'])!==1) throw new mcpcube_tool_error('Vacation shares actions with another filter.');
            if ($name==='disable_vacation') {
                if (!$old) throw new mcpcube_tool_error('No vacation rule.');
                $script->content[array_key_first($vac)]['disabled']=true;
            } else {
                if (array_diff(['vacation','date','relational'],$exts)) throw new mcpcube_tool_error('Scheduled vacation unavailable.');
                if ($old) $script->update_rule(array_key_first($vac),$this->vacation($a));
                else array_unshift($script->content,$this->vacation($a));
            }
        } else {
            if ($name!=='create_rule' && empty($list[$idx]['editable'])) throw new mcpcube_tool_error('Rule is not safely editable.');
            if ($name==='set_rule_enabled') {
                $script->content[$idx]['disabled']=!$a['enabled'];
            } else {
                $move=$a['action']==='move';
                if (!in_array($move?'fileinto':'imap4flags',$exts,true)) throw new mcpcube_tool_error('Filter extension unavailable.');
                $actions=$move ? [['type'=>'fileinto','target'=>(new mcpcube_folders($this->ctx))->target($a['target']??'')],['type'=>'stop']]
                    : [['type'=>'addflag','target'=>'\\Flagged']];
                $rule=['name'=>$a['name'],'join'=>false,'disabled'=>$script->content[$idx]['disabled']??false,
                    'tests'=>[['test'=>'header','type'=>'contains','arg1'=>$a['field'],'arg2'=>$a['contains']]],'actions'=>$actions];
                if ($name==='create_rule') $script->add_rule($rule);
                else $script->update_rule($idx,$rule);
            }
        }
        $next=$script->as_text();
        $parsed=new rcube_sieve_script($next,$exts);
        if ($parsed->size()!==$script->size() || self::normalized($parsed->as_text())!==self::normalized($next)) {
            throw new mcpcube_tool_error('Could not verify generated Sieve script.');
        }
        return ['script'=>$next];
    }

    private function snapshot(rcube_sieve $client): array
    {
        if (!is_array($client->get_scripts())) throw new mcpcube_tool_error('Could not list filter sets.');
        $active=$client->get_active();
        $raw=$active?$client->get_script($active):'';
        if (!is_string($raw) || strlen($raw)>131072 || $client->error()) throw new mcpcube_tool_error('Cannot read active filter set.');
        return [$active,$raw];
    }

    public function run(string $name,array $a): array
    {
        $client=$this->connection();
        [$active,$raw]=$this->snapshot($client);
        $result=$this->transform($name,$a,$raw,$client->get_extensions());
        if (!isset($result['script'])) return $result;
        // Stage under a fresh name. The active script remains the rollback copy.
        $next='mcp-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
        if (!$client->save_script($next,$result['script'])) throw new mcpcube_tool_error('Server rejected new filter set.');
        $check=$this->connection();
        $saved=$check->get_script($next);
        if (!is_string($saved) || self::normalized($saved)!==self::normalized($result['script'])
            || [$active,$raw]!==$this->snapshot($check) || !$check->activate($next)) {
            throw new mcpcube_tool_error('Filter set changed or activation failed. Check Roundcube.');
        }
        return ['active'=>$next,'previous'=>$active,'version'=>hash('sha256',$saved)];
    }
}
