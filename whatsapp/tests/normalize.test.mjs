import test from 'node:test';
import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {normalize,phoneFromJid,encode,decode} from '../src/normalize.mjs';
import {Vault} from '../src/vault.mjs';
const message=(content,key={})=>({key:{id:'msg',remoteJid:'628123456789@s.whatsapp.net',fromMe:false,...key},message:content,messageTimestamp:1795665600,pushName:'Sari'});
test('PN normalization never guesses a phone from LID/group/newsletter identity',()=>{
 assert.equal(phoneFromJid('08123456789:2@s.whatsapp.net'),'628123456789');assert.equal(phoneFromJid('628123456789@lid'),'');assert.equal(phoneFromJid('120363000@g.us'),'');assert.equal(phoneFromJid('123@newsletter'),'');
});
test('text, captions, contact, location, reaction and poll payloads are retained',async()=>{
 for(const [content,body,type] of [
  [{conversation:'Halo'},'Halo','conversation'],
  [{extendedTextMessage:{text:'Reservasi'}},'Reservasi','extendedTextMessage'],
  [{imageMessage:{caption:'Foto bukti',mimetype:'image/jpeg'}},'Foto bukti','imageMessage'],
  [{documentMessage:{caption:'Dokumen',fileName:'file.pdf'}},'Dokumen','documentMessage'],
  [{contactMessage:{displayName:'Sari',vcard:'BEGIN:VCARD'}},'Sari\nBEGIN:VCARD','contactMessage'],
  [{locationMessage:{name:'Cabang',degreesLatitude:-7,degreesLongitude:112}},'Cabang\n-7, 112','locationMessage'],
  [{reactionMessage:{text:'👍'}},'Reaksi: 👍','reactionMessage'],
  [{pollCreationMessage:{name:'Jam?',options:[{optionName:'11:00'}]}},'Jam?\n11:00','pollCreationMessage'],
 ]){const value=await normalize(message(content));assert.equal(value.body,body);assert.equal(value.message_type,type);}
});
test('incoming alternate PN and unresolved LID retain the customer identity',async()=>{
 const alternate=await normalize(message({conversation:'Pribadi'},{remoteJid:'555@lid',remoteJidAlt:'628123456789@s.whatsapp.net'}));assert.equal(alternate.sender_phone,'628123456789');assert.equal(alternate.chat_kind,'personal');
 const unresolved=await normalize(message({conversation:'LID'},{remoteJid:'628123456789@lid'}));assert.equal(unresolved.sender_phone,'');
 const resolved=await normalize(message({conversation:'LID'},{remoteJid:'555@lid'}),'live',async()=>({phone:'628123456789',display_name:'Sari'}));assert.equal(resolved.sender_phone,'628123456789');
});

test('outgoing messages keep the branch as sender and customer as recipient',async()=>{
 const self={phone:'628999999999',name:'Kamalaya'};
 for(const source of ['live','history'])for(const content of [{conversation:'Balasan'},{imageMessage:{caption:'Nota',mimetype:'image/jpeg'}},{reactionMessage:{text:'👍'}}]){
  const row=await normalize(message(content,{fromMe:true,remoteJid:'555@lid',remoteJidAlt:'628123456789@s.whatsapp.net'}),source,async()=>null,self);
  assert.equal(row.direction,'outgoing');assert.equal(row.sender_phone,self.phone);assert.equal(row.sender_name,self.name);assert.equal(row.recipient_phone,'628123456789');assert.equal(row.sender_jid,'self');assert.equal(row.source,source);
 }
 const unresolved=await normalize(message({conversation:'LID'},{fromMe:true,remoteJid:'777@lid'}),'live',async()=>null,self);assert.equal(unresolved.recipient_phone,'');
 const incoming=await normalize(message({conversation:'Masuk'}),'live',async()=>null,self);assert.equal(incoming.direction,'incoming');assert.equal(incoming.recipient_phone,self.phone);
});

test('group texts, media, reactions and history are rejected before looking up the sender',async()=>{
 for(const fromMe of [false,true])for(const source of ['live','history'])for(const content of [{conversation:'Grup'},{imageMessage:{caption:'Foto grup'}},{reactionMessage:{text:'👍'}}]){
  const group=message(content,{fromMe,remoteJid:'120000@g.us',participant:'555@lid',participantAlt:'628123456789@s.whatsapp.net'});
  assert.equal(await normalize(group,source,async()=>{throw new Error('Group sender must not be looked up');}),null);
 }
});
test('ephemeral wrappers, unknown messages and binary raw envelopes round-trip',async()=>{
 const input=message({ephemeralMessage:{message:{conversation:'Sementara'}}});assert.equal((await normalize(input)).body,'Sementara');
 const opaque=message({futureProofMessage:{data:Buffer.from([0,255,7])}});assert.ok(await normalize(opaque));
 assert.deepEqual(decode(encode({bytes:Buffer.from([0,255,7])})).bytes,Buffer.from([0,255,7]));
});
test('authenticated encryption detects wrong context and tampering',()=>{
 const vault=new Vault(randomBytes(32)),plain=Buffer.from('sensitive session data'),sealed=vault.seal(plain,'account/key');assert.ok(!sealed.includes(plain));assert.deepEqual(vault.open(sealed,'account/key'),plain);assert.throws(()=>vault.open(sealed,'other/key'));sealed[30]^=1;assert.throws(()=>vault.open(sealed,'account/key'));
});
