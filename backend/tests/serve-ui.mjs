// Reuse an isolated test database for browser checks, without rerunning the HTTP suite.
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';

const backend = fileURLToPath(new URL('../', import.meta.url));
const parsed = new URL(process.env.DATABASE_URL || 'invalid:');
if (parsed.protocol !== 'mysql:' || !['localhost','127.0.0.1','[::1]'].includes(parsed.hostname) || !/^\/test_presisios_[a-z0-9_]+$/.test(parsed.pathname)) throw new Error('UI checks require an isolated MySQL test database on loopback.');
const env = { ...process.env, APP_ENV:'test', FRONTEND_ORIGIN:'http://localhost:14180', KAMALAYA_API_URL:'http://127.0.0.1:14182', KAMALAYA_TEST_CLOCK:'2026-11-26T11:00:00', OPENAI_API_KEY:'' };
const children = [];
async function stop(child) {
  if (child.exitCode !== null || child.signalCode !== null) return;
  const stopped = new Promise((done) => child.once('exit', done));
  child.kill(); await stopped;
}
try {
  children.push(spawn('php',['-S','127.0.0.1:14182','-t','public','public/index.php'],{cwd:backend,env,windowsHide:true,stdio:['ignore','ignore','pipe']}));
  children.push(spawn(process.execPath,['node_modules/next/dist/bin/next','start','--hostname','127.0.0.1','--port','14180'],{cwd:resolve(backend,'../frontend'),env,windowsHide:true,stdio:['ignore','ignore','pipe']}));
  for (const child of children) child.stderr.on('data',(chunk)=>process.stderr.write(chunk));
  console.log('Isolated browser fixture: http://localhost:14180. Ctrl+C stops both test servers.');
  await Promise.race([new Promise((done)=>process.once('SIGINT',done)),...children.map((child)=>new Promise((done)=>child.once('exit',done)))]);
} finally { for (const child of children) await stop(child); }
