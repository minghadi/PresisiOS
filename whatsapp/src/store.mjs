import mysql from 'mysql2/promise';
import {createHash} from 'node:crypto';
import {BufferJSON,initAuthCreds,proto} from '@whiskeysockets/baileys';
import {encode,decode,normalize,stamp,phoneFromJid,text,isGroupJid,archiveEnvelope} from './normalize.mjs';
import {isVisualAttachment} from './media-policy.mjs';
export class Store {
 constructor(settings,vault){this.pool=mysql.createPool(settings);this.vault=vault;}
 async rows(sql,args=[]){return (await this.pool.execute(sql,args))[0];}
 async accounts(){return this.rows('SELECT a.* FROM whatsapp_accounts a JOIN branches b ON b.id=a.branch_id WHERE b.deleted_at IS NULL');}
 async transaction(account,fn,{epoch=true}={}){
  const db=await this.pool.getConnection();
  try{
   await db.beginTransaction();await db.execute('SELECT id FROM access_revision WHERE id=1 FOR UPDATE');
   const [rows]=await db.execute('SELECT a.* FROM whatsapp_accounts a JOIN branches b ON b.id=a.branch_id WHERE a.id=? AND a.instance_key=? AND b.deleted_at IS NULL',[account.id,account.instance_key]);
   if(!rows.length || (epoch && rows[0].epoch!==account.epoch)){await db.rollback();return null;}
   const result=await fn(db,rows[0]);await db.commit();return result===undefined?true:result;
  }catch(error){await db.rollback();throw error;}finally{db.release();}
 }
 async status(account,patch){
  const allowed=new Set(['connection_status','qr_data','qr_expires_at','last_error','heartbeat_at','account_phone','account_jid','display_name','connected_at','last_message_at','desired_state']);
  const keys=Object.keys(patch);if(keys.some(k=>!allowed.has(k)))throw new Error('Invalid status field');
  return this.transaction(account,db=>db.execute('UPDATE whatsapp_accounts SET '+keys.map(k=>k+'=?').join(',')+',updated_at=? WHERE id=?',[...keys.map(k=>patch[k]),stamp(),account.id]));
 }
 async auth(account){
  const store=this;
  const read=async(category,id)=>{
   const rows=await this.rows('SELECT w.value_data FROM whatsapp_auth w JOIN whatsapp_accounts a ON a.id=w.account_id WHERE w.account_id=? AND w.category=? AND w.key_id=? AND a.epoch=? AND a.instance_key=?',[account.id,category,id,account.epoch,account.instance_key]);
   return rows.length?decode(this.vault.open(rows[0].value_data,`${account.instance_key}/${category}/${id}`)):null;
  };
  const state={creds:await read('creds','current') || initAuthCreds(),keys:{
   get:async(category,ids)=>Object.fromEntries(await Promise.all(ids.map(async id=>{let value=await read(category,id);if(category==='app-state-sync-key' && value)value=proto.Message.AppStateSyncKeyData.fromObject(value);return [id,value];}))),
   set:async(data)=>this.transaction(account,async db=>{
    for(const [category,items] of Object.entries(data))for(const [id,value] of Object.entries(items)){
     if(value==null)await db.execute('DELETE FROM whatsapp_auth WHERE account_id=? AND category=? AND key_id=?',[account.id,category,id]);
     else await db.execute('INSERT INTO whatsapp_auth(account_id,category,key_id,value_data) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE value_data=VALUES(value_data)',[account.id,category,id,this.vault.seal(encode(value),`${account.instance_key}/${category}/${id}`)]);
    }
   }),
   list:async function*(category){for(const row of await store.rows('SELECT key_id FROM whatsapp_auth WHERE account_id=? AND category=?',[account.id,category]))yield [row.key_id,await read(category,row.key_id)];},
   listIds:async function*(category){for(const row of await store.rows('SELECT key_id FROM whatsapp_auth WHERE account_id=? AND category=?',[account.id,category]))yield row.key_id;},
   clear:()=>store.transaction(account,db=>db.execute("DELETE FROM whatsapp_auth WHERE account_id=? AND category<>'creds'",[account.id]))
  }};
  return {state,save:()=>state.keys.set({creds:{current:state.creds}})};
 }
 async clearAuth(account){return this.transaction(account,async db=>{await db.execute('DELETE FROM whatsapp_auth WHERE account_id=?',[account.id]);await db.execute('DELETE FROM whatsapp_contacts WHERE account_id=?',[account.id]);});}
 async contact(account,contact){
  if(isGroupJid(contact.id))return;
  const phone=phoneFromJid(contact.pn || contact.phoneNumber || contact.id);
  const ids=[...new Set([contact.id,contact.lid,contact.pn,contact.phoneNumber].filter(jid=>jid && !isGroupJid(jid)))];
  return this.transaction(account,async db=>{
   for(const jid of ids){
    if(jid.length>191)continue;
    await db.execute('INSERT INTO whatsapp_contacts(account_id,jid,phone,display_name,updated_at) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE phone=IF(VALUES(phone)=\'\',phone,VALUES(phone)),display_name=IF(VALUES(display_name)=\'\',display_name,VALUES(display_name)),updated_at=VALUES(updated_at)',[account.id,jid,phone,text(contact.name || contact.notify || contact.subject),stamp()]);
    if(phone){
     await db.execute("UPDATE whatsapp_messages SET sender_phone=? WHERE account_id=? AND direction='incoming' AND sender_jid=? AND sender_phone=''",[phone,account.id,jid]);
     await db.execute("UPDATE whatsapp_messages SET recipient_phone=? WHERE account_id=? AND direction='outgoing' AND chat_jid=? AND recipient_phone=''",[phone,account.id,jid]);
    }
   }
  });
 }
 async lookup(account,jid){return (await this.rows('SELECT phone,display_name FROM whatsapp_contacts WHERE account_id=? AND jid=?',[account.id,jid]))[0]||null;}
 async ingest(account,message,source='live',identity=''){
  const self=typeof identity==='string'?{phone:identity}:identity;
  const row=await normalize(message,source,jid=>this.lookup(account,jid),{phone:account.account_phone || '',name:account.display_name || '',...self});if(!row)return null;
  return this.transaction(account,async(db,current)=>{
   if(current.messages_cleared_at && (row.sent_at<=current.messages_cleared_at || (source==='history' && !(Number(message.messageTimestamp)>0))))return null;
   const peerPhone=row.direction==='outgoing'?row.recipient_phone:row.sender_phone;
   const peerColumn=row.direction==='outgoing'?'recipient_phone':'sender_phone';
   if(peerPhone){
    const alternate=row.chat_kind==='personal'?message.key?.remoteJidAlt:message.key?.participantAlt;
    const peerJid=row.direction==='outgoing'?row.chat_jid:row.sender_jid;
    const jidColumn=row.direction==='outgoing'?'chat_jid':'sender_jid';
    await db.execute(`UPDATE whatsapp_messages SET ${peerColumn}=? WHERE account_id=? AND direction=? AND ${peerColumn}='' AND (${jidColumn}=? OR ${jidColumn}=?)`,[peerPhone,account.id,row.direction,peerJid,alternate||peerJid]);
   }
   const [duplicates]=await db.execute(`SELECT id,message_type,deleted_at FROM whatsapp_messages WHERE account_id=? AND direction=? AND message_key=? AND ((chat_jid=? AND sender_jid=?) OR (?<>'' AND ${peerColumn}=? AND (chat_jid=? OR (chat_kind='personal' AND ?='personal')))) ORDER BY id LIMIT 1`,[account.id,row.direction,row.message_key,row.chat_jid,row.sender_jid,peerPhone,peerPhone,row.chat_jid,row.chat_kind]);
   if(duplicates.length){
    const old=duplicates[0];
    if(old.deleted_at!==null)return null;
    if(old.message_type==='stub' && row.message_type!=='stub'){
     await db.execute('UPDATE whatsapp_messages SET message_type=?,body=?,sender_name=?,media_status=?,media_mime=?,media_name=?,media_bytes=? WHERE id=?',[row.message_type,row.body,row.sender_name,row.media_status,row.media_mime,row.media_name,row.media_bytes,old.id]);
     await db.execute("DELETE FROM whatsapp_message_parts WHERE message_id=? AND kind='raw'",[old.id]);await this.parts(db,old.id,'raw',encode(archiveEnvelope(message)));
    }
    return old.id;
   }
   const values={account_id:account.id,branch_id:account.branch_id,...row};
   const keys=Object.keys(values);
   const [insert]=await db.execute('INSERT INTO whatsapp_messages('+keys.join(',')+') VALUES('+keys.map(()=>'?').join(',')+') ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',Object.values(values));
   const [found]=await db.execute('SELECT id,sender_phone FROM whatsapp_messages WHERE account_id=? AND chat_jid=? AND message_key=? AND sender_jid=?',[account.id,row.chat_jid,row.message_key,row.sender_jid]);
   const id=found[0].id;
   if(!found[0].sender_phone && row.sender_phone)await db.execute('UPDATE whatsapp_messages SET sender_phone=? WHERE id=?',[row.sender_phone,id]);
   const [parts]=await db.execute("SELECT 1 FROM whatsapp_message_parts WHERE message_id=? AND kind='raw' LIMIT 1",[id]);
   if(!parts.length)await this.parts(db,id,'raw',encode(archiveEnvelope(message)));
   if(insert.affectedRows===1)await db.execute('UPDATE whatsapp_accounts SET last_message_at=? WHERE id=?',[stamp(),account.id]);return id;
  },{epoch:false});
 }
 async parts(db,id,kind,bytes){for(let offset=0,part=0;offset<bytes.length;offset+=49152,part++)await db.execute('INSERT INTO whatsapp_message_parts(message_id,kind,part,chunk_data) VALUES(?,?,?,?)',[id,kind,part,bytes.subarray(offset,offset+49152)]);}
 async raw(id){const rows=await this.rows("SELECT chunk_data FROM whatsapp_message_parts WHERE message_id=? AND kind='raw' ORDER BY part",[id]);return rows.length?decode(Buffer.concat(rows.map(r=>r.chunk_data))):null;}
 async getMessage(account,key){
  if(isGroupJid(key.remoteJid))return undefined;
  const direction=typeof key.fromMe==='boolean' ? key.fromMe?'outgoing':'incoming' : null;
  const rows=await this.rows('SELECT id FROM whatsapp_messages WHERE account_id=? AND chat_jid=? AND message_key=? AND deleted_at IS NULL'+(direction?' AND direction=?':'')+' ORDER BY id LIMIT 1',[account.id,key.remoteJid||'',key.id||'',...(direction?[direction]:[])]);
  return rows.length?(await this.raw(rows[0].id))?.message:undefined;
 }
 async pendingMedia(){return this.rows("SELECT m.id,m.account_id,m.message_type,m.media_mime,m.media_name,m.media_bytes,a.branch_id,a.instance_key,a.epoch FROM whatsapp_messages m JOIN whatsapp_accounts a ON a.id=m.account_id WHERE m.media_status='pending' AND m.media_attempts<3 AND m.chat_kind<>'group' AND m.chat_jid NOT LIKE '%@g.us' AND m.deleted_at IS NULL AND m.message_type NOT IN ('protocolMessage','stub') ORDER BY m.id LIMIT 5");}
 async saveMedia(account,id,bytes,status='saved'){
  return this.transaction(account,async db=>{
   const [rows]=await db.execute('SELECT id,message_type,media_mime,media_name FROM whatsapp_messages WHERE id=? AND account_id=? AND deleted_at IS NULL',[id,account.id]);if(!rows.length)return;
   if(isVisualAttachment(rows[0].message_type,rows[0].media_mime,rows[0].media_name)){bytes=null;status='not_stored';}
   if(bytes){await db.execute("DELETE FROM whatsapp_message_parts WHERE message_id=? AND kind='media'",[id]);await this.parts(db,id,'media',bytes);}
   await db.execute('UPDATE whatsapp_messages SET media_status=?,media_attempts=media_attempts+1,media_bytes=coalesce(?,media_bytes),media_sha256=? WHERE id=?',[status,bytes?.length??null,bytes?createHash('sha256').update(bytes).digest('hex'):null,id]);
  },{epoch:false});
 }
 async failedMedia(account,id){return this.transaction(account,db=>db.execute("UPDATE whatsapp_messages SET media_status=IF(media_attempts>=2,'unavailable','pending'),media_attempts=media_attempts+1 WHERE id=? AND account_id=? AND deleted_at IS NULL",[id,account.id]),{epoch:false});}
 async close(){await this.pool.end();}
}
