<?php
namespace App;

use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WhatsAppService
{
    public function __construct(private Database $db,private Operations $operations) {}

    private function scope(Request $request,array $p): int
    {
        return $this->operations->branch($request->isMethod('GET') ? (int)$request->query->get('branch',$this->operations->defaultBranch()) : ($p['branch_id'] ?? null));
    }

    public function status(int $branch): array
    {
        $this->operations->branch($branch);
        Database::check($this->operations->can('whatsapp') || $this->operations->can('whatsapp_connect'),'Anda tidak memiliki akses WhatsApp.',403);
        $row=$this->db->one('SELECT id,version,desired_state,connection_status,account_phone,display_name,qr_data,qr_expires_at,last_error,heartbeat_at,connected_at,last_message_at FROM whatsapp_accounts WHERE branch_id=?',[$branch]);
        $manage=$this->operations->can('whatsapp_connect',2);
        $directory=$_ENV['WHATSAPP_DATA_DIR'] ?? getenv('WHATSAPP_DATA_DIR') ?: dirname(__DIR__).'/var/whatsapp';
        $health=$directory.'/worker-health.json';
        $online=is_file($health) && filemtime($health)>=time()-30;
        if($row){
            if(!$manage || !$online || !$row['qr_expires_at'] || $row['qr_expires_at']<=Database::stamp())$row['qr_data']=null;
        }
        return ['account'=>$row,'worker_online'=>$online,'supported'=>$this->db->isMySql(),'can_manage'=>$manage,'can_clear_history'=>$this->operations->user['role']==='owner'];
    }

    private function clearHistory(int $branch,array $p): array
    {
        $this->operations->roles('owner');
        $this->operations->branch($branch);
        Database::check(($p['confirmation'] ?? null)==='HAPUS','Ketik HAPUS untuk menghapus riwayat WhatsApp.');
        $account=$this->db->one('SELECT id,version FROM whatsapp_accounts WHERE branch_id=?',[$branch]);
        Database::check(($p['version'] ?? null)===($account['version'] ?? 0),'Riwayat atau koneksi sudah diperbarui. Muat ulang sebelum menghapus.',409);
        $deleted=$this->db->one('SELECT count(*) n FROM whatsapp_messages WHERE branch_id=? AND deleted_at IS NULL',[$branch])['n'];
        $clearedAt=Database::stamp();
        // API writes and worker ingestion share the access_revision transaction lock.
        // Keep auth/epoch unchanged so clearing an archive does not reconnect the phone.
        $this->db->run('DELETE FROM whatsapp_message_parts WHERE message_id IN (SELECT id FROM whatsapp_messages WHERE branch_id=?)',[$branch]);
        $this->db->run('DELETE FROM whatsapp_messages WHERE branch_id=?',[$branch]);
        if($account)$this->db->run('UPDATE whatsapp_accounts SET messages_cleared_at=?,last_message_at=NULL,version=version+1,changed_by=?,updated_at=? WHERE id=?',[$clearedAt,$this->operations->user['id'],$clearedAt,$account['id']]);
        $this->operations->audit('WhatsApp: riwayat dihapus',['account_id'=>$account['id'] ?? null,'jumlah_pesan'=>$deleted,'batas_riwayat'=>$clearedAt],$branch);
        return [...$this->status($branch),'deleted_messages'=>$deleted,'cleared_at'=>$clearedAt];
    }

    private function removeMessage(int $id,int $branch,array $p): array
    {
        $this->operations->roles('owner');
        $this->operations->branch($branch);
        Database::check(($p['confirmation'] ?? null)==='HAPUS','Konfirmasi penghapusan pesan diperlukan.');
        $message=$this->db->one('SELECT id,account_id,message_type,direction,deleted_at FROM whatsapp_messages WHERE id=? AND branch_id=?',[$id,$branch]);
        Database::check((bool)$message,'Pesan tidak ditemukan di cabang ini.',404);
        if($message['deleted_at']!==null)return ['removed'=>true,'id'=>$id];
        $deletedAt=Database::stamp();
        $this->db->run('DELETE FROM whatsapp_message_parts WHERE message_id=?',[$id]);
        // Keep only the identity needed to reject a replay; message content is erased.
        $this->db->run("UPDATE whatsapp_messages SET deleted_at=?,body='',sender_name='',media_status='none',media_mime=NULL,media_name=NULL,media_bytes=NULL,media_sha256=NULL,media_attempts=0 WHERE id=?",[$deletedAt,$id]);
        $last=$this->db->one("SELECT max(received_at) last_at FROM whatsapp_messages WHERE account_id=? AND deleted_at IS NULL AND lower(replace(message_type,' ','')) NOT IN ('protocolmessage','stub')",[$message['account_id']])['last_at'];
        $this->db->run('UPDATE whatsapp_accounts SET last_message_at=? WHERE id=?',[$last,$message['account_id']]);
        $this->operations->audit('WhatsApp: pesan dihapus',['message_id'=>$id,'jenis'=>$message['message_type'],'arah'=>$message['direction']],$branch);
        return ['removed'=>true,'id'=>$id];
    }

    public function command(int $branch,array $p): array
    {
        $this->operations->branch($branch);
        $this->operations->allow('whatsapp_connect');
        Database::check($this->db->isMySql(),'Koneksi Baileys memerlukan database MySQL/MariaDB.',503);
        $action=$p['action'] ?? null;
        Database::check(in_array($action,['connect','pause','logout'],true),'Tindakan WhatsApp tidak valid.');
        $before=$this->db->one('SELECT * FROM whatsapp_accounts WHERE branch_id=?',[$branch]);
        Database::check(($p['version'] ?? null)===($before['version'] ?? 0),'Koneksi sudah diperbarui. Muat ulang sebelum melanjutkan.',409);
        if(!$before){
            Database::check($action==='connect','Koneksi WhatsApp belum dibuat.',409);
            $this->db->run("INSERT INTO whatsapp_accounts(branch_id,instance_key,desired_state,connection_status,changed_by,updated_at) VALUES(?,?,'running','connecting',?,?)",[$branch,bin2hex(random_bytes(24)),$this->operations->user['id'],Database::stamp()]);
        } else {
            $state=match($action){'connect'=>'running','pause'=>'stopped','logout'=>'logout'};
            $status=match($action){'connect'=>'connecting','pause'=>'paused','logout'=>'disconnecting'};
            $validQr=$before['connection_status']==='qr' && $before['qr_expires_at']>Database::stamp();
            $live=$before['heartbeat_at'] && $before['heartbeat_at']>=Database::now()->modify('-30 seconds')->format('Y-m-d\TH:i:s');
            if(!($action==='connect' && $before['desired_state']==='running' && $live && ($before['connection_status']==='connected' || $validQr))){
                $this->db->run('UPDATE whatsapp_accounts SET desired_state=?,connection_status=?,epoch=epoch+1,version=version+1,qr_data=NULL,qr_expires_at=NULL,last_error=NULL,changed_by=?,updated_at=? WHERE id=?',[$state,$status,$this->operations->user['id'],Database::stamp(),$before['id']]);
            }
        }
        $this->operations->audit('WhatsApp: '.$action,['account_id'=>$this->db->one('SELECT id FROM whatsapp_accounts WHERE branch_id=?',[$branch])['id']],$branch);
        return $this->status($branch);
    }

    public function messages(Request $request,int $branch): array
    {
        $this->operations->branch($branch);
        $this->operations->allow('whatsapp',1);
        $q=trim((string)$request->query->get('q',''));Database::check(mb_strlen($q)<=160,'Pencarian maksimal 160 karakter.');
        $kind=(string)$request->query->get('kind','');Database::check(in_array($kind,['','personal','broadcast','newsletter'],true),'Jenis percakapan tidak valid.');
        $direction=(string)$request->query->get('direction','');Database::check(in_array($direction,['','incoming','outgoing'],true),'Arah pesan tidak valid.');
        $contactPhone="CASE WHEN m.direction='outgoing' THEN m.recipient_phone ELSE m.sender_phone END";
        $before=(int)$request->query->get('before',0);Database::check($before>=0,'Halaman pesan tidak valid.');
        $canRemove=$this->operations->user['role']==='owner';
        $where=['m.branch_id=?',"m.chat_kind<>'group'","m.chat_jid NOT LIKE '%@g.us'",'m.deleted_at IS NULL',"lower(replace(m.message_type,' ','')) NOT IN ('protocolmessage','stub')"];$args=[$branch];
        if($before){
            $cursor=$this->db->one("SELECT sent_at FROM whatsapp_messages WHERE id=? AND branch_id=? AND chat_kind<>'group' AND chat_jid NOT LIKE '%@g.us' AND deleted_at IS NULL AND lower(replace(message_type,' ','')) NOT IN ('protocolmessage','stub')",[$before,$branch]);
            Database::check((bool)$cursor,'Halaman pesan tidak ditemukan.',404);
            $where[]='(m.sent_at<? OR (m.sent_at=? AND m.id<?))';$args=[...$args,$cursor['sent_at'],$cursor['sent_at'],$before];
        }
        if($kind){$where[]='m.chat_kind=?';$args[]=$kind;}
        if($direction){$where[]='m.direction=?';$args[]=$direction;}
        $phone=CustomerService::phoneKey($q);
        if($q!==''){
            $condition="(instr(lower(m.body),?)>0 OR instr(lower(m.sender_name),?)>0 OR (?!='' AND instr(($contactPhone),?)>0)";$args=[...$args,mb_strtolower($q),mb_strtolower($q),$phone,$phone];
            if($this->operations->can('customers')){$condition.=" OR EXISTS(SELECT 1 FROM customers p WHERE p.branch_id=m.branch_id AND p.phone_key=($contactPhone) AND p.phone_key<>'' AND instr(p.name_key,?)>0)";$args[]=CustomerService::nameKey($q);}
            $where[]=$condition.')';
        }
        $customerId=(int)$request->query->get('customer',0);
        if($customerId){
            $this->operations->allow('customers',1);
            $customer=$this->db->one('SELECT phone_key FROM customers WHERE id=? AND branch_id=?',[$customerId,$branch]);
            Database::check((bool)$customer,'Customer tidak ditemukan di cabang ini.',404);
            if($customer['phone_key']==='')return ['items'=>[],'has_more'=>false,'next_before'=>null,'can_remove_messages'=>$canRemove];
            $where[]="($contactPhone)=?";$args[]=$customer['phone_key'];
        }
        $rows=$this->db->rows("SELECT m.id,m.direction,m.sender_phone,m.sender_name,m.recipient_phone,($contactPhone) AS contact_phone,m.chat_kind,m.message_type,m.body,m.sent_at,m.received_at,m.source,m.media_status,m.media_mime,m.media_name,m.media_bytes,m.chat_jid,c.display_name AS chat_name FROM whatsapp_messages m LEFT JOIN whatsapp_contacts c ON c.account_id=m.account_id AND c.jid=m.chat_jid WHERE ".implode(' AND ',$where).' ORDER BY m.sent_at DESC,m.id DESC LIMIT 51',$args);
        $more=count($rows)>50;$rows=array_slice($rows,0,50);$matches=[];
        if($this->operations->can('customers')){
            $phones=array_values(array_unique(array_filter(array_column($rows,'contact_phone'))));
            if($phones)foreach($this->db->rows('SELECT id,name,phone,phone_key FROM customers WHERE branch_id=? AND phone_key IN ('.implode(',',array_fill(0,count($phones),'?')).') ORDER BY id',[$branch,...$phones]) as $customer){$key=$customer['phone_key'];unset($customer['phone_key']);$matches[$key][]=$customer;}
        }
        foreach($rows as &$row){
            $row['customers']=$matches[$row['contact_phone']] ?? [];
            $row['media_url']=$row['media_status']==='saved' ? '/api/whatsapp/messages/'.$row['id'].'/media' : null;
        }unset($row);
        return ['items'=>$rows,'has_more'=>$more,'next_before'=>$more ? $rows[count($rows)-1]['id'] : null,'can_remove_messages'=>$canRemove];
    }

    private function media(int $id): Response
    {
        $this->operations->allow('whatsapp',1);
        $row=$this->db->one("SELECT branch_id,media_status,media_mime,media_name,media_bytes,media_sha256 FROM whatsapp_messages WHERE id=? AND chat_kind<>'group' AND chat_jid NOT LIKE '%@g.us' AND deleted_at IS NULL AND lower(replace(message_type,' ','')) NOT IN ('protocolmessage','stub')",[$id]);
        Database::check((bool)$row,'Pesan tidak ditemukan.',404);$this->operations->branch($row['branch_id']);
        Database::check($row['media_status']==='saved','Lampiran belum tersedia.',404);
        $body='';foreach($this->db->rows("SELECT chunk_data FROM whatsapp_message_parts WHERE message_id=? AND kind='media' ORDER BY part",[$id]) as $part){$bytes=$part['chunk_data'];$body.=is_resource($bytes)?stream_get_contents($bytes):$bytes;}
        Database::check(strlen($body)===$row['media_bytes'] && hash_equals($row['media_sha256'],hash('sha256',$body)),'Lampiran tersimpan tidak lengkap.',500);
        $name=str_replace(["\r","\n",'/','\\'],'_',$row['media_name'] ?: 'whatsapp-'.$id);
        $mime=preg_match('#^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+-]+$#',$row['media_mime'] ?? '') ? $row['media_mime'] : 'application/octet-stream';
        return new Response($body,200,['Content-Type'=>$mime,'Content-Disposition'=>"attachment; filename=\"whatsapp-{$id}\"; filename*=UTF-8''".rawurlencode($name),'Content-Security-Policy'=>"default-src 'none'; sandbox"]);
    }

    public function dispatch(Request $request,string $path,array $p): array|Response
    {
        if($request->isMethod('GET') && preg_match('#^whatsapp/messages/(\d+)/media$#',$path,$match))return $this->media((int)$match[1]);
        $branch=$this->scope($request,$p);
        if($request->isMethod('GET'))return match($path){'whatsapp'=>$this->status($branch),'whatsapp/messages'=>$this->messages($request,$branch),default=>throw new HttpException(404,'Halaman WhatsApp tidak ditemukan.')};
        if($path==='whatsapp')return $this->command($branch,$p);
        if($request->isMethod('POST') && $path==='whatsapp/clear-history')return $this->clearHistory($branch,$p);
        if($request->isMethod('POST') && preg_match('#^whatsapp/messages/(\d+)/remove$#',$path,$match))return $this->removeMessage((int)$match[1],$branch,$p);
        throw new HttpException(404,'Tindakan WhatsApp tidak ditemukan.');
    }
}
