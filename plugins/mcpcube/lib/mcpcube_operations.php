<?php
declare(strict_types=1);

// Request keys never serve as user confirmation. A unique insert claims each write before I/O.
final class mcpcube_operations
{
    private rcube_db $db;
    private string $ops;
    public function __construct(private mcpcube_auth_context $ctx)
    {
        $this->db = $ctx->rcmail()->get_dbh();
        $this->ops = $this->db->table_name('mcpcube_operations', true);
    }

    private function audit(string $name, string $key, string $status): void
    {
        $table = $this->db->table_name('mcpcube_audit_log', true);
        $this->db->query("INSERT INTO $table (account_id,agent_id,tool,op_id,outcome,created_at) VALUES (?,?,?,?,?,?)",
            $this->ctx->user_id(),$this->ctx->agent_id(),$name,$key,$status,time());
    }

    public function receipt(string $key): array
    {
        $row = $this->db->fetch_assoc($this->db->query(
            "SELECT receipt FROM $this->ops WHERE op_id=? AND account_id=? AND outcome='done' AND created_at>?",
            $key,$this->ctx->user_id(),time()-2592000));
        if (!$row) throw new mcpcube_tool_error('No matching completed operation.');
        $data = mcpcube_crypto::decrypt_secret($row['receipt'],'receipt:'.$key,mcpcube_crypto::config_key());
        if ($data === null) throw new mcpcube_tool_error('Receipt unavailable.');
        return json_decode($data,true,32,JSON_THROW_ON_ERROR);
    }

    public function run(string $name,array $args,bool $write,callable $call): array
    {
        $id = $this->ctx->user_id();
        $key = '';
        if ($write) {
            // Serialize modifications to a single account on this host. Never wait on an FPM worker.
            $lock = fopen(mcpcube_ticket::directory().'/write-'.$id.'.lock','c');
            if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new mcpcube_tool_error('Mailbox busy. Retry later.');
            $request = $args['request_id'] ?? '';
            unset($args['request_id']);
            ksort($args);
            // Any agent retrying a send of this immutable draft uses the same slot.
            if ($name === 'send_draft') $request = $this->ctx->rcmail()->config->get('drafts_mbox').'/'.$args['uidvalidity'].'/'.$args['uid'];
            $key = hash('sha256', "$id/$name/$request");
            $fp = hash_hmac('sha256', json_encode($args, JSON_THROW_ON_ERROR),mcpcube_crypto::config_key());
            $prior = $this->db->fetch_assoc($this->db->query("SELECT fingerprint,outcome FROM $this->ops WHERE op_id=?", $key));
            if ($prior) {
                if ($prior['fingerprint'] !== $fp) throw new mcpcube_tool_error('Request ID conflict.');
                if ($prior['outcome'] !== 'done') throw new mcpcube_tool_error('Already attempted. Check the mailbox before trying again.');
                return $this->receipt($key);
            }
            $r = $this->db->query("INSERT INTO $this->ops (op_id,account_id,tool,fingerprint,outcome,created_at) VALUES (?,?,?,?,'started',?)",
                $key,$id,$name,$fp,time());
            if ($this->db->is_error($r) || $this->db->affected_rows($r)!==1) throw new mcpcube_tool_error('Operation could not be claimed.');
        }
        try {
            $result = $call($args);
            if ($write) {
                $result['operation_id'] = $key;
                $receipt = mcpcube_crypto::encrypt_secret(json_encode($result,JSON_THROW_ON_ERROR),'receipt:'.$key,mcpcube_crypto::config_key());
                $r = $this->db->query("UPDATE $this->ops SET receipt=?, outcome='done' WHERE op_id=?", $receipt,$key);
                if ($this->db->is_error($r)) throw new mcpcube_tool_error('Receipt not saved. Check mailbox before retry.');
            }
            $this->audit($name,$key,$result['status'] ?? 'ok');
            return $result;
        } catch (Throwable $e) {
            // Only a draft version mismatch is known to have occurred strictly before delivery.
            if ($name==='send_draft' && $e instanceof mcpcube_stale_draft) {
                $this->db->query("DELETE FROM $this->ops WHERE op_id=? AND outcome='started'", $key);
            }
            elseif ($write) $this->db->query("UPDATE $this->ops SET outcome='unresolved' WHERE op_id=? AND outcome='started'", $key);
            $this->audit($name,$key,'error');
            throw $e;
        }
    }
}
