<?php
declare(strict_types=1);
final class mcpcube_contacts
{
    public function __construct(private mcpcube_auth_context $ctx) {}
    private function format(array $r): array
    {
        $out=['id'=>(int)$r['ID']]+array_intersect_key($r,array_flip(['name','firstname','surname','organization','notes']));
        foreach (['email','phone'] as $field) $out[$field]=array_values(rcube_addressbook::get_col_values($field,$r,true));
        return $out;
    }
    public function run(string $name,array $args): array
    {
        $book=$this->ctx->rcmail()->get_address_book(rcube_addressbook::TYPE_DEFAULT,true);
        if (!$book instanceof rcube_contacts) throw new mcpcube_tool_error('Personal Roundcube address book unavailable.');
        $book->set_pagesize($args['limit']??50);
        if ($name==='search_contacts') {
            $list=isset($args['query'])?$book->search(['name','email'],$args['query'],0,true):$book->list_records();
            return ['contacts'=>array_map([$this,'format'],$list->records??[])];
        }
        $id=$args['id']??null;
        unset($args['id']);
        if ($id!==null && !($old=$book->get_record($id,true))) throw new mcpcube_tool_error('Contact not found.');
        if ($name==='get_contact') return $this->format($old);
        if (!$args) throw new mcpcube_tool_error('Missing contact fields.');
        if (isset($args['email'])) {
            if (!filter_var($args['email'],FILTER_VALIDATE_EMAIL)) throw new mcpcube_tool_error('Invalid email.');
            $duplicates=$book->search('email',$args['email'],1,true);
            foreach ($duplicates->records??[] as $record) {
                if ((int)$record['ID']!==$id) throw new mcpcube_tool_error('Address already in use.');
            }
            $book->reset();
        }
        if ($id===null) $id=$book->insert($args);
        else {
            // rcube_contacts rebuilds the vCard from the complete set of values on update.
            foreach (['ID','contact_id','user_id','changed','del','vcard','words'] as $meta) unset($old[$meta]);
            foreach (['email','phone'] as $field) {
                if (!isset($args[$field])) continue;
                foreach ($old as $key=>$values) {
                    if ($key!==$field && !str_starts_with($key,$field.':')) continue;
                    $values=(array)$values;
                    if (!$values) continue;
                    $values[array_key_first($values)]=$args[$field];
                    $old[$key]=$values;
                    unset($args[$field]);
                    break;
                }
            }
            if (!$book->update($id,$args+$old)) throw new mcpcube_tool_error('Contact update failed.');
        }
        if (!$id) throw new mcpcube_tool_error('Contact creation failed.');
        return ['id'=>(int)$id];
    }
}
