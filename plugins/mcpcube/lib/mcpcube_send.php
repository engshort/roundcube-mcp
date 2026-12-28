<?php
declare(strict_types=1);

final class mcpcube_send
{
    public function __construct(private mcpcube_auth_context $ctx) {}

    public function send(Mail_mime $message,array $draft,array $ref): array
    {
        $app=$this->ctx->rcmail();
        $storage=$app->get_storage();
        $sent=(string)$app->config->get('sent_mbox');
        $drafts=(string)$app->config->get('drafts_mbox');
        if (!$this->ctx->has_scope('mail.send') || !$draft['to'] || trim($draft['subject'])==='' || $sent===$drafts) {
            throw new mcpcube_tool_error('Sending requires a recipient, subject, permission and separate Sent folder.');
        }
        $folders=new mcpcube_folders($this->ctx);
        $folders->target($sent);
        $folders->header($ref+['folder'=>$drafts]);
        $app->config->set('smtp_log',false,true);
        $error=$tmp=null;
        try {
            $ok=$app->deliver_message($message,$draft['from'],$draft['to'],$error,$tmp,[],true);
        } catch (Throwable $e) {
            $ok=false;
        }
        if (!$ok) return ['status'=>'smtp_unconfirmed','warning'=>'Verify delivery manually. Do not retry automatically.'];
        // SMTP accepted. Subsequent IMAP failures must never lead to a second submission.
        $result=['status'=>'sent','sent_copy'=>false,'draft_removed'=>false,'original_flagged'=>false];
        try {
            $raw=$message->getMessage();
            $result['sent_copy']=is_string($raw) && (bool)$storage->save_message($sent,$raw,'',false,['SEEN']);
            if (!$result['sent_copy']) $result['warning']='SMTP accepted. Sent copy failed and draft retained. Do not resend.';
            if ($result['sent_copy'] && $storage->get_capability('UIDPLUS')) {
                $folders->header($ref+['folder'=>$drafts]);
                $result['draft_removed']=(bool)$storage->delete_message((string)$ref['uid'],$drafts);
            }
            if ($src=$draft['source']) {
                $folders->header($src);
                $result['original_flagged']=(bool)$storage->set_flag((string)$src['uid'],$src['flag'],$src['folder']);
            }
        } catch (Throwable $e) {
            $result['warning']='SMTP accepted. Check mailbox synchronization. Do not resend.';
        }
        return $result;
    }
}
