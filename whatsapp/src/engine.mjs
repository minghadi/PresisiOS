import makeWASocket,{Browsers,DisconnectReason,makeCacheableSignalKeyStore,downloadMediaMessage,normalizeMessageContent,getContentType} from '@whiskeysockets/baileys';
import QRCode from 'qrcode';
import pino from 'pino';
import {createHash} from 'node:crypto';
import {stamp,phoneFromJid,encode,text,isGroupJid,isSystemMessage} from './normalize.mjs';
import {isVisualAttachment} from './media-policy.mjs';
const logger=pino({level:'silent'});
export class Engine {
 constructor(store,spool,options={}){this.store=store;this.spool=spool;this.sockets=new Map();this.options=options;this.socketFactory=options.socketFactory||makeWASocket;this.download=options.download||downloadMediaMessage;this.pending=new Set();this.closing=false;}
 task(fn){const promise=Promise.resolve().then(fn).catch(error=>{this.options.onError?.(error);}).finally(()=>this.pending.delete(promise));this.pending.add(promise);return promise;}
 async reconcile(accounts){
  const instances=new Map(accounts.map(a=>[a.id,a.instance_key]));
  for(const [id,session] of this.sockets)if(instances.get(id)!==session.account.instance_key){try{await session.socket.logout();}catch{}await this.stop(session);this.sockets.delete(id);}
  for(const account of accounts){
   const old=this.sockets.get(account.id);
   if(account.desired_state==='logout'){
    if(old){try{await old.socket.logout();}catch{}await this.stop(old);this.sockets.delete(account.id);}
    await this.store.clearAuth(account);
    await this.store.status(account,{desired_state:'stopped',connection_status:'disconnected',qr_data:null,qr_expires_at:null,account_phone:null,account_jid:null,display_name:null,heartbeat_at:stamp()});continue;
   }
   if(account.desired_state!=='running'){
    if(old){await this.stop(old);this.sockets.delete(account.id);}
    await this.store.status(account,{heartbeat_at:stamp()});continue;
   }
   if(old && old.account.epoch!==account.epoch){await this.stop(old);this.sockets.delete(account.id);}
   const current=this.sockets.get(account.id);
   if(!current || (current.closed && Date.now()>=current.retryAt)){
    if(current)await this.stop(current);
    try{await this.connect(account,current?.failures||0);}catch(error){
     this.sockets.delete(account.id);await this.store.status(account,{connection_status:'error',qr_data:null,last_error:'Koneksi belum dapat dibuka. Worker akan mencoba kembali.',heartbeat_at:stamp()});this.options.onError?.(error);
    }
   } else await this.store.status(account,{heartbeat_at:stamp()});
  }
 }
 async connect(account,failures){
  const auth=await this.store.auth(account);
  await this.store.status(account,{connection_status:'connecting',qr_data:null,qr_expires_at:null,heartbeat_at:stamp()});
  const session={account,auth,failures,closed:false,retryAt:0,stopped:false,chain:Promise.resolve()};
  const socket=this.socketFactory({auth:{creds:auth.state.creds,keys:makeCacheableSignalKeyStore(auth.state.keys,logger)},logger,browser:Browsers.macOS('Desktop'),markOnlineOnConnect:false,syncFullHistory:true,shouldSyncHistoryMessage:()=>true,shouldIgnoreJid:isGroupJid,getMessage:key=>this.store.getMessage(account,key),connectTimeoutMs:30000,defaultQueryTimeoutMs:30000,qrTimeout:60000});
  session.socket=socket;this.sockets.set(account.id,session);
  const serial=fn=>{session.chain=session.chain.then(fn).catch(error=>this.options.onError?.(error));return session.chain;};
  const capture=(message,source)=>this.task(async()=>{
   if(session.stopped || isGroupJid(message?.key?.remoteJid) || isSystemMessage(message))return;
   const sender=message.key?.participant || message.key?.remoteJid;
   if(sender?.endsWith('@lid') && !message.key?.participantAlt && !message.key?.remoteJidAlt){
    try{const pn=await socket.signalRepository?.lidMapping?.getPNForLID(sender);if(pn)await this.store.contact(account,{lid:sender,pn});}catch{}
   }
   const jid=socket.user?.id || auth.state.creds.me?.id;
   await this.spool.enqueue(account,message,source,{jid,phone:phoneFromJid(jid),name:socket.user?.name || auth.state.creds.me?.name || account.display_name || ''});
  });
  socket.ev.on('creds.update',update=>this.task(()=>serial(async()=>{Object.assign(auth.state.creds,update);await auth.save();})));
  socket.ev.on('connection.update',update=>this.task(()=>serial(async()=>{
   if(session.stopped)return;
   if(update.qr){
    await this.store.status(account,{connection_status:'qr',qr_data:await QRCode.toDataURL(update.qr,{width:360,margin:3,errorCorrectionLevel:'M'}),qr_expires_at:stamp(new Date(Date.now()+55000)),last_error:null,heartbeat_at:stamp()});
   }
   if(update.connection==='open'){
    session.failures=0;await auth.save();
    await this.store.status(account,{connection_status:'connected',qr_data:null,qr_expires_at:null,last_error:null,account_phone:phoneFromJid(socket.user?.id || auth.state.creds.me?.id),account_jid:text(socket.user?.id||'',191),display_name:text(socket.user?.name || auth.state.creds.me?.name),connected_at:stamp(),heartbeat_at:stamp()});
   }
   if(update.connection==='close'){
    const reason=update.lastDisconnect?.error?.output?.statusCode;
    session.closed=true;session.failures++;session.retryAt=Date.now()+Math.min(30000,1000*2**Math.min(session.failures,5));
    if([DisconnectReason.loggedOut,DisconnectReason.badSession,DisconnectReason.connectionReplaced,DisconnectReason.multideviceMismatch].includes(reason)){
     if(reason!==DisconnectReason.connectionReplaced)await this.store.clearAuth(account);
     await this.store.status(account,{desired_state:'stopped',connection_status:'disconnected',qr_data:null,qr_expires_at:null,last_error:'Perangkat terputus. Klik Hubungkan WhatsApp untuk menyambungkan kembali.',heartbeat_at:stamp()});
    } else await this.store.status(account,{connection_status:'connecting',qr_data:null,qr_expires_at:null,last_error:reason===DisconnectReason.restartRequired?null:'Koneksi terputus sementara. Mencoba menyambung kembali.',heartbeat_at:stamp()});
   }
  })));
  socket.ev.on('messages.upsert',event=>{for(const message of event.messages)capture(message,event.type==='notify'?'live':'history');});
  socket.ev.on('messaging-history.set',history=>this.task(async()=>{
   for(const mapping of history.lidPnMappings||[])await this.store.contact(account,mapping);
   for(const contact of history.contacts||[])await this.store.contact(account,contact);
   for(const chat of history.chats||[])if(chat.name)await this.store.contact(account,{id:chat.id,name:chat.name});
   for(const message of history.messages||[])await capture(message,'history');
  }));
  for(const event of ['contacts.upsert','contacts.update','chats.upsert','chats.update'])socket.ev.on(event,contacts=>this.task(async()=>{for(const contact of contacts)await this.store.contact(account,contact);}));
  socket.ev.on('lid-mapping.update',mapping=>this.task(()=>this.store.contact(account,mapping)));
  socket.ev.on('messages.update',updates=>{
   for(const {key,update} of updates)if(update.message){
    const hash=createHash('sha256').update(encode(update.message)).digest('hex').slice(0,16);
    capture({key:{...key,id:`${key.id}:edit:${hash}`},message:update.message,messageTimestamp:update.messageTimestamp},'live');
   }
  });
  socket.ev.on('messages.reaction',events=>{for(const {key,reaction} of events)if(reaction.key)capture({key:{...reaction.key,remoteJid:key.remoteJid},message:{reactionMessage:reaction},messageTimestamp:Number(reaction.senderTimestampMs||Date.now())/1000},'live');});
 }
 async media(){
  for(const row of await this.store.pendingMedia()){
   const account={id:row.account_id,branch_id:row.branch_id,instance_key:row.instance_key,epoch:row.epoch};
   if(isVisualAttachment(row.message_type,row.media_mime,row.media_name)){await this.store.saveMedia(account,row.id,null,'not_stored');continue;}
   if(row.media_bytes>this.options.maxMediaBytes){await this.store.saveMedia(account,row.id,null,'too_large');continue;}
   try{
    const raw=await this.store.raw(row.id),content=normalizeMessageContent(raw?.message),value=content?.[getContentType(content)];
    if(value?.url){const url=new URL(value.url);if(url.protocol!=='https:' || !/(^|\.)whatsapp\.(net|com)$/.test(url.hostname))throw new Error('Unexpected media origin');}
    const session=this.sockets.get(account.id);
    const stream=await this.download(raw,'stream',{options:{timeout:15000}},{logger,reuploadRequest:session?.socket.updateMediaMessage});
    const chunks=[];let size=0,tooLarge=false;
    for await(const chunk of stream){size+=chunk.length;if(size>this.options.maxMediaBytes){tooLarge=true;stream.destroy?.();break;}chunks.push(chunk);}
    await this.store.saveMedia(account,row.id,tooLarge?null:Buffer.concat(chunks),tooLarge?'too_large':'saved');
   }catch{await this.store.failedMedia(account,row.id);}
  }
 }
 async stop(session){session.stopped=true;session.socket.ev.removeAllListeners?.();session.socket.end(new Error('Local connection stopped'));await session.chain;}
 async close(){this.closing=true;for(const session of this.sockets.values())await this.stop(session);await Promise.allSettled([...this.pending]);}
}
