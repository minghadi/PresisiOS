import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join} from 'node:path';
import {createHash} from 'node:crypto';
export async function verifyWhatsApp({owner,kasir,manager,client,sql,mysql,directory}){
 await client()('whatsapp?branch=1',undefined,401);
 assert.equal((await owner('whatsapp?branch=1')).account,null);
 await kasir('whatsapp',{branch_id:1,action:'connect',version:0},403);
 await manager('whatsapp?branch=2',undefined,403);
 let a,b;
 if(mysql){a=(await owner('whatsapp',{branch_id:1,action:'connect',version:0})).account;b=(await owner('whatsapp',{branch_id:2,action:'connect',version:0})).account;}
 else{
  await owner('whatsapp',{branch_id:1,action:'connect',version:0},503);
  sql("INSERT INTO whatsapp_accounts(id,branch_id,instance_key,updated_at) VALUES(1,1,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','2026-11-26T11:00:00'),(2,2,'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','2026-11-26T11:00:00')");a={id:1,version:1};b={id:2,version:1};
 }
 const qr='data:image/png;base64,'+readFileSync(new URL('../../frontend/public/logo.png',import.meta.url)).toString('base64');
 mkdirSync(directory,{recursive:true});writeFileSync(join(directory,'worker-health.json'),'{}');
 sql(`UPDATE whatsapp_accounts SET connection_status='qr',qr_data='${qr}',qr_expires_at='2026-11-26T11:01:00',heartbeat_at='2026-11-26T11:00:00' WHERE id=${a.id}`);
 assert.equal((await kasir('whatsapp?branch=1')).account.qr_data,null);
 assert.equal((await manager('whatsapp?branch=1')).account.qr_data,qr);
 const status=await owner('whatsapp?branch=1');assert.equal(status.account.instance_key,undefined);
 const c=await owner('customers',{branch_id:1,name:'Customer WhatsApp',phone:'0812233445566'});
 const duplicate=await owner('customers',{branch_id:1,name:'Ibu Customer WA',phone:'+62 812233445566'});
 const other=await owner('customers',{branch_id:2,name:'Customer Cabang B WhatsApp',phone:'0812233445566'});
 for(const [account,branch,id,kind] of [[a.id,1,'http-wa-direct','personal'],[a.id,1,'http-wa-group','group'],[b.id,2,'http-wa-other','personal']]){
  sql(`INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,sender_phone,sender_name,recipient_phone,chat_kind,message_type,body,sent_at,received_at,source) VALUES(${account},${branch},'${kind==='group'?'120363001@g.us':'62812233445566@s.whatsapp.net'}','${id}','62812233445566@s.whatsapp.net','62812233445566','Customer WhatsApp','628999999999','${kind}','conversation','Halo, saya ingin reservasi pukul 14:00.','2026-11-26T11:00:00','2026-11-26T11:00:01','live')`);
 }
 sql(`INSERT INTO whatsapp_contacts(account_id,jid,phone,display_name,updated_at) VALUES(${a.id},'120363001@g.us','','Grup Customer Cabang A','2026-11-26T11:00:00')`);
 const list=await kasir('whatsapp/messages?branch=1');assert.equal(list.items.length,1);assert.equal(list.items[0].chat_kind,'personal');assert.deepEqual(list.items[0].customers.map(v=>v.id),[c.id,duplicate.id]);assert.ok(list.items.every(v=>!v.customers.some(x=>x.id===other.id)));
 assert.equal((await kasir(`whatsapp/messages?branch=1&customer=${c.id}`)).items.length,1);
 await kasir(`whatsapp/messages?branch=1&customer=${other.id}`,undefined,404);
 await kasir('whatsapp/messages?branch=2',undefined,403);
 await kasir('whatsapp/messages?branch=1&kind=group',undefined,400);
 assert.equal((await kasir('whatsapp/messages?branch=1&q=0812233445566')).items.length,1);
 assert.equal((await kasir('whatsapp/messages?branch=1&q=Ibu')).items.length,1);
 for(const [account,branch] of [[a.id,1],[b.id,2]])sql(`INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,direction,sender_phone,sender_name,recipient_phone,chat_kind,message_type,body,sent_at,received_at,source) VALUES(${account},${branch},'62812233445566@s.whatsapp.net','http-wa-out-${branch}','self','outgoing','628999999999','Kamalaya','62812233445566','personal','conversation','Tentu, reservasi Anda sudah kami catat.','2026-11-26T11:01:00','2026-11-26T11:01:00','live')`);
 const outgoing=await kasir('whatsapp/messages?branch=1&direction=outgoing');assert.equal(outgoing.items.length,1);assert.equal(outgoing.items[0].contact_phone,'62812233445566');assert.deepEqual(outgoing.items[0].customers.map(v=>v.id),[c.id,duplicate.id]);
 assert.equal((await kasir(`whatsapp/messages?branch=1&customer=${c.id}`)).items.length,2);
 assert.equal((await kasir('whatsapp/messages?branch=1&direction=outgoing&q=0812233445566')).items.length,1);
 assert.equal((await kasir('whatsapp/messages?branch=1&direction=outgoing&q=Ibu')).items.length,1);
 assert.equal((await kasir('whatsapp/messages?branch=1&direction=incoming')).items.length,1);
 await kasir('whatsapp/messages?branch=1&direction=invalid',undefined,400);
 assert.deepEqual((await owner('whatsapp/messages?branch=2&direction=outgoing')).items[0].customers.map(v=>v.id),[other.id]);
 const id=list.items[0].id,bytes=Buffer.from('Fixture WhatsApp attachment');
 sql(`UPDATE whatsapp_messages SET media_status='saved',media_mime='application/pdf',media_name='fixture.pdf',media_bytes=${bytes.length},media_sha256='${createHash('sha256').update(bytes).digest('hex')}' WHERE id=${id}`);
 sql(`INSERT INTO whatsapp_message_parts(message_id,kind,part,chunk_data) VALUES(${id},'media',0,X'${bytes.toString('hex')}')`);
 assert.equal(await kasir(`whatsapp/messages/${id}/media`),bytes.toString());assert.ok(kasir.lastHeaders['content-disposition'].startsWith('attachment'));
 await client()(`whatsapp/messages/${id}/media`,undefined,401);
 if(mysql){
  const paused=(await manager('whatsapp',{branch_id:1,action:'pause',version:a.version})).account;assert.equal(paused.qr_data,null);assert.equal(paused.desired_state,'stopped');
  await owner('whatsapp',{branch_id:1,action:'connect',version:a.version},409);
  await owner('whatsapp',{branch_id:2,action:'logout',version:b.version});
 }else sql('UPDATE whatsapp_accounts SET qr_data=NULL,connection_status=\'paused\',desired_state=\'stopped\'');
 assert.equal((await owner('whatsapp/messages?branch=1')).can_remove_messages,true);assert.equal((await manager('whatsapp/messages?branch=1')).can_remove_messages,false);assert.equal((await kasir('whatsapp/messages?branch=1')).can_remove_messages,false);
 const remove={branch_id:1,confirmation:'HAPUS'};
 await client()(`whatsapp/messages/${id}/remove`,remove,401);await manager(`whatsapp/messages/${id}/remove`,remove,403);await kasir(`whatsapp/messages/${id}/remove`,remove,403);
 await owner(`whatsapp/messages/${id}/remove`,{...remove,confirmation:''},400);await owner(`whatsapp/messages/${id}/remove`,{...remove,branch_id:2},404);
 assert.equal((await owner(`whatsapp/messages/${id}/remove`,remove)).removed,true);assert.equal((await owner(`whatsapp/messages/${id}/remove`,remove)).removed,true);
 assert.equal((await owner(`whatsapp/messages?branch=1&customer=${c.id}`)).items.length,1);await owner(`whatsapp/messages/${id}/media`,undefined,404);
 const clearStatus=await owner('whatsapp?branch=1');assert.equal(clearStatus.can_clear_history,true);
 assert.equal((await manager('whatsapp?branch=1')).can_clear_history,false);assert.equal((await kasir('whatsapp?branch=1')).can_clear_history,false);
 const clear={branch_id:1,version:clearStatus.account.version,confirmation:'HAPUS'};
 await client()('whatsapp/clear-history',clear,401);await manager('whatsapp/clear-history',clear,403);await kasir('whatsapp/clear-history',clear,403);
 await owner('whatsapp/clear-history',{...clear,confirmation:'hapus'},400);await owner('whatsapp/clear-history',{...clear,version:clear.version-1},409);
 const cleared=await owner('whatsapp/clear-history',clear);assert.equal(cleared.deleted_messages,2);assert.equal(cleared.account.version,clear.version+1);assert.equal(cleared.account.desired_state,clearStatus.account.desired_state);
 assert.equal((await owner('whatsapp/messages?branch=1')).items.length,0);assert.equal((await owner(`whatsapp/messages?branch=1&customer=${c.id}`)).items.length,0);
 assert.equal((await owner('whatsapp/messages?branch=2')).items.length,2);assert.equal((await owner(`customers/${c.id}`)).customer.id,c.id);
 await owner(`whatsapp/messages/${id}/media`,undefined,404);await owner('whatsapp/clear-history',clear,409);
}
