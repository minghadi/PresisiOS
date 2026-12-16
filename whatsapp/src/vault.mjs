import {randomBytes,createCipheriv,createDecipheriv} from 'node:crypto';
import {mkdir,readFile,writeFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {spawnSync} from 'node:child_process';
import {root} from './config.mjs';
export class Vault {
 constructor(key){if(key.length!==32)throw new Error('Invalid WhatsApp storage key');this.key=key;}
 seal(bytes,context){const iv=randomBytes(12),cipher=createCipheriv('aes-256-gcm',this.key,iv);cipher.setAAD(Buffer.from(context));const data=Buffer.concat([cipher.update(bytes),cipher.final()]);return Buffer.concat([iv,cipher.getAuthTag(),data]);}
 open(bytes,context){const value=Buffer.from(bytes),decipher=createDecipheriv('aes-256-gcm',this.key,value.subarray(0,12));decipher.setAAD(Buffer.from(context));decipher.setAuthTag(value.subarray(12,28));return Buffer.concat([decipher.update(value.subarray(28)),decipher.final()]);}
}
function protect(action,data){
 const result=spawnSync('powershell.exe',['-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',resolve(root,'backend/bin/whatsapp-vault.ps1')],{input:JSON.stringify({action,data:data.toString('base64')}),encoding:'utf8',windowsHide:true,maxBuffer:1048576});
 if(result.status!==0)throw new Error('WhatsApp DPAPI storage unavailable');
 return Buffer.from(result.stdout.trim(),'base64');
}
export async function loadVault(directory){
 await mkdir(directory,{recursive:true,mode:0o700});
 const windows=process.platform==='win32',file=resolve(directory,windows?'master-key.dpapi':'master-key.bin');
 let stored;
 try{stored=await readFile(file);}catch(error){
  if(error.code!=='ENOENT')throw error;
  const key=randomBytes(32),protectedKey=windows?protect('protect',key):key;
  try{await writeFile(file,protectedKey,{flag:'wx',mode:0o600});stored=protectedKey;}
  catch(e){if(e.code!=='EEXIST')throw e;stored=await readFile(file);}
 }
 return new Vault(windows?protect('unprotect',stored):stored);
}
