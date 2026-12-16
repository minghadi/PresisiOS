import {readFileSync,existsSync} from 'node:fs';
import {resolve,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {parseEnv} from 'node:util';
export const root=resolve(dirname(fileURLToPath(import.meta.url)),'../..');
export function configuration(env=process.env){
 const local=resolve(root,'backend/.env.local');
 const values={...(env.APP_ENV!=='test' && existsSync(local)?parseEnv(readFileSync(local,'utf8')):{}),...env};
 const url=new URL(values.DATABASE_URL || 'invalid:');
 if(url.protocol!=='mysql:')throw new Error('WhatsApp worker requires MySQL/MariaDB');
 const database=decodeURIComponent(url.pathname.slice(1));
 if(values.APP_ENV==='test' && (!['localhost','127.0.0.1','[::1]'].includes(url.hostname) || !/^test_presisios_[a-z0-9_]+$/.test(database)))throw new Error('WhatsApp tests require an isolated loopback database');
 return {database:{host:url.hostname,port:Number(url.port||3306),user:decodeURIComponent(url.username),password:decodeURIComponent(url.password),database,charset:'utf8mb4',connectionLimit:4,supportBigNumbers:true,bigNumberStrings:false},directory:resolve(values.WHATSAPP_DATA_DIR||resolve(root,'backend/var/whatsapp')),maxMediaBytes:Math.min(100,Math.max(1,Number(values.WHATSAPP_MAX_MEDIA_MB)||25))*1048576};
}
