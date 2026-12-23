import {test,before,after} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtemp,readFile,readdir,writeFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {randomBytes,createHash} from 'node:crypto';
import {EventEmitter} from 'node:events';
import {Readable} from 'node:stream';
import {configuration,root} from '../src/config.mjs';
import {Vault,loadVault} from '../src/vault.mjs';
import {Store} from '../src/store.mjs';
import {Spool} from '../src/spool.mjs';
import {Engine} from '../src/engine.mjs';
import {encode,decode,normalize} from '../src/normalize.mjs';
const url=process.env.KAMALAYA_TEST_DATABASE_URL;
if(!url){test('MySQL storage integration (set isolated KAMALAYA_TEST_DATABASE_URL)',{skip:true},()=>{});}else{
 const config=configuration({...process.env,APP_ENV:'test',DATABASE_URL:url});
 let store,spool,account,other,dir,engine;
 const errors=[];
 const msg=(id,content={conversation:'Pesan customer'},key={})=>({key:{id,remoteJid:'628123456789@s.whatsapp.net',fromMe:false,...key},message:content,pushName:'Sari',messageTimestamp:1795665600});
 before(async()=>{
  execFileSync('php',['-r',`require 'vendor/autoload.php'; $db=new App\\Database(); if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use empty isolated database'); $db->run("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B')"); $db->run("INSERT INTO users(id,name,email,password,role) VALUES(1,'Owner','owner@example.test','!fixture','owner')");`],{cwd:resolve(root,'backend'),env:{...process.env,APP_ENV:'test',DATABASE_URL:url},stdio:'pipe'});
  dir=await mkdtemp(resolve(root,'backend/var/wa-storage-tests-'));const vault=await loadVault(dir);store=new Store(config.database,vault);spool=new Spool(dir,vault);await spool.ready();
  for(const [id,branch] of [[1,1],[2,2]])await store.rows("INSERT INTO whatsapp_accounts(id,branch_id,instance_key,desired_state,connection_status,updated_at) VALUES(?,?,?,'running','connecting','2026-11-26T11:00:00')",[id,branch,randomBytes(24).toString('hex')]);
  [account,other]=await store.accounts();
 });
 after(async()=>{if(engine)await engine.close();if(store)await store.close();});
 test('Windows-protected master key and auth records survive reload without plaintext',async()=>{
  const sealed=store.vault.seal(Buffer.from('persisted-secret'),'test');assert.deepEqual((await loadVault(dir)).open(sealed,'test'),Buffer.from('persisted-secret'));
  const auth=await store.auth(account);await auth.save();await auth.state.keys.set({session:{abc:{bytes:Buffer.from([0,255,1])}}});
  const rows=await store.rows('SELECT value_data FROM whatsapp_auth WHERE account_id=1');assert.ok(rows.length>=2);assert.ok(rows.every(r=>!r.value_data.includes(Buffer.from('noiseKey'))));
  const again=await store.auth(account);assert.deepEqual((await again.state.keys.get('session',['abc'])).abc.bytes,Buffer.from([0,255,1]));
  const ids=[];for await(const id of again.state.keys.listIds('session'))ids.push(id);assert.deepEqual(ids,['abc']);
  await again.state.keys.set({session:{abc:null}});assert.equal((await again.state.keys.get('session',['abc'])).abc,null);
 });
 test('durable encrypted spool persists incoming messages exactly once',async()=>{
  await spool.enqueue(account,msg('spooled-private-text',{conversation:'DO-NOT-EXPOSE-SPOOL-TEXT'}),'live','628999999999');
  const files=await readdir(spool.directory);assert.equal(files.length,1);assert.ok(!(await readFile(resolve(spool.directory,files[0]))).includes(Buffer.from('DO-NOT-EXPOSE-SPOOL-TEXT')));
  await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);
  await spool.enqueue(account,msg('spooled-private-text',{conversation:'DO-NOT-EXPOSE-SPOOL-TEXT'}),'live','628999999999');await spool.drain(store);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key='spooled-private-text'"))[0].n,1);
  assert.equal((await store.getMessage(account,{id:'spooled-private-text',remoteJid:'628123456789@s.whatsapp.net'})).conversation,'DO-NOT-EXPOSE-SPOOL-TEXT');
 });
 test('spool retains a full payload when a later placeholder has the same message key',async()=>{
  const full=msg('spooled-placeholder',{conversation:'Pesan utuh tersimpan'}),stub=msg('spooled-placeholder');delete stub.message;stub.messageStubType=2;
  await spool.enqueue(account,full,'live','628999999999');await spool.enqueue(account,stub,'history','628999999999');
  assert.equal((await readdir(spool.directory)).length,1);await spool.drain(store);
  const rows=await store.rows("SELECT body FROM whatsapp_messages WHERE message_key='spooled-placeholder'");assert.equal(rows.length,1);assert.equal(rows[0].body,'Pesan utuh tersimpan');
 });
 test('group messages never enter the spool or SQL, including replay of an old queued group message',async()=>{
  const group=msg('ignored-group',{imageMessage:{caption:'Group media'}},{remoteJid:'120000@g.us',participant:'628123456789@s.whatsapp.net'});
  await spool.enqueue(account,group,'live','628999999999');assert.equal((await readdir(spool.directory)).length,0);
  assert.equal(await store.ingest(account,group,'history'),null);
  const name=`${account.id}-${account.instance_key}-${'a'.repeat(64)}.bin`;
  await writeFile(resolve(spool.directory,name),store.vault.seal(encode({account,message:group,source:'history',recipient:'628999999999'}),name));
  await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE chat_jid='120000@g.us'"))[0].n,0);
  await store.contact(account,{id:'120000@g.us',name:'Group name'});assert.equal(await store.lookup(account,'120000@g.us'),null);
  // Legacy rows may exist from before group exclusion; their media must not be fetched.
  await store.rows("INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,chat_kind,message_type,body,sent_at,received_at,source,media_status) VALUES(1,1,'120000@g.us','legacy-group','628123456789@s.whatsapp.net','group','imageMessage','Legacy group','2026-11-26T11:00:00','2026-11-26T11:00:00','live','pending')");
  assert.deepEqual(await store.pendingMedia(),[]);assert.equal(await store.getMessage(account,group.key),undefined);
 });
 test('outgoing spool is durable and separate from an incoming message with the same key',async()=>{
  const incoming=msg('direction-shared',{conversation:'Pertanyaan'}),outgoing=msg('direction-shared',{conversation:'Balasan'},{fromMe:true}),identity={phone:'628999999999',name:'Kamalaya'};
  await spool.enqueue(account,incoming,'live',identity);await spool.enqueue(account,outgoing,'live',identity);await spool.drain(store);
  await spool.enqueue(account,outgoing,'history',identity);await spool.drain(store);
  const rows=await store.rows("SELECT direction,sender_phone,recipient_phone,body FROM whatsapp_messages WHERE message_key='direction-shared' ORDER BY direction");assert.equal(rows.length,2);
  assert.deepEqual(rows[0],{direction:'incoming',sender_phone:'628123456789',recipient_phone:identity.phone,body:'Pertanyaan'});assert.deepEqual(rows[1],{direction:'outgoing',sender_phone:identity.phone,recipient_phone:'628123456789',body:'Balasan'});
  assert.equal((await store.getMessage(account,outgoing.key)).conversation,'Balasan');assert.equal((await store.getMessage(account,incoming.key)).conversation,'Pertanyaan');
 });
 test('outgoing LID mapping resolves the recipient within this account and deduplicates PN history',async()=>{
  const self={phone:'628999999999',name:'Kamalaya'},key={fromMe:true,remoteJid:'888@lid'};
  const id=await store.ingest(account,msg('out-lid',{conversation:'Ke customer'},key),'live',self);
  await store.ingest(other,msg('out-lid-other',{conversation:'Cabang lain'},key),'live',self);
  await store.contact(account,{lid:'888@lid',pn:'628123456789@s.whatsapp.net'});
  const rows=await store.rows("SELECT account_id,sender_phone,recipient_phone FROM whatsapp_messages WHERE chat_jid='888@lid' ORDER BY account_id");assert.equal(rows[0].recipient_phone,'628123456789');assert.equal(rows[0].sender_phone,self.phone);assert.equal(rows[1].recipient_phone,'');
  assert.equal(await store.ingest(account,msg('out-lid',{conversation:'Ke customer'},{fromMe:true,remoteJid:'628123456789@s.whatsapp.net',remoteJidAlt:'888@lid'}),'history',self),id);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key='out-lid'"))[0].n,1);
 });
 test('LID mapping backfills only this account; late customer matches use correct phone',async()=>{
  await store.ingest(account,msg('lid-1',{conversation:'Dari LID'},{remoteJid:'555@lid'}));await store.ingest(other,msg('lid-2',{conversation:'Cabang B'},{remoteJid:'555@lid'}));
  await store.contact(account,{lid:'555@lid',pn:'628123456789@s.whatsapp.net',name:'Sari'});
  const rows=await store.rows("SELECT account_id,sender_phone FROM whatsapp_messages WHERE sender_jid='555@lid' ORDER BY account_id");assert.equal(rows[0].sender_phone,'628123456789');assert.equal(rows[1].sender_phone,'');
 });
 test('verified PN aliases deduplicate full messages and upgrade legacy placeholders',async()=>{
  const key={remoteJid:'777@lid'};
  const stub=msg('alias-upgrade',undefined,key);delete stub.message;stub.messageStubType=2;
  assert.equal(await store.ingest(account,stub),null);
  const legacy=await store.rows("INSERT INTO whatsapp_messages(account_id,branch_id,chat_jid,message_key,sender_jid,chat_kind,message_type,body,sent_at,received_at,source) VALUES(1,1,'777@lid','alias-upgrade','777@lid','personal','stub','Legacy stub','2026-11-26T11:00:00','2026-11-26T11:00:00','live')");
  const id=legacy.insertId;
  assert.equal((await store.rows('SELECT message_type FROM whatsapp_messages WHERE id=?',[id]))[0].message_type,'stub');
  const full=msg('alias-upgrade',{conversation:'Isi pesan lengkap'},{remoteJid:'628123456789@s.whatsapp.net',remoteJidAlt:'777@lid'});
  assert.equal(await store.ingest(account,full,'history'),id);
  const rows=await store.rows("SELECT * FROM whatsapp_messages WHERE message_key='alias-upgrade'");
  assert.equal(rows.length,1);assert.equal(rows[0].sender_phone,'628123456789');assert.equal(rows[0].body,'Isi pesan lengkap');
  assert.equal((await store.raw(id)).message.conversation,'Isi pesan lengkap');
  assert.equal(await store.ingest(account,msg('alias-upgrade',{conversation:'Isi pesan lengkap'},key)),id);
 });
 test('fake Baileys socket exercises QR, credentials, connection, incoming batches and history',async()=>{
  let socket,socketOptions;
  engine=new Engine(store,spool,{maxMediaBytes:2*1048576,onError:e=>errors.push(e),socketFactory:options=>{socketOptions=options;return socket={ev:new EventEmitter(),user:{id:'628999999999:1@s.whatsapp.net',name:'Kamalaya'},end(){},async logout(){}};}});
  await engine.reconcile(await store.accounts());
  // The last created fake socket belongs to branch B; use the session for branch A.
  socket=engine.sockets.get(1).socket;
  assert.equal(socketOptions.shouldIgnoreJid('120000@g.us'),true);assert.equal(socketOptions.shouldIgnoreJid('628123456789@s.whatsapp.net'),false);
  socket.ev.emit('connection.update',{qr:'test-qr-not-a-live-session'});await Promise.allSettled([...engine.pending]);
  let row=(await store.rows('SELECT * FROM whatsapp_accounts WHERE id=1'))[0];assert.equal(row.connection_status,'qr');assert.ok(row.qr_data.startsWith('data:image/png;base64,'));
  socket.ev.emit('creds.update',{me:{id:'628999999999@s.whatsapp.net'}});socket.ev.emit('connection.update',{connection:'open'});await Promise.allSettled([...engine.pending]);
  row=(await store.rows('SELECT * FROM whatsapp_accounts WHERE id=1'))[0];assert.equal(row.connection_status,'connected');assert.equal(row.qr_data,null);assert.equal(row.account_phone,'628999999999');
  const group=msg('group-live',{conversation:'Ignored group'},{remoteJid:'120000@g.us',participant:'628123456789@s.whatsapp.net'});
  socket.ev.emit('messages.upsert',{type:'notify',messages:[msg('batch-1'),group,msg('batch-2'),msg('outbound',{conversation:'Outgoing'},{fromMe:true})]});
  socket.ev.emit('messages.update',[{key:group.key,update:{message:{conversation:'Edited group'}}}]);
  socket.ev.emit('messages.update',[{key:msg('outbound',{}, {fromMe:true}).key,update:{message:{conversation:'Edited outgoing'}}}]);
  socket.ev.emit('messages.reaction',[{key:group.key,reaction:{key:{...group.key,id:'group-reaction'},text:'👍'}}]);
  socket.ev.emit('messages.reaction',[{key:msg('batch-1').key,reaction:{key:msg('out-reaction',{}, {fromMe:true}).key,text:'👍'}}]);
  socket.ev.emit('messaging-history.set',{contacts:[],chats:[{id:'120000@g.us',name:'Ignored group'}],messages:[msg('history-1'),msg('out-history',{conversation:'Balasan lama'},{fromMe:true}),{...group,key:{...group.key,id:'group-history',fromMe:true}}]});await Promise.allSettled([...engine.pending]);await spool.drain(store);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key IN ('batch-1','batch-2','history-1')"))[0].n,3);assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key='outbound' AND direction='outgoing'"))[0].n,1);assert.deepEqual(errors,[]);
  const outbound=(await store.rows("SELECT sender_phone,recipient_phone,sender_name FROM whatsapp_messages WHERE message_key='outbound'"))[0];assert.deepEqual(outbound,{sender_phone:'628999999999',recipient_phone:'628123456789',sender_name:'Kamalaya'});
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE direction='outgoing' AND (message_key='out-history' OR message_key='out-reaction' OR message_key LIKE 'outbound:edit:%')"))[0].n,3);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key LIKE 'group-%'"))[0].n,0);assert.equal(await store.lookup(account,'120000@g.us'),null);
 });
 test('media larger than MySQL packet is chunked; oversized or unavailable media keeps message',async()=>{
  const content={documentMessage:{caption:'Lampiran',fileName:'test.pdf',mimetype:'application/pdf',fileLength:1300000,url:'https://mmg.whatsapp.net/example'}};
  const id=await store.ingest(account,msg('large-media',content)),out=await store.ingest(account,msg('out-media',content,{fromMe:true}),'live','628999999999');const bytes=randomBytes(1300000);
  engine.download=async()=>Readable.from([bytes.subarray(0,600000),bytes.subarray(600000)]);await engine.media();
  const rows=await store.rows("SELECT chunk_data FROM whatsapp_message_parts WHERE message_id=? AND kind='media' ORDER BY part",[id]);assert.ok(rows.length>20);assert.deepEqual(Buffer.concat(rows.map(r=>r.chunk_data)),bytes);
  const sent=await store.rows("SELECT chunk_data FROM whatsapp_message_parts WHERE message_id=? AND kind='media' ORDER BY part",[out]);assert.deepEqual(Buffer.concat(sent.map(r=>r.chunk_data)),bytes);
  const saved=(await store.rows('SELECT media_status,media_sha256 FROM whatsapp_messages WHERE id=?',[id]))[0];assert.equal(saved.media_status,'saved');assert.equal(saved.media_sha256,createHash('sha256').update(bytes).digest('hex'));
  const big=await store.ingest(account,msg('oversized',{documentMessage:{fileName:'besar.pdf',mimetype:'application/pdf',fileLength:3000000,caption:'Besar'}}));await engine.media();assert.equal((await store.rows('SELECT media_status FROM whatsapp_messages WHERE id=?',[big]))[0].media_status,'too_large');
  const bad=await store.ingest(account,msg('bad-origin',{audioMessage:{url:'http://127.0.0.1/private',mimetype:'audio/ogg'}}));for(let i=0;i<3;i++)await engine.media();assert.equal((await store.rows('SELECT media_status FROM whatsapp_messages WHERE id=?',[bad]))[0].media_status,'unavailable');
 });
 test('visual files are not downloaded or stored in media/raw parts, including old queued files',async()=>{
  const image=msg('omit-image',{imageMessage:{caption:'Caption tetap tercatat',mimetype:'image/jpeg',jpegThumbnail:Buffer.from('PRIVATE_IMAGE'),mediaKey:Buffer.from('PRIVATE_KEY'),url:'https://mmg.whatsapp.net/image'}});
  await spool.enqueue(account,image,'live','628999999999');const [file]=await readdir(spool.directory);const queued=decode(store.vault.open(await readFile(resolve(spool.directory,file)),file));assert.equal(queued.message.message.imageMessage.jpegThumbnail,undefined);await spool.drain(store);
  const id=(await store.rows("SELECT id,body,media_status FROM whatsapp_messages WHERE message_key='omit-image'"))[0];assert.equal(id.body,'Caption tetap tercatat');assert.equal(id.media_status,'not_stored');assert.equal((await store.raw(id.id)).message.imageMessage.mediaKey,undefined);
  const video=msg('omit-video',{videoMessage:{caption:'Video keluar',mimetype:'video/mp4',jpegThumbnail:Buffer.from('PRIVATE_VIDEO'),streamingSidecar:Buffer.from('VIDEO_DATA')}},{fromMe:true});
  const oldName=`${account.id}-${account.instance_key}-${'b'.repeat(64)}.bin`;await writeFile(resolve(spool.directory,oldName),store.vault.seal(encode({account,message:video,source:'history',recipient:'628999999999'}),oldName));await spool.drain(store);
  const sent=(await store.rows("SELECT id,direction,recipient_phone,media_status FROM whatsapp_messages WHERE message_key='omit-video'"))[0];assert.equal(sent.direction,'outgoing');assert.equal(sent.recipient_phone,'628123456789');assert.equal(sent.media_status,'not_stored');assert.equal((await store.raw(sent.id)).message.videoMessage.streamingSidecar,undefined);
  const doc=await store.ingest(account,msg('omit-document-video',{documentMessage:{fileName:'film.MP4',mimetype:'application/octet-stream',caption:'Video sebagai dokumen'}}));
  await store.rows("UPDATE whatsapp_messages SET media_status='pending' WHERE id IN (?,?,?)",[id.id,sent.id,doc]);let downloads=0;engine.download=async()=>{downloads++;throw new Error('Visual file must not be downloaded');};await engine.media();assert.equal(downloads,0);
  await store.saveMedia(account,id.id,Buffer.from('SHOULD_NOT_BE_STORED'));assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_message_parts WHERE kind='media' AND message_id IN (?,?,?)",[id.id,sent.id,doc]))[0].n,0);
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE id IN (?,?,?) AND media_status='not_stored'",[id.id,sent.id,doc]))[0].n,3);
 });
 test('protocol and stub payloads never enter SQL or spool, including legacy queued jobs',async()=>{
  for(const fromMe of [false,true])for(const source of ['live','history'])for(const content of [null,{protocolMessage:{type:0}}]){
   const value=msg(`system-${fromMe}-${source}-${!!content}`,content,{fromMe});if(!content)delete value.message;
   await spool.enqueue(account,value,source,'628999999999');assert.equal((await readdir(spool.directory)).length,0);
   assert.equal(await store.ingest(account,value,source),null);
   const name=`${account.id}-${account.instance_key}-${createHash('sha256').update(encode(value)).digest('hex')}.bin`;
   await writeFile(resolve(spool.directory,name),store.vault.seal(encode({account,message:value,source}),name));
   await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);
  }
  assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_type IN ('protocolMessage','stub')"))[0].n,0);
 });
 test('Owner removal erases payloads and rejects replay without suppressing other messages or branches',async()=>{
  for(const fromMe of [false,true]){
   const value=msg(`removed-${fromMe}`,{documentMessage:{mimetype:'application/pdf',fileName:'private.pdf',caption:'Private content'}},{fromMe,remoteJid:'7777@lid',remoteJidAlt:'628155556666@s.whatsapp.net'});
   const id=await store.ingest(account,value);await store.saveMedia(account,id,Buffer.from('private attachment'));
   execFileSync('php',['-r',`require 'vendor/autoload.php';$db=new App\\Database();$ops=new App\\Operations($db,new App\\Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$db->begin();try{(new App\\WhatsAppService($db,$ops))->dispatch(Symfony\\Component\\HttpFoundation\\Request::create('/api/whatsapp/messages/'.$argv[1].'/remove','POST'),'whatsapp/messages/'.$argv[1].'/remove',['branch_id'=>1,'confirmation'=>'HAPUS']);$db->finish(true);}catch(Throwable $e){$db->finish(false);throw $e;}`,String(id)],{cwd:resolve(root,'backend'),env:{...process.env,APP_ENV:'test',DATABASE_URL:url},stdio:'pipe'});
   const [removed]=await store.rows('SELECT body,deleted_at,media_name FROM whatsapp_messages WHERE id=?',[id]);assert.equal(removed.body,'');assert.ok(removed.deleted_at);assert.equal(removed.media_name,null);
   assert.equal((await store.rows('SELECT count(*) n FROM whatsapp_message_parts WHERE message_id=?',[id]))[0].n,0);
   for(const source of ['live','history'])assert.equal(await store.ingest(account,value,source),null);
   const alias={...value,key:{...value.key,remoteJid:'628155556666@s.whatsapp.net',remoteJidAlt:'7777@lid'}};assert.equal(await store.ingest(account,alias,'history'),null);
   await spool.enqueue(account,value,'history','628999999999');await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);
   await store.saveMedia(account,id,Buffer.from('late attachment'));await store.failedMedia(account,id);assert.equal((await store.rows('SELECT count(*) n FROM whatsapp_message_parts WHERE message_id=?',[id]))[0].n,0);assert.equal((await store.rows('SELECT media_status FROM whatsapp_messages WHERE id=?',[id]))[0].media_status,'none');
   assert.equal(await store.getMessage(account,value.key),undefined);assert.ok(!(await store.pendingMedia()).some(row=>row.id===id));
   assert.equal(typeof await store.ingest(other,value,'history'),'number');assert.equal(typeof await store.ingest(account,msg(`after-removal-${fromMe}`)),'number');
  }
 });
 test('cleared archives reject old history/live/spool while keeping newer messages and other branches',async()=>{
  const base=msg('clear-base'),cutoff=(await normalize(base)).sent_at;await store.rows('UPDATE whatsapp_accounts SET messages_cleared_at=? WHERE id=1',[cutoff]);
  for(const fromMe of [false,true])for(const source of ['live','history'])assert.equal(await store.ingest(account,msg('clear-old-'+source+'-'+fromMe,{conversation:'Old'},{fromMe}),source,'628999999999'),null);
  const unknown=msg('clear-unknown');delete unknown.messageTimestamp;assert.equal(await store.ingest(account,unknown,'history'),null);
  await spool.enqueue(account,msg('clear-spooled-old'),'history','628999999999');await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key LIKE 'clear-old-%' OR message_key='clear-spooled-old'"))[0].n,0);
  for(const fromMe of [false,true]){const fresh=msg('clear-fresh-'+fromMe,{conversation:'New'},{fromMe});fresh.messageTimestamp=base.messageTimestamp+60;assert.equal(typeof await store.ingest(account,fresh,'history','628999999999'),'number');}
  assert.equal(typeof await store.ingest(other,msg('clear-other-branch'),'history'),'number');
  await store.rows('UPDATE whatsapp_accounts SET messages_cleared_at=NULL WHERE id=1');
 });
 test('pause/epoch prevents stale auth writes, but already received spool messages are preserved',async()=>{
  const old=await store.auth(account);await store.rows("UPDATE whatsapp_accounts SET desired_state='stopped',epoch=epoch+1 WHERE id=1");await old.state.keys.set({session:{stale:{private:'should not persist'}}});assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_auth WHERE category='session' AND key_id='stale'"))[0].n,0);
  await spool.enqueue(account,msg('pending-before-pause'),'live','628999999999');await spool.drain(store);assert.equal((await store.rows("SELECT count(*) n FROM whatsapp_messages WHERE message_key='pending-before-pause'"))[0].n,1);
  await engine.reconcile(await store.accounts());assert.equal(engine.sockets.has(1),false);
 });
 test('logout clears session keys and QR while retaining message history',async()=>{
  await store.rows("UPDATE whatsapp_accounts SET desired_state='logout' WHERE id=1");const before=(await store.rows('SELECT count(*) n FROM whatsapp_messages WHERE account_id=1'))[0].n;
  await engine.reconcile(await store.accounts());assert.equal((await store.rows('SELECT count(*) n FROM whatsapp_auth WHERE account_id=1'))[0].n,0);assert.equal((await store.rows('SELECT count(*) n FROM whatsapp_messages WHERE account_id=1'))[0].n,before);
 });
 test('reused account ID closes the old socket before opening the replacement instance',async()=>{
  const previous=engine.sockets.get(2);let loggedOut=false;previous.socket.logout=async()=>{loggedOut=true;};
  const instance=randomBytes(24).toString('hex');await store.rows('UPDATE whatsapp_accounts SET instance_key=? WHERE id=2',[instance]);
  await engine.reconcile(await store.accounts());assert.equal(loggedOut,true);assert.equal(previous.stopped,true);assert.equal(engine.sockets.get(2).account.instance_key,instance);assert.notEqual(engine.sockets.get(2),previous);
 });
 test('deleted account cannot be resurrected by delayed events or durable spool replay',async()=>{
  await spool.enqueue(account,msg('after-delete'),'live','628999999999');
  await store.rows('DELETE FROM whatsapp_message_parts WHERE message_id IN (SELECT id FROM whatsapp_messages WHERE account_id=1)');await store.rows('DELETE FROM whatsapp_messages WHERE account_id=1');await store.rows('DELETE FROM whatsapp_contacts WHERE account_id=1');await store.rows('DELETE FROM whatsapp_accounts WHERE id=1');
  await spool.drain(store);assert.equal((await readdir(spool.directory)).length,0);assert.equal((await store.rows('SELECT count(*) n FROM whatsapp_messages WHERE account_id=1'))[0].n,0);assert.equal(await store.status(account,{connection_status:'connected'}),null);
 });
}
