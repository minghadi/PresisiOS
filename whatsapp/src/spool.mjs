import {mkdir,readdir,readFile,writeFile,rename,unlink} from 'node:fs/promises';
import {resolve,basename} from 'node:path';
import {createHash,randomBytes} from 'node:crypto';
import {encode,decode,isGroupJid,isSystemMessage,archiveEnvelope} from './normalize.mjs';
export class Spool {
 constructor(directory,vault){this.directory=resolve(directory,'spool');this.vault=vault;}
 async ready(){await mkdir(this.directory,{recursive:true,mode:0o700});}
 async enqueue(account,message,source,identity){
  if(!message?.key?.id || !message.key.remoteJid || isGroupJid(message.key.remoteJid) || isSystemMessage(message))return;
  message=archiveEnvelope(message);
  // Preserve a later full payload even when an undecrypted placeholder shares its key.
  const hash=createHash('sha256').update(account.instance_key).update(encode(message)).digest('hex');
  const name=`${account.id}-${account.instance_key}-${hash}.bin`,file=resolve(this.directory,name),temp=file+'.'+randomBytes(6).toString('hex')+'.tmp';
  const bytes=this.vault.seal(encode({account:{id:account.id,instance_key:account.instance_key,branch_id:account.branch_id,epoch:account.epoch},message,source,identity}),name);
  await writeFile(temp,bytes,{flag:'wx',mode:0o600});await rename(temp,file);
 }
 async drain(store){
  const names=(await readdir(this.directory)).filter(n=>/^\d+-[a-f0-9]{48}-[a-f0-9]{64}\.bin$/.test(n)).slice(0,40);
  for(const name of names){
   const file=resolve(this.directory,basename(name));
   const job=decode(this.vault.open(await readFile(file),name));
   // ingest refuses missing/replaced accounts, so a deleted branch is never recreated.
   await store.ingest(job.account,job.message,job.source,job.identity ?? job.recipient ?? '');await unlink(file);
  }
 }
}
