<?php
/** Binary-rich fixture for schema transfer and protected-table import checks. */
function seedWhatsAppFixture(PDO $pdo,int $branch=7,int $owner=41): array
{
    $pdo->prepare("INSERT INTO whatsapp_accounts(id,branch_id,instance_key,account_phone,changed_by,messages_cleared_at,updated_at) VALUES(301,?,?, '628999999999',?,'2026-12-14T00:00:00','2026-12-15T11:00:00')")->execute([$branch,str_repeat('d',48),$owner]);
    $auth=str_repeat("\0\xffencrypted-session-fixture'\\",24000);
    $q=$pdo->prepare("INSERT INTO whatsapp_auth VALUES(301,'creds','current',?)");$q->bindValue(1,$auth,PDO::PARAM_LOB);$q->execute();
    $pdo->exec("INSERT INTO whatsapp_contacts VALUES(301,'628120000@s.whatsapp.net','628120000','Customer 日本','2026-12-15T11:00:00')");
    $media=str_repeat("\0\xffWA-file'\\",120000);
    $pdo->prepare("INSERT INTO whatsapp_messages(id,account_id,branch_id,chat_jid,message_key,sender_jid,sender_phone,chat_kind,message_type,body,sent_at,received_at,source,media_status,media_mime,media_name,media_bytes,media_sha256) VALUES(302,301,?,'628120000@s.whatsapp.net','fixture-wa','628120000@s.whatsapp.net','628120000','personal','documentMessage','Tanya reservasi 日本','2026-12-15T11:00:00','2026-12-15T11:00:01','live','saved','application/pdf','fixture.pdf',?,?)")->execute([$branch,strlen($media),hash('sha256',$media)]);
    $pdo->prepare("INSERT INTO whatsapp_messages(id,account_id,branch_id,chat_jid,message_key,sender_jid,direction,sender_phone,recipient_phone,chat_kind,message_type,body,sent_at,received_at,source) VALUES(303,301,?,'628120000@s.whatsapp.net','fixture-wa-out','self','outgoing','628999999999','628120000','personal','conversation','Balasan cabang 日本','2026-12-15T11:01:00','2026-12-15T11:01:00','live')")->execute([$branch]);
    $pdo->prepare("INSERT INTO whatsapp_messages(id,account_id,branch_id,chat_jid,message_key,sender_jid,chat_kind,message_type,body,sent_at,received_at,source,deleted_at) VALUES(304,301,?,'628120000@s.whatsapp.net','fixture-wa-removed','628120000@s.whatsapp.net','personal','conversation','','2026-12-15T11:02:00','2026-12-15T11:02:00','live','2026-12-15T11:03:00')")->execute([$branch]);
    foreach(['raw'=>"\0raw-payload\xff",'media'=>$media] as $kind=>$bytes)foreach(str_split($bytes,49152) as $part=>$chunk){$q=$pdo->prepare('INSERT INTO whatsapp_message_parts VALUES(302,?,?,?)');$q->bindValue(1,$kind);$q->bindValue(2,$part,PDO::PARAM_INT);$q->bindValue(3,$chunk,PDO::PARAM_LOB);$q->execute();}
    return ['auth'=>$auth,'media'=>$media];
}
