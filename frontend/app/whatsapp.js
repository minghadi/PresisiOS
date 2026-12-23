"use client";

import {useEffect,useState} from "react";
import {Icon} from "./icons";
const when=value=>value ? new Intl.DateTimeFormat('id-ID',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Jakarta'}).format(new Date(`${value}+07:00`))+' WIB' : '—';
const kinds={personal:'Pribadi',broadcast:'Status / broadcast',newsletter:'Channel'};
const types={conversation:'Teks',extendedTextMessage:'Teks',imageMessage:'Foto',videoMessage:'Video',ptvMessage:'Video',audioMessage:'Audio',documentMessage:'Dokumen',stickerMessage:'Stiker',contactMessage:'Kontak',contactsArrayMessage:'Kontak',locationMessage:'Lokasi',liveLocationMessage:'Lokasi langsung',reactionMessage:'Reaksi',pollCreationMessage:'Polling',pollCreationMessageV3:'Polling',stub:'Pesan sistem'};
const statuses={disconnected:'Belum terhubung',paused:'Dijeda',connecting:'Menghubungkan…',qr:'Menunggu scan QR',connected:'Terhubung',disconnecting:'Memutuskan perangkat…',error:'Perlu diperiksa'};

export default function WhatsApp({api,branch,branchName,canRead,canManage,onCustomer}){
 const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[revision,setRevision]=useState(0),[archiveRevision,setArchiveRevision]=useState(0);
 useEffect(()=>{setData(null);setError('');},[branch]);
 useEffect(()=>{
  const controller=new AbortController();
  async function load(){try{const result=await api(`whatsapp?branch=${branch}`,undefined,controller.signal);if(!controller.signal.aborted){setData(result);setError('');}}catch(e){if(e.name!=='AbortError')setError(e.message);}}
  load();const timer=setInterval(()=>{if(!document.hidden)load();},3000);
  return()=>{controller.abort();clearInterval(timer);};
 },[api,branch,revision]);
 async function command(action){
  if(busy || !data)return;setBusy(true);setError('');
  try{setData(await api('whatsapp',{branch_id:branch,action,version:data.account?.version || 0}));}
  catch(e){setError(e.message);setRevision(v=>v+1);}finally{setBusy(false);}
 }
 const account=data?.account,manage=canManage && data?.can_manage;
 return <div className="stack">
  <div className="wa-intro"><div><span className="eyebrow">CUSTOMER CONVERSATIONS</span><h2>WhatsApp {branchName}</h2><p>Pesan masuk dan keluar tersimpan dan tersambung dengan customer di cabang ini.</p></div><Icon name="message"/></div>
  <div className="wa-layout">
   <section className="panel wa-connection"><div className="panel-head"><div><h2>Koneksi WhatsApp</h2><small>Satu akun untuk {branchName}</small></div><span className={`badge ${data?.worker_online && account?.connection_status==='connected'?'green':'amber'}`}>{statuses[account?.connection_status] || 'Belum terhubung'}</span></div>
    <div className="panel-body form-stack">
     {error && <p className="form-error" role="alert">{error}</p>}
     {!data && !error && <p role="status">Memeriksa koneksi…</p>}
     {data && !data.supported && <p className="form-error">Koneksi WhatsApp memerlukan database MySQL/MariaDB.</p>}
     {data && !data.worker_online && <p className="hint">Layanan WhatsApp belum aktif. Jalankan ulang aplikasi untuk memproses koneksi dan pesan.</p>}
     {account?.account_phone && <div className="wa-identity"><strong>+{account.account_phone}</strong><small>{account.display_name || 'Akun WhatsApp cabang'}</small></div>}
     {account?.last_error && <p className="hint" role="status">{account.last_error}</p>}
     {manage && account?.qr_data ? <div className="wa-qr"><img src={account.qr_data} width="300" height="300" alt={`QR untuk menghubungkan WhatsApp ${branchName}`}/><strong>Scan dari WhatsApp di ponsel</strong><ol><li>Buka WhatsApp → Perangkat tertaut.</li><li>Pilih Tautkan perangkat.</li><li>Arahkan kamera ke QR ini.</li></ol><small>QR diperbarui otomatis. Berlaku sampai {when(account.qr_expires_at)}.</small></div> : manage && account?.connection_status==='qr' && <p role="status">QR sedang diperbarui. Gunakan Muat ulang QR bila belum tampil.</p>}
     {manage && data?.supported && <div className="wa-connect-actions">
      <button className="primary" disabled={busy} onClick={()=>command('connect')}>{busy?'Memproses…':account?.connection_status==='qr'?'Muat ulang QR':account?.connection_status==='connected'?'Periksa koneksi':'Hubungkan WhatsApp'}</button>
      {account && <><button disabled={busy || account.desired_state==='stopped'} onClick={()=>command('pause')}>Jeda koneksi</button><button disabled={busy || account.desired_state==='logout'} onClick={()=>command('logout')}>Putuskan perangkat</button></>}
     </div>}
     {!manage && <p className="muted">QR dan pengaturan koneksi hanya tersedia bagi pengguna dengan akses Kelola koneksi WhatsApp.</p>}
     <div className="wa-summary"><small>Pesan terakhir tersimpan</small><strong>{when(account?.last_message_at)}</strong></div>
     <p className="muted">Koneksi menyimpan pesan masuk dan keluar selama layanan berjalan. Riwayat awal mengikuti data yang tersedia dari WhatsApp. Jeda atau putuskan perangkat tidak menghapus pesan yang sudah tersimpan.</p>
     {data?.can_clear_history && <ClearWhatsAppHistory key={branch} api={api} branch={branch} branchName={branchName} version={account?.version || 0} disabled={busy} saved={(result)=>{setData(result);setArchiveRevision(v=>v+1);}}/>}
    </div>
   </section>
   {canRead?<WhatsAppMessages key={`${branch}-${archiveRevision}`} api={api} branch={branch} onCustomer={onCustomer} onRemoved={()=>setRevision(v=>v+1)}/>:<section className="panel panel-body"><p>Akses pesan WhatsApp belum diberikan untuk peran ini.</p></section>}
  </div>
 </div>;
}

function ClearWhatsAppHistory({api,branch,branchName,version,disabled,saved}){
 const [confirming,setConfirming]=useState(false),[confirmation,setConfirmation]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState(''),[success,setSuccess]=useState('');
 async function submit(event){
  event.preventDefault();if(busy || disabled || confirmation!=='HAPUS')return;
  setBusy(true);setError('');setSuccess('');
  try{
   const result=await api('whatsapp/clear-history',{branch_id:branch,version,confirmation});
   saved(result);setConfirming(false);setConfirmation('');setSuccess(`${result.deleted_messages} pesan WhatsApp di ${branchName} telah dihapus.`);
  }catch(e){setError(e.message);}finally{setBusy(false);}
 }
 return <div className="form-stack">
  {!confirming?<button className="danger" disabled={disabled} onClick={()=>{setConfirming(true);setError('');setSuccess('');}}>Hapus riwayat chat</button>:<form className="form-stack" onSubmit={submit}>
   <strong>Hapus riwayat WhatsApp · {branchName}</strong>
   <p>Seluruh pesan masuk, pesan keluar, dan lampiran tersimpan di cabang ini akan dihapus permanen. Data Customer dan koneksi WhatsApp tetap tersimpan. Riwayat lama tidak diimpor kembali; pesan baru tetap dicatat.</p>
   <label>Ketik HAPUS untuk konfirmasi<input name="confirmation" value={confirmation} onChange={event=>setConfirmation(event.target.value)} autoComplete="off" spellCheck={false} required disabled={busy || disabled}/></label>
   {error && <p className="form-error" role="alert">{error}</p>}
   <div className="actions"><button type="button" disabled={busy} onClick={()=>{setConfirming(false);setConfirmation('');}}>Batal</button><button className="danger" disabled={busy || disabled || confirmation!=='HAPUS'}>{busy?'Menghapus…':'Hapus permanen'}</button></div>
  </form>}
  {success && <p role="status">{success}</p>}
 </div>;
}

export function WhatsAppMessages({api,branch,customer=null,onCustomer,onRemoved,compact=false}){
 const [query,setQuery]=useState(''),[kind,setKind]=useState(''),[direction,setDirection]=useState(''),[before,setBefore]=useState(0),[data,setData]=useState(null),[error,setError]=useState(''),[revision,setRevision]=useState(0);
 useEffect(()=>{setBefore(0);setData(null);},[branch,customer,query,kind,direction]);
 useEffect(()=>{
  const controller=new AbortController();
  async function load(){
   try{const result=await api(`whatsapp/messages?branch=${branch}&q=${encodeURIComponent(query)}&kind=${kind}&direction=${direction}&before=${before}${customer?`&customer=${customer}`:''}`,undefined,controller.signal);if(!controller.signal.aborted){setData(result);setError('');}}
   catch(e){if(e.name!=='AbortError')setError(e.message);}
  }
  const debounce=setTimeout(load,200),timer=setInterval(()=>{if(!document.hidden && !before)load();},5000);
  return()=>{controller.abort();clearTimeout(debounce);clearInterval(timer);};
 },[api,branch,customer,query,kind,direction,before,revision]);
 function page(value){setData(null);setBefore(value);}
 const messages=data?.items||[];
 return <section className={`panel wa-inbox ${compact?'wa-inbox-compact':''}`}>
  <div className="panel-head"><div><h2>{customer?'Pesan WhatsApp customer':'Pesan WhatsApp'}</h2><small>{customer?'Pesan masuk dan keluar dengan nomor customer ini di cabang yang sama.':'Pesan masuk dan keluar. Pesan grup diabaikan.'}</small></div><button onClick={()=>setRevision(v=>v+1)} aria-label="Muat ulang pesan WhatsApp"><Icon name="history"/></button></div>
  <div className="panel-body wa-filters wa-filters-direction"><label>Cari pesan<input type="search" value={query} onChange={e=>setQuery(e.target.value)} maxLength={160} placeholder="Nama, nomor, atau isi pesan"/></label><label>Jenis percakapan<select value={kind} onChange={e=>setKind(e.target.value)}><option value="">Semua percakapan</option>{Object.entries(kinds).map(([value,label])=><option value={value} key={value}>{label}</option>)}</select></label><label>Arah pesan<select value={direction} onChange={e=>setDirection(e.target.value)}><option value="">Masuk & keluar</option><option value="incoming">Masuk</option><option value="outgoing">Keluar</option></select></label></div>
  {error && <p className="panel-body form-error" role="alert">{error}</p>}
  {!data && !error && <p className="panel-body" role="status">Memuat pesan…</p>}
  {data && <div className={`wa-messages ${customer?'wa-chat':''}`} aria-label={customer?'Riwayat WhatsApp customer':'Daftar pesan WhatsApp'}>
   {!data.items.length && <div className="wa-empty"><Icon name="message"/><strong>Belum ada pesan yang cocok</strong><span>{customer?'Pesan akan muncul ketika nomor pengirim atau penerima cocok dengan nomor customer.':'Hubungkan akun WhatsApp untuk mulai menyimpan pesan masuk dan keluar.'}</span></div>}
   {messages.map(message=><article className={customer?`wa-chat-bubble ${message.direction==='outgoing'?'wa-chat-outgoing':'wa-chat-incoming'}`:`wa-message ${message.direction==='outgoing'?'wa-message-outgoing':''}`} aria-label={customer?(message.direction==='outgoing'?'Pesan keluar':'Pesan masuk'):undefined} key={message.id}>
    {customer?<time dateTime={message.sent_at?`${message.sent_at}+07:00`:undefined}>{when(message.sent_at)}</time>:<>
     <div className="wa-message-heading"><div><strong>{message.direction==='outgoing'?`Ke ${message.chat_name || (message.contact_phone?`+${message.contact_phone}`:'penerima WhatsApp')}`:message.sender_name || (message.contact_phone?`+${message.contact_phone}`:'Pengirim WhatsApp')}</strong>{message.contact_phone && <small>+{message.contact_phone}</small>}{message.direction==='outgoing' && <small>Dari {message.sender_name || 'akun cabang'}{message.sender_phone?` · +${message.sender_phone}`:''}</small>}</div><time>{when(message.sent_at)}</time></div>
     <div className="wa-message-badges"><span className={`wa-direction-${message.direction}`}>{message.direction==='outgoing'?'Keluar':'Masuk'}</span><span>{kinds[message.chat_kind]||'Pesan'}</span><span>{types[message.message_type]||'Pesan lainnya'}</span>{message.source==='history' && <span>Riwayat WhatsApp</span>}{message.chat_kind!=='personal' && message.chat_name && <span>{message.chat_name}</span>}</div>
    </>}
    <p className="wa-message-body">{message.body===`[${message.message_type}]`?`[${types[message.message_type]||'Pesan lainnya tersimpan'}]`:message.body}</p>
    {message.media_status==='saved' && <a className="wa-download" href={message.media_url} download>Unduh {message.media_name || 'lampiran'}{message.media_bytes?` · ${(message.media_bytes/1048576).toFixed(2)} MB`:''}</a>}
    {message.media_status==='pending' && <small className="muted">Lampiran sedang disimpan…</small>}
    {message.media_status==='not_stored' && <small className="muted">File gambar/video tidak disimpan.</small>}
    {message.media_status==='unavailable' && <small className="muted">File belum tersedia dari WhatsApp. Isi dan informasi pesan tetap tersimpan.</small>}
    {message.media_status==='too_large' && <small className="muted">Lampiran melebihi batas penyimpanan. Isi dan informasi pesan tetap tersimpan.</small>}
    {!customer && (message.customers.length>0 ? <div className="wa-customer-links"><small>{message.customers.length>1?'Nomor ini cocok dengan beberapa profil customer:':'Tersambung ke customer:'}</small>{message.customers.map(c=><a href={`?branch=${branch}&customer=${c.id}`} key={c.id} onClick={onCustomer?event=>{event.preventDefault();onCustomer(c.id);}:undefined}>{c.name}<Icon name="arrow"/></a>)}</div> : <small className="muted">{message.contact_phone?'Belum ada profil customer yang cocok atau akses Customer belum diberikan.':'Nomor customer belum tersedia; pencocokan menunggu identitas nomor dari WhatsApp.'}</small>)}
    {!customer && data.can_remove_messages && <RemoveWhatsAppMessage api={api} branch={branch} id={message.id} removed={()=>{setData(null);setBefore(0);setRevision(v=>v+1);onRemoved?.();}}/>}
   </article>)}
  </div>}
  {data && <div className="panel-body wa-pagination"><span>{data.items.length} pesan ditampilkan</span><div>{before>0 && <button onClick={()=>page(0)}>Ke pesan terbaru</button>}{data.has_more && <button onClick={()=>page(data.next_before)}>Pesan lebih lama</button>}</div></div>}
 </section>;
}

function RemoveWhatsAppMessage({api,branch,id,removed}){
 const [confirming,setConfirming]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState('');
 async function remove(){
  if(busy)return;setBusy(true);setError('');
  try{await api(`whatsapp/messages/${id}/remove`,{branch_id:branch,confirmation:'HAPUS'});removed();}
  catch(e){setError(e.message);setBusy(false);}
 }
 return <div className="wa-message-remove">
  {confirming?<><small>Hapus pesan ini beserta lampiran dari arsip Kamalaya?</small><div className="actions"><button type="button" disabled={busy} onClick={()=>setConfirming(false)}>Batal</button><button type="button" className="danger" disabled={busy} onClick={remove}>{busy?'Menghapus…':'Hapus pesan ini'}</button></div></>:<button type="button" className="danger" aria-label={`Remove pesan #${id}`} onClick={()=>setConfirming(true)}>Remove</button>}
  {error && <p className="form-error" role="alert">{error}</p>}
 </div>;
}
