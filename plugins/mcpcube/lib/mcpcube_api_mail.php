<?php

declare(strict_types=1);

final class mcpcube_api_mail
{
    public function __construct(private readonly mcpcube_auth_context $ctx)
    {
    }

    /** @return list<array{name: string, unread: int, total: int, delimiter: string}> */
    public function listFolders(): array
    {
        $this->require_scope('mail.read');
        $storage = $this->ctx->rcmail()->get_storage();
        $delimiter = (string) $storage->get_hierarchy_delimiter();
        $result = [];

        foreach ($storage->list_folders_subscribed() as $folder) {
            $result[] = [
                'name' => $folder,
                'unread' => (int) $storage->count($folder, 'UNSEEN'),
                'total' => (int) $storage->count($folder, 'ALL'),
                'delimiter' => $delimiter,
            ];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function listMessages(string $folder = 'INBOX', int $limit = 100, int $offset = 0): array
    {
        $this->require_scope('mail.read');
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        $storage = $this->ctx->rcmail()->get_storage();
        $index = $storage->search($folder, 'ALL');
        $slice = self::page($index->get(), $offset, $limit);

        $messages = [];
        foreach ($slice as $uid) {
            $header = $storage->get_message_headers($uid, $folder);
            if ($header) {
                $messages[] = $this->summarize_header($header, $folder);
            }
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    public function getMessage(int $uid, string $folder = 'INBOX'): array
    {
        $this->require_scope('mail.read');
        $message = new rcube_message((string) $uid, $folder);

        if (empty($message->headers)) {
            throw new mcpcube_tool_error("Message {$uid} was not found in {$folder}.");
        }

        $attachments = [];
        foreach ($message->attachments as $part) {
            $attachments[] = [
                'filename' => (string) ($part->filename ?? '(unnamed)'),
                'mimetype' => (string) ($part->mimetype ?? 'application/octet-stream'),
                'size' => (int) ($part->size ?? 0),
                'part_id' => (string) ($part->mime_id ?? ''),
            ];
        }

        $bodyText = $message->first_text_part();
        if ($bodyText === null) {
            $html = $message->first_html_part();
            $bodyText = $html !== null ? trim(strip_tags($html)) : '';
        }

        return [
            'uid' => $uid,
            'folder' => $folder,
            'subject' => (string) $message->subject,
            'from' => (string) ($message->headers->from ?? ''),
            'to' => (string) ($message->headers->to ?? ''),
            'cc' => (string) ($message->headers->cc ?? ''),
            'date' => (string) ($message->headers->date ?? ''),
            'message_id' => (string) ($message->headers->messageID ?? ''),
            'body_text' => (string) $bodyText,
            'attachments' => $attachments,
            'uidvalidity' => $this->validity($folder),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function searchMessages(string $query, string $folder = 'INBOX', int $limit = 50): array
    {
        $this->require_scope('mail.read');
        $limit = max(1, min(200, $limit));

        if (trim($query) === '') {
            throw new mcpcube_tool_error('searchMessages requires a non-empty query.');
        }

        $storage = $this->ctx->rcmail()->get_storage();
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $query);
        $index = $storage->search($folder, 'TEXT "' . $escaped . '"');
        $uids = self::page($index->get(), 0, $limit);

        $messages = [];
        foreach ($uids as $uid) {
            $header = $storage->get_message_headers($uid, $folder);
            if ($header) {
                $messages[] = $this->summarize_header($header, $folder);
            }
        }

        return $messages;
    }

    // Avoid a reversed copy of the entire IMAP index for each small page.
    private static function page(array $uids, int $offset, int $limit): array
    {
        $end = count($uids) - $offset;
        if ($end <= 0) return [];
        return array_reverse(array_slice($uids, max(0, $end - $limit), min($end, $limit)));
    }

    private function validity(string $folder): int
    {
        return (int) ($this->ctx->rcmail()->get_storage()->folder_data($folder)['UIDVALIDITY'] ?? 0);
    }

    private function require_scope(string $scope): void
    {
        if (!$this->ctx->has_scope($scope)) {
            throw new mcpcube_tool_error("This agent was not granted the '{$scope}' scope. Ask the user to re-pair with that scope enabled.");
        }
    }

    /** @return array<string, mixed> */
    private function summarize_header(rcube_message_header $header, string $folder): array
    {
        return [
            'uid' => (int) $header->uid,
            'uidvalidity' => $this->validity($folder),
            'folder' => $folder,
            'subject' => (string) ($header->subject ?? '(no subject)'),
            'from' => (string) ($header->from ?? ''),
            'to' => (string) ($header->to ?? ''),
            'date' => isset($header->timestamp) ? gmdate('c', (int) $header->timestamp) : (string) ($header->date ?? ''),
            'size' => (int) ($header->size ?? 0),
            'seen' => (bool) ($header->flags['SEEN'] ?? false),
            'flagged' => (bool) ($header->flags['FLAGGED'] ?? false),
            'answered' => (bool) ($header->flags['ANSWERED'] ?? false),
        ];
    }

    public function query(string $name,array $args): array
    {
        $this->require_scope('mail.read');
        $storage = $this->ctx->rcmail()->get_storage();
        $folder = $args['folder'] ?? 'INBOX';
        if ($name === 'read_thread') {
            $head = (new mcpcube_folders($this->ctx))->header($args);
            $parent=trim((string)$head->in_reply_to,'<> ');
            $keys = implode(' ',[$head->references ?? '',$parent!==''?"<$parent>":'',$head->messageID ?? '']);
            preg_match_all('/<[^<>\s"\\\\]{1,250}>/', $keys,$match);
            $root = $match[0][0] ?? '';
            if (!$root) {
                throw new mcpcube_tool_error('Message has no thread identifier.');
            }
            $id = rcube_imap_generic::escape($root,true);
            $filter = "OR HEADER Message-ID $id OR HEADER References $id HEADER In-Reply-To $id";
            $ids = $storage->search_once($folder,$filter)->get();
            $messages = [];
            foreach (array_slice($ids,-20) as $uid) {
                $m = $this->getMessage((int)$uid,$folder);
                $m['body_truncated'] = mb_strlen($m['body_text'])>4000;
                $m['body_text'] = mb_substr($m['body_text'],0,4000);
                $messages[]=$m;
            }
            return ['messages'=>$messages,'total'=>count($ids)];
        }
        $parts=[];
        foreach (['query'=>'TEXT','subject'=>'SUBJECT','from'=>'FROM','to'=>'TO'] as $k=>$op) {
            if (isset($args[$k])) $parts[]=$op.' '.rcube_imap_generic::escape($args[$k],true);
        }
        foreach (['since','before'] as $k) {
            if (!isset($args[$k])) continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d',$args[$k]);
            if (!$date || $date->format('Y-m-d')!==$args[$k]) throw new mcpcube_tool_error('Invalid date.');
            $parts[]=strtoupper($k).' '.$date->format('d-M-Y');
        }
        foreach (['seen','flagged'] as $key) {
            if (isset($args[$key])) $parts[]=($args[$key]?'':'UN').strtoupper($key);
        }
        if (!$parts) throw new mcpcube_tool_error('Provide a search filter.');
        $ids = $storage->search($folder, implode(' ',$parts))->get();
        $messages=[];
        foreach (self::page($ids,$args['offset']??0,$args['limit']??10) as $uid) {
            if ($h=$storage->get_message_headers($uid,$folder)) $messages[]=$this->summarize_header($h,$folder);
        }
        return ['messages'=>$messages,'total'=>count($ids)];
    }
}
