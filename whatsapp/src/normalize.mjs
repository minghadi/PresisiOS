import {normalizeMessageContent,getContentType,BufferJSON} from '@whiskeysockets/baileys';
import {isVisualAttachment} from './media-policy.mjs';
export const encode=value=>Buffer.from(JSON.stringify(value,(key,v)=>typeof v==='bigint'?v.toString():BufferJSON.replacer(key,v)));
export const decode=bytes=>JSON.parse(Buffer.from(bytes).toString(),BufferJSON.reviver);
export function archiveEnvelope(message){
 const allowed=new Set(['caption','mimetype','fileName','fileLength','width','height','seconds','gifPlayback','viewOnce','isAnimated','contextInfo']);
 function clean(value){
  if(!value || typeof value!=='object')return value;
  if(Buffer.isBuffer(value) || value instanceof Uint8Array)return Buffer.from(value);
  if(value instanceof Date)return new Date(value);
  // Protobuf Long values lose their numeric methods when copied as plain objects.
  if(typeof value.toNumber==='function' && Number.isInteger(value.low) && Number.isInteger(value.high))return value.toString();
  if(Array.isArray(value))return value.map(clean);
  const result={};
  for(const [key,item] of Object.entries(value)){
   if(/thumbnail/i.test(key))continue;
   if(item && typeof item==='object' && isVisualAttachment(key,item.mimetype,item.fileName)){
    result[key]=clean(Object.fromEntries(Object.entries(item).filter(([field])=>allowed.has(field))));
   } else result[key]=clean(item);
  }
  return result;
 }
 return clean(message);
}
export function stamp(date=new Date()){
 return new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).format(date).replace(' ','T');
}
export function phoneFromJid(jid){
 const match=String(jid||'').match(/^(\d+)(?::\d+)?@(s\.whatsapp\.net|c\.us)$/);
 if(!match)return '';
 let phone=match[1];if(phone.startsWith('00'))phone=phone.slice(2);if(phone.startsWith('0'))phone='62'+phone.slice(1);
 return phone.length>=5 && phone.length<=15?phone:'';
}
export const text=(value,max=255)=>Array.from(String(value||'')).slice(0,max).join('');
export const isGroupJid=jid=>String(jid||'').endsWith('@g.us');
export function isSystemMessage(message){
 const type=getContentType(normalizeMessageContent(message?.message)||{}) || 'stub';
 return type==='protocolMessage' || type==='stub';
}
export async function normalize(message,source='live',lookup=async()=>null,identity={}){
 const key=message?.key;if(!key?.id || !key.remoteJid || isGroupJid(key.remoteJid) || isSystemMessage(message))return null;
 const outgoing=key.fromMe===true,self=typeof identity==='string'?{phone:identity}:identity;
 const selfPhone=self.phone || phoneFromJid(self.jid);
 const chat=String(key.remoteJid),kind=chat.endsWith('@g.us')?'group':chat.endsWith('@newsletter')?'newsletter':chat.endsWith('@broadcast')?'broadcast':'personal';
 const participantSender=!outgoing && (kind==='group' || kind==='broadcast');
 const sender=String(participantSender ? (key.participant || message.participant || chat) : chat);
 const alternate=participantSender?key.participantAlt:key.remoteJidAlt;
 const known=await lookup(sender),phone=phoneFromJid(sender)||phoneFromJid(alternate)||known?.phone||'';
 const content=normalizeMessageContent(message.message)||{};
 const type=getContentType(content)||'stub';const value=content[type];
 let body=typeof value==='string'?value:(value?.text || value?.caption || '');
 if(type==='contactMessage')body=[value?.displayName,value?.vcard].filter(Boolean).join('\n');
 if(type==='contactsArrayMessage')body=(value?.contacts||[]).map(c=>[c.displayName,c.vcard].filter(Boolean).join('\n')).join('\n\n');
 if(type==='locationMessage' || type==='liveLocationMessage')body=[value?.name,value?.address,`${value?.degreesLatitude ?? ''}, ${value?.degreesLongitude ?? ''}`].filter(Boolean).join('\n');
 if(type==='reactionMessage')body=`Reaksi: ${value?.text || '(dihapus)'}`;
 if(type==='pollCreationMessage' || type==='pollCreationMessageV3')body=[value?.name,...(value?.options||[]).map(v=>v.optionName)].filter(Boolean).join('\n');
 if(type==='buttonsResponseMessage')body=value?.selectedDisplayText || value?.selectedButtonId || '';
 if(type==='listResponseMessage')body=value?.title || value?.singleSelectReply?.selectedRowId || '';
 if(!body)body=`[${type==='stub'?'Pesan sistem / jenis belum didukung':type}]`;
 const media=['imageMessage','videoMessage','ptvMessage','audioMessage','documentMessage','stickerMessage'].includes(type);
 const mime=media?text(value?.mimetype||'application/octet-stream',160).split(';')[0].trim():null;
 const extension=({'image/jpeg':'jpg','image/png':'png','image/webp':'webp','video/mp4':'mp4','audio/ogg':'ogg','audio/mpeg':'mp3','application/pdf':'pdf'})[mime]||'bin';
 const timestamp=Number(message.messageTimestamp || 0)*1000;
 const sent=timestamp>0 && timestamp<4133980800000?new Date(timestamp):new Date();
 return {chat_jid:text(chat,191),message_key:text(key.id,128),direction:outgoing?'outgoing':'incoming',sender_jid:outgoing?'self':text(sender,191),sender_phone:outgoing?selfPhone:phone,sender_name:outgoing?text(self.name):text(message.pushName || known?.display_name),recipient_phone:outgoing?phone:selfPhone,chat_kind:kind,message_type:text(type,80),body:text(body,131072),sent_at:stamp(sent),received_at:stamp(),source:source==='history'?'history':'live',media_status:media?(isVisualAttachment(type,mime,value?.fileName)?'not_stored':'pending'):'none',media_mime:mime,media_name:media?text(value?.fileName || `whatsapp-${key.id}.${extension}`):null,media_bytes:media?Math.min(2147483647,Number(value?.fileLength||0))||null:null};
}
