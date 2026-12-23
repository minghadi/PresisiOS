<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,BranchService,Database,Operations,WhatsAppService};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';$_ENV['DATABASE_PATH']=':memory:';putenv('KAMALAYA_TEST_CLOCK=2026-11-26T11:00:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty dedicated test database');
$directory=dirname(__DIR__).'/var/wa-api-tests-'.bin2hex(random_bytes(5));mkdir($directory,0700,true);file_put_contents($directory.'/worker-health.json','{}');$_ENV['WHATSAPP_DATA_DIR']=$directory;
$db->run("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B'),(3,'C')");
$db->run("INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(2,'Manager','manager@example.test','!fixture','manager',1),(3,'Kasir','cashier@example.test','!fixture','kasir',1),(4,'Terapis','therapist@example.test','!fixture','terapis',1)");
$db->run("INSERT INTO customers(id,branch_id,name,name_key,phone,phone_key,created_at) VALUES(11,1,'Sari','sari','08123456789','628123456789',?),(12,1,'Nyonya Putri','nyonya putri','+62 812 3456 789','628123456789',?),(13,2,'Cabang B Sari','cabang b sari','08123456789','628123456789',?),(14,1,'Tanpa nomor','tanpa nomor','','',?)",array_fill(0,4,Database::stamp()));
$qr='data:image/png;base64,'.base64_encode(file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png'));
foreach([101=>1,102=>2] as $account=>$branch){$db->run("INSERT INTO whatsapp_accounts(id,branch_id,instance_key,desired_state,connection_status,qr_data,qr_expires_at,heartbeat_at,changed_by,updated_at) VALUES(?,?,?,'running','qr',?,'2026-11-26T11:01:00',?,1,?)",[$account,$branch,str_repeat((string)$branch,48),$qr,Database::stamp(),Database::stamp()]);$db->run('INSERT INTO whatsapp_auth VALUES(?,?,?,?)',[$account,'creds','current','secret-should-not-leak']);$db->run('INSERT INTO whatsapp_contacts VALUES(?,?,?,?,?)',[$account,'628123456789@s.whatsapp.net','628123456789','Kontak WhatsApp',Database::stamp()]);}
foreach([[201,101,1,'personal'],[202,101,1,'group'],[203,102,2,'personal']] as [$id,$account,$branch,$kind])$db->run("INSERT INTO whatsapp_messages(id,account_id,branch_id,chat_jid,message_key,sender_jid,sender_phone,sender_name,recipient_phone,chat_kind,message_type,body,sent_at,received_at,source) VALUES(?,?,?, ?,?,'628123456789@s.whatsapp.net','628123456789','Sari WhatsApp','628999999999',?,'conversation','Selamat pagi, boleh reservasi?',?,?, 'live')",[$id,$account,$branch,$kind==='group'?'120363000@g.us':'628123456789@s.whatsapp.net','message-'.$id,$kind,Database::stamp(),Database::stamp()]);
$ops=new Operations($db,new Access($db));$api=new WhatsAppService($db,$ops);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function actor(int $id):void{global $ops,$db;$ops->user=$db->one('SELECT * FROM users WHERE id=?',[$id]);}
function request(string $path,array $p=null):array|Symfony\Component\HttpFoundation\Response{global $db,$api;$r=Request::create('/api/'.$path,$p===null?'GET':'POST');if($p!==null)$db->begin();try{$v=$api->dispatch($r,explode('?',$path)[0],$p??[]);if($p!==null)$db->finish(true);return $v;}catch(Throwable $e){if($p!==null)$db->finish(false);throw $e;}}
function reject(string $path,?array $p,int $code):void{try{request($path,$p);throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$code,'Expected HTTP '.$code);}}
$beforeMigration=$db->rows('SELECT id,body,sender_phone,recipient_phone FROM whatsapp_messages ORDER BY id');
$db->pdo->exec('ALTER TABLE whatsapp_messages DROP COLUMN direction');$db->ensureWhatsApp();$db->ensureWhatsApp();
check($db->rows('SELECT id,body,sender_phone,recipient_phone FROM whatsapp_messages ORDER BY id')===$beforeMigration,'Direction migration preserves all existing fields');
check($db->one("SELECT count(*) n FROM whatsapp_messages WHERE direction='incoming'")['n']===3,'Legacy messages default to incoming');
actor(3);$state=request('whatsapp?branch=1');check($state['account']['qr_data']===null && !$state['can_manage'],'Reader cannot obtain pairing QR');check(!str_contains(json_encode($state),'secret-should-not-leak') && !str_contains(json_encode($state),'instance_key'),'Auth and instance identity never exposed');
reject('whatsapp?branch=2',null,403);reject('whatsapp',['branch_id'=>1,'action'=>'connect','version'=>1],403);
$list=request('whatsapp/messages?branch=1');check(count($list['items'])===1 && $list['items'][0]['id']===201,'Branch inbox excludes legacy group messages');check(array_column($list['items'][0]['customers'],'id')===[11,12],'All same-phone customer profiles linked, no arbitrary merge');
check(count(request('whatsapp/messages?branch=1&customer=11')['items'])===1,'Customer history excludes group sender messages');check(request('whatsapp/messages?branch=1&customer=14')['items']===[],'Empty customer phone never matches unidentified messages');
reject('whatsapp/messages?branch=1&customer=13',null,404);reject('whatsapp/messages?branch=2',null,403);
check(count(request('whatsapp/messages?branch=1&q=Nyonya')['items'])===1,'Customer-name search excludes groups');check(count(request('whatsapp/messages?branch=1&q=08123456789')['items'])===1,'Normalized phone search excludes groups');
reject('whatsapp/messages?branch=1&kind=group',null,400);reject('whatsapp/messages?branch=1&kind=bad',null,400);reject('whatsapp/messages?branch=1&q='.str_repeat('a',161),null,400);
reject('whatsapp/messages?branch=1&before=202',null,404);reject('whatsapp/messages/202/media',null,404);
$db->run("INSERT INTO role_permissions VALUES('kasir','customers',0)");check(request('whatsapp/messages?branch=1')['items'][0]['customers']===[],'Customer links obey Customer permission');check(request('whatsapp/messages?branch=1&q=Nyonya')['items']===[],'Customer-name search obeys Customer permission');reject('whatsapp/messages?branch=1&customer=11',null,403);
actor(4);reject('whatsapp?branch=1',null,403);reject('whatsapp/messages?branch=1',null,403);
actor(2);check(request('whatsapp?branch=1')['account']['qr_data']===$qr,'Manager with connection permission can see live QR');
$db->run("UPDATE whatsapp_accounts SET qr_expires_at='2026-11-26T10:59:00' WHERE id=101");check(request('whatsapp?branch=1')['account']['qr_data']===null,'Expired QR not returned');$db->run("UPDATE whatsapp_accounts SET qr_expires_at='2026-11-26T11:01:00' WHERE id=101");
touch($directory.'/worker-health.json',time()-60);clearstatcache();check(request('whatsapp?branch=1')['account']['qr_data']===null,'Offline worker QR not returned');touch($directory.'/worker-health.json');clearstatcache();
reject('whatsapp',['branch_id'=>2,'action'=>'pause','version'=>1],403);
if($db->isMySql()){
    $paused=request('whatsapp',['branch_id'=>1,'action'=>'pause','version'=>1]);check($paused['account']['desired_state']==='stopped' && $paused['account']['qr_data']===null,'Pause hides QR');
    check($db->one('SELECT count(*) n FROM whatsapp_auth WHERE account_id=101')['n']===1,'Pause preserves encrypted session');reject('whatsapp',['branch_id'=>1,'action'=>'connect','version'=>1],409);
    $connected=request('whatsapp',['branch_id'=>1,'action'=>'connect','version'=>$paused['account']['version']]);check($connected['account']['desired_state']==='running','Resume requested');
    $out=request('whatsapp',['branch_id'=>1,'action'=>'logout','version'=>$connected['account']['version']]);check($out['account']['desired_state']==='logout' && $out['account']['qr_data']===null,'Logout request revokes QR immediately');
    actor(1);$new=request('whatsapp',['branch_id'=>3,'action'=>'connect','version'=>0]);check($new['account']['connection_status']==='connecting','Create per-branch connection');reject('whatsapp',['branch_id'=>3,'action'=>'send','version'=>1],400);
}else reject('whatsapp',['branch_id'=>1,'action'=>'connect','version'=>1],503);
actor(1);$bytes=random_bytes(110000);$db->run("UPDATE whatsapp_messages SET media_status='saved',media_mime='application/pdf',media_name='../nota.pdf',media_bytes=?,media_sha256=? WHERE id=201",[strlen($bytes),hash('sha256',$bytes)]);
foreach(str_split($bytes,49152) as $part=>$value){$q=$db->prepare("INSERT INTO whatsapp_message_parts VALUES(201,'media',?,?)");$q->bindValue(1,$part,PDO::PARAM_INT);$q->bindValue(2,$value,PDO::PARAM_LOB);$q->execute();}
$file=request('whatsapp/messages/201/media');check($file->getContent()===$bytes,'Media chunk download is byte exact');check(str_contains($file->headers->get('Content-Disposition'),'attachment'),'Media is an attachment');
actor(3);reject('whatsapp/messages/203/media',null,403);actor(4);reject('whatsapp/messages/201/media',null,403);actor(1);reject('whatsapp/auth?branch=1',null,404);
$db->run("INSERT INTO customers(id,branch_id,name,name_key,phone,phone_key,created_at) VALUES(15,1,'Nomor cabang','nomor cabang','628999999999','628999999999',?)",[Database::stamp()]);
foreach([[204,101,1,'628123456789'],[205,102,2,'628123456789'],[206,101,1,'']] as [$id,$account,$branch,$recipient])$db->run("INSERT INTO whatsapp_messages(id,account_id,branch_id,chat_jid,message_key,sender_jid,direction,sender_phone,sender_name,recipient_phone,chat_kind,message_type,body,sent_at,received_at,source) VALUES(?,?,?,? ,?,'self','outgoing','628999999999','Kamalaya',?,'personal','conversation','Balasan cabang',?,?,'live')",[$id,$account,$branch,$recipient?$recipient.'@s.whatsapp.net':'999@lid','out-'.$id,$recipient,Database::stamp(),Database::stamp()]);
check(count(request('whatsapp/messages?branch=1&customer=11')['items'])===2,'Customer history includes incoming sender and outgoing recipient');
check(request('whatsapp/messages?branch=1&customer=15')['items']===[],'Branch sender number is not matched as outgoing customer');
$outgoing=request('whatsapp/messages?branch=1&direction=outgoing');check(count($outgoing['items'])===2,'Outgoing direction filter follows branch scope');
$sent=array_values(array_filter($outgoing['items'],fn($row)=>$row['id']===204))[0];check(array_column($sent['customers'],'id')===[11,12] && $sent['contact_phone']==='628123456789','Outgoing links use the recipient');
$unknown=array_values(array_filter($outgoing['items'],fn($row)=>$row['id']===206))[0];check($unknown['customers']===[] && $unknown['contact_phone']==='','Unresolved outgoing recipient never uses branch sender as customer');
check(count(request('whatsapp/messages?branch=1&direction=outgoing&q=08123456789')['items'])===1,'Outgoing phone search uses normalized recipient');
check(count(request('whatsapp/messages?branch=1&direction=outgoing&q=Nyonya')['items'])===1,'Outgoing customer-name search uses recipient');
check(count(request('whatsapp/messages?branch=1&direction=incoming')['items'])===1,'Incoming direction remains available');reject('whatsapp/messages?branch=1&direction=invalid',null,400);
check(array_column(request('whatsapp/messages?branch=2&direction=outgoing')['items'][0]['customers'],'id')===[13],'Outgoing recipient matches only the same branch');
$db->run("UPDATE whatsapp_messages SET media_status='saved',media_mime='application/pdf',media_name='balasan.pdf',media_bytes=?,media_sha256=? WHERE id=204",[strlen($bytes),hash('sha256',$bytes)]);
$db->run("INSERT INTO whatsapp_message_parts SELECT 204,kind,part,chunk_data FROM whatsapp_message_parts WHERE message_id=201");actor(3);check(request('whatsapp/messages/204/media')->getContent()===$bytes,'Outgoing attachments obey the same authenticated download path');reject('whatsapp/messages/205/media',null,403);actor(1);
for($i=0;$i<60;$i++)$db->run("INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,chat_kind,message_type,body,sent_at,received_at,source) VALUES(101,1,'page@s.whatsapp.net',?,'page@s.whatsapp.net','personal','conversation','PAGINATION',?,?,'history')",['page-'.$i,($i%2?'2026-11-25':'2026-11-26').'T10:00:00',Database::stamp()]);
$page=request('whatsapp/messages?branch=1&q=PAGINATION');check(count($page['items'])===50 && $page['has_more'],'Pagination first page');$next=request('whatsapp/messages?branch=1&q=PAGINATION&before='.$page['next_before']);check(count($next['items'])===10 && !$next['has_more'],'Chronological cursor includes late-arriving history');check(!array_intersect(array_column($page['items'],'id'),array_column($next['items'],'id')),'Pages do not overlap');reject('whatsapp/messages?branch=1&before=203',null,404);
$visible=count(request('whatsapp/messages?branch=1')['items']);
foreach(['protocolMessage','stub'] as $type)$db->run("INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,chat_kind,message_type,body,sent_at,received_at,source) VALUES(101,1,'legacy@s.whatsapp.net',?,'legacy@s.whatsapp.net','personal',?,'SYSTEM ROW',?,?,'history')",['legacy-'.$type,$type,Database::stamp(),Database::stamp()]);
check(count(request('whatsapp/messages?branch=1')['items'])===$visible && request('whatsapp/messages?branch=1&q=SYSTEM%20ROW')['items']===[],'Legacy protocol and stub rows are hidden from lists and search');
check(request('whatsapp/messages?branch=1')['can_remove_messages'],'Owner sees per-message removal');
$remove=['branch_id'=>1,'confirmation'=>'HAPUS'];
foreach([2,3,4] as $uid){actor($uid);$db->run('INSERT INTO role_permissions(role,feature,level) VALUES(?,?,2) ON CONFLICT(role,feature) DO UPDATE SET level=excluded.level',[$ops->user['role'],'whatsapp']);check(!request('whatsapp/messages?branch=1')['can_remove_messages'],'Non-owner never sees per-message removal');reject('whatsapp/messages/201/remove',$remove,403);}
actor(1);reject('whatsapp/messages/201/remove',[...$remove,'confirmation'=>''],400);reject('whatsapp/messages/201/remove',[...$remove,'branch_id'=>2],404);reject('whatsapp/messages/205/remove',$remove,404);
$authBeforeRemove=$db->rows('SELECT * FROM whatsapp_auth ORDER BY account_id');$customersBeforeRemove=$db->rows('SELECT * FROM customers ORDER BY id');
foreach([201,204] as $messageId){
 check(request('whatsapp/messages/'.$messageId.'/remove',$remove)['removed'],'Owner removes incoming and outgoing messages');
 $redacted=$db->one('SELECT * FROM whatsapp_messages WHERE id=?',[$messageId]);check($redacted['deleted_at']===Database::stamp() && $redacted['body']==='' && $redacted['sender_name']==='' && $redacted['media_name']===null,'Removal erases body, display name and file metadata');
 check($db->one('SELECT count(*) n FROM whatsapp_message_parts WHERE message_id=?',[$messageId])['n']===0,'Removal erases raw/media content');reject('whatsapp/messages/'.$messageId.'/media',null,404);
}
check(request('whatsapp/messages?branch=1&customer=11')['items']===[],'Removed messages disappear from Customer conversation');
reject('whatsapp/messages?branch=1&before=201',null,404);
$removeAudits=$db->one("SELECT count(*) n FROM audit WHERE action='WhatsApp: pesan dihapus'")['n'];request('whatsapp/messages/201/remove',$remove);
check($db->one("SELECT count(*) n FROM audit WHERE action='WhatsApp: pesan dihapus'")['n']===$removeAudits && $removeAudits===2,'Removal retries do not duplicate audit entries');
check($db->rows('SELECT * FROM whatsapp_auth ORDER BY account_id')===$authBeforeRemove && $db->rows('SELECT * FROM customers ORDER BY id')===$customersBeforeRemove,'Per-message removal preserves auth and Customer data');
check($db->one('SELECT deleted_at FROM whatsapp_messages WHERE id=205')['deleted_at']===null,'Other branch messages remain available');
$clear=['branch_id'=>1,'version'=>request('whatsapp?branch=1')['account']['version'],'confirmation'=>'HAPUS'];
check(request('whatsapp?branch=1')['can_clear_history'],'Owner may clear history');
foreach([2,3,4] as $uid){actor($uid);$db->run('INSERT INTO role_permissions(role,feature,level) VALUES(?,?,2) ON CONFLICT(role,feature) DO UPDATE SET level=excluded.level',[$ops->user['role'],'whatsapp']);check(!request('whatsapp?branch=1')['can_clear_history'],'Non-owner never sees history deletion capability');reject('whatsapp/clear-history',$clear,403);}
actor(1);
foreach(['','hapus',' HAPUS','HAPUS ',null] as $confirmation)reject('whatsapp/clear-history',[...$clear,'confirmation'=>$confirmation],400);
reject('whatsapp/clear-history',[...$clear,'version'=>$clear['version']-1],409);
$accountBefore=$db->one('SELECT * FROM whatsapp_accounts WHERE branch_id=1');$authBefore=$db->rows('SELECT * FROM whatsapp_auth ORDER BY account_id');$contactsBefore=$db->rows('SELECT * FROM whatsapp_contacts ORDER BY account_id,jid');$customersBefore=$db->rows('SELECT * FROM customers ORDER BY id');
$db->run("INSERT INTO whatsapp_message_parts VALUES(203,'raw',0,'other branch payload')");
$messagesBefore=$db->one('SELECT count(*) n FROM whatsapp_messages WHERE branch_id=1 AND deleted_at IS NULL')['n'];
$cleared=request('whatsapp/clear-history',$clear);
check($cleared['deleted_messages']===$messagesBefore && $db->one('SELECT count(*) n FROM whatsapp_messages WHERE branch_id=1')['n']===0,'Clear removes every message direction and legacy group row in the selected branch');
check(request('whatsapp/messages?branch=1')['items']===[] && request('whatsapp/messages?branch=1&customer=11')['items']===[],'Inbox and Customer history are empty after clearing');
check($db->one('SELECT count(*) n FROM whatsapp_message_parts')['n']===1 && $db->one("SELECT chunk_data FROM whatsapp_message_parts WHERE message_id=203")['chunk_data']==='other branch payload','Clear deletes media/raw parts and preserves other branch attachments');
check($db->rows('SELECT * FROM whatsapp_auth ORDER BY account_id')===$authBefore && $db->rows('SELECT * FROM whatsapp_contacts ORDER BY account_id,jid')===$contactsBefore && $db->rows('SELECT * FROM customers ORDER BY id')===$customersBefore,'Clear preserves authentication, contacts and Customer data');
$accountAfter=$db->one('SELECT * FROM whatsapp_accounts WHERE branch_id=1');$allowed=array_flip(['version','messages_cleared_at','last_message_at','changed_by','updated_at']);
check(array_diff_key($accountBefore,$allowed)===array_diff_key($accountAfter,$allowed),'Clear preserves connection, QR, epoch and account identity');
check($accountAfter['messages_cleared_at']===Database::stamp() && $accountAfter['last_message_at']===null && $accountAfter['version']===$clear['version']+1,'Clear records cutoff and advances optimistic revision');
$audit=$db->one("SELECT * FROM audit WHERE action='WhatsApp: riwayat dihapus' ORDER BY id DESC LIMIT 1");$details=json_decode($audit['details'],true);
check($audit['user_id']===1 && $audit['branch_id']===1 && $details['jumlah_pesan']===$messagesBefore,'Clear audit records Owner, branch and count without message content');
reject('whatsapp/clear-history',$clear,409);reject('whatsapp/messages/201/media',null,404);
check(request('whatsapp/clear-history',[...$clear,'version'=>$accountAfter['version']])['deleted_messages']===0,'Repeated clear of an empty archive is safe');
$db->run('UPDATE users SET branch_id=2 WHERE branch_id=1');$db->begin();try{(new BranchService($db,$ops))->delete(1,['version'=>1,'confirmation'=>'HAPUS','permanent'=>true]);$db->finish(true);}catch(Throwable $e){$db->finish(false);throw $e;}
check(!$db->one('SELECT id FROM whatsapp_accounts WHERE id=101') && !$db->one('SELECT id FROM whatsapp_messages WHERE branch_id=1'),'Permanent branch deletion removes WhatsApp account and messages');check($db->one('SELECT count(*) n FROM whatsapp_message_parts')['n']===1,'Permanent deletion preserves other branch chunks');check($db->one('SELECT id FROM whatsapp_accounts WHERE id=102')!==null && $db->one('SELECT id FROM whatsapp_messages WHERE id=203')!==null,'Other branch account and messages preserved');
unlink($directory.'/worker-health.json');rmdir($directory);
echo "Passed {$checks} WhatsApp permissions, QR privacy, matching, history, media and deletion checks (".$db->connection['driver'].").",PHP_EOL;
