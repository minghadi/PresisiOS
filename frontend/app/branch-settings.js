"use client";

import { useEffect, useState } from "react";

export default function BranchSettings({ branches, owner, editable, api, open, close, changed }) {
  const onBusy=(pending)=>open((value)=>value ? {...value,pending} : value);
  function edit(branch = null) {
    open({title:branch ? `Edit cabang · ${branch.name}` : "Tambah cabang",content:<BranchForm branch={branch} api={api} cancel={close}
      onBusy={(pending)=>open((value)=>value ? {...value,pending} : value)}
      saved={()=>{close();changed(branch ? "Nama dan logo cabang tersimpan." : "Cabang baru ditambahkan.");}}/>});
  }
  function remove(branch) {
    open({title:`Hapus cabang · ${branch.name}`,content:<DeleteBranchForm branch={branch} api={api} cancel={close} onBusy={onBusy}
      saved={()=>{close();changed("Cabang dan seluruh data terkait telah dihapus permanen.");}}/>});
  }
  return <section className="panel">
    <div className="panel-head"><div><h2>Cabang</h2><small>Nama dan logo untuk setiap cabang. Logo tampil di kiri atas saat cabang dipilih.</small></div>{editable && owner && <button className="primary" onClick={()=>edit()}>Tambah cabang</button>}</div>
    <div className="panel-body branch-settings-list">{branches.map((branch)=><div className="branch-settings-row" key={branch.id}>
      <img src={branch.logo_url} alt={`Logo ${branch.name}`} width="88" height="88"/>
      <div><strong>{branch.name}</strong><small>{branch.timezone} · {branch.has_logo ? "Logo cabang" : "Logo default Kamalaya"}</small></div>
      {editable && <div className="branch-settings-actions"><button onClick={()=>edit(branch)}>Edit cabang</button><button className="danger" onClick={()=>remove(branch)}>Hapus cabang</button></div>}
    </div>)}</div>
  </section>;
}

function BranchForm({ branch, api, cancel, saved, onBusy }) {
  const [name,setName]=useState(branch?.name || "");
  const [logo,setLogo]=useState(undefined);
  const [fileKey,setFileKey]=useState(0);
  const [reading,setReading]=useState(false);
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState("");
  useEffect(()=>()=>onBusy(false),[]);
  async function choose(event) {
    const file=event.target.files?.[0];if(!file)return;
    setError("");setReading(true);onBusy(true);
    try {
      if(!["image/png","image/jpeg","image/webp"].includes(file.type))throw new Error("Pilih gambar PNG, JPG, atau WebP.");
      if(file.size>2097152)throw new Error("Ukuran logo maksimal 2 MB.");
      const bitmap=await createImageBitmap(file);
      const valid=bitmap.width<=4096 && bitmap.height<=4096 && bitmap.width*bitmap.height<=8388608;
      bitmap.close();if(!valid)throw new Error("Dimensi logo maksimal 4096 piksel per sisi dan 8 megapiksel.");
      const data=await new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=()=>reject(new Error("File logo belum dapat dibaca."));reader.readAsDataURL(file);});
      setLogo(data);
    } catch(e){setError(e.message);setFileKey(value=>value+1);}
    finally{setReading(false);onBusy(false);}
  }
  async function submit(event){
    event.preventDefault();if(busy || reading)return;
    setError("");setBusy(true);onBusy(true);
    try{await api(branch ? `branches/${branch.id}` : "branches",{name,...(branch?{version:branch.version}:{}),...(logo!==undefined?{logo_data:logo}:{})});saved();}
    catch(e){setError(e.message);}
    finally{setBusy(false);onBusy(false);}
  }
  return <form className="form-stack" onSubmit={submit}>
    <label>Nama cabang<input name="name" value={name} onChange={(event)=>setName(event.target.value)} required maxLength={160}/></label>
    <div className="branch-logo-preview"><img src={logo===undefined?(branch?.logo_url || "/logo.png"):logo || "/logo.png"} alt={`Pratinjau logo ${name || "cabang baru"}`} width="140" height="140"/></div>
    <label>Logo cabang<input key={fileKey} name="logo" type="file" accept="image/png,image/jpeg,image/webp" onChange={choose} disabled={busy || reading}/>
      <small>PNG, JPG, atau WebP · maksimal 2 MB. Bentuk gambar dipertahankan.</small>
    </label>
    {reading && <p role="status">Menyiapkan logo…</p>}
    <button type="button" disabled={busy || reading} onClick={()=>{setLogo(null);setFileKey(value=>value+1);}}>Gunakan logo default</button>
    <p className="hint">Logo mengikuti cabang yang dipilih dan tersimpan bersama data cabang. Setiap perubahan dicatat di riwayat aktivitas.</p>
    {error && <p className="form-error" role="alert">{error}</p>}
    <div className="dialog-footer"><button type="button" disabled={busy || reading} onClick={cancel}>Batal</button><button className="primary" disabled={busy || reading}>{busy?"Menyimpan…":"Simpan cabang"}</button></div>
  </form>;
}

function DeleteBranchForm({ branch, api, cancel, saved, onBusy }) {
  const [confirmation,setConfirmation]=useState("");
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState("");
  useEffect(()=>()=>onBusy(false),[]);
  async function submit(event) {
    event.preventDefault();if(busy || confirmation!=="HAPUS")return;
    setBusy(true);setError("");onBusy(true);
    try{await api(`branches/${branch.id}/delete`,{version:branch.version,confirmation,permanent:true});saved();}
    catch(e){setError(e.message);}
    finally{setBusy(false);onBusy(false);}
  }
  return <form className="form-stack" onSubmit={submit}>
    <p>Hapus permanen <strong>{branch.name}</strong> beserta seluruh data terkait? Transaksi, pembayaran, customer, catatan dan log perubahannya, inventory, data staf cabang, tarif, serta logo akan ikut dihapus.</p>
    <p className="form-error">Tindakan ini tidak dapat dibatalkan. Data yang dihapus tidak dapat dipulihkan melalui aplikasi.</p>
    <p className="hint">Cabang terakhir, cabang dengan staf aktif, reservasi belum selesai, atau sesi kas terbuka tidak dapat dihapus.</p>
    <label>Konfirmasi penghapusan<input name="confirmation" value={confirmation} onChange={event=>setConfirmation(event.target.value)} placeholder="Ketik HAPUS" autoComplete="off" spellCheck={false} disabled={busy} required aria-describedby="delete-branch-hint"/></label>
    <small id="delete-branch-hint">Ketik <strong>HAPUS</strong> dengan huruf kapital untuk mengaktifkan tombol hapus.</small>
    {error && <p role="alert" className="form-error">{error}</p>}
    <div className="dialog-footer"><button type="button" disabled={busy} onClick={cancel}>Batal</button><button className="danger" disabled={busy || confirmation!=="HAPUS"}>{busy?"Menghapus…":"Hapus cabang"}</button></div>
  </form>;
}
