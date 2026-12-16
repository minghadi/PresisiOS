import {writeFile,rename} from 'node:fs/promises';
import {resolve} from 'node:path';
import {createHash} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';
import {configuration} from './config.mjs';
import {loadVault} from './vault.mjs';
import {Store} from './store.mjs';
import {Spool} from './spool.mjs';
import {Engine} from './engine.mjs';
const config=configuration(),vault=await loadVault(config.directory),store=new Store(config.database,vault),spool=new Spool(config.directory,vault);
await spool.ready();
const lock=await store.pool.getConnection();
const lockName='presisios-wa-'+createHash('sha256').update(config.database.database).digest('hex').slice(0,30);
const [[result]]=await lock.execute('SELECT GET_LOCK(?,0) acquired',[lockName]);
if(Number(result.acquired)!==1){console.error('A WhatsApp worker is already running for this database.');lock.release();await store.close();process.exit(1);}
const safeError=error=>console.error('[whatsapp] Operation will retry:',/^[A-Z0-9_]+$/.test(error?.code||'')?error.code:'temporarily_unavailable');
const engine=new Engine(store,spool,{maxMediaBytes:config.maxMediaBytes,onError:safeError});
let closing=false,mediaBusy=false,mediaTask=Promise.resolve();
for(const signal of ['SIGINT','SIGTERM'])process.once(signal,()=>{closing=true;});
console.log('WhatsApp inbox worker started. No connection is opened until requested in the dashboard.');
try{
 while(!closing){
  // Keep the dedicated lock connection alive and stop if its lease is lost.
  // A server restart must not leave two workers reading the same account.
  try{
   const [[lease]]=await lock.execute('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS owned',[lockName]);
   if(Number(lease.owned)!==1)throw new Error('WhatsApp worker lock lost');
  }catch(error){safeError(error);process.exitCode=1;break;}
  try{
   await engine.reconcile(await store.accounts());await spool.drain(store);
   if(!mediaBusy){mediaBusy=true;mediaTask=engine.media().catch(safeError).finally(()=>{mediaBusy=false;});}
   const health=resolve(config.directory,'worker-health.json');await writeFile(health+'.tmp',JSON.stringify({updated_at:new Date().toISOString(),baileys:'7.2.2'}));await rename(health+'.tmp',health);
  }catch(error){safeError(error);}
  await delay(1500);
 }
}finally{
 await engine.close();await mediaTask;await spool.drain(store).catch(safeError);await lock.execute('SELECT RELEASE_LOCK(?)',[lockName]).catch(safeError);lock.release();await store.close();
}
