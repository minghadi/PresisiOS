"use client";

import { useEffect, useRef, useState } from "react";

const MAX_BYTES = 2 * 1024 * 1024;
const statuses = { ready: "Baru", duplicate: "Duplikat", invalid: "Tidak valid", imported: "Diimpor" };

function fileContent(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).split(",", 2)[1]);
    reader.onerror = () => reject(new Error("File tidak dapat dibaca. Pilih ulang file CSV."));
    reader.readAsDataURL(file);
  });
}

export default function CustomerImport({ api, branch, branchName, imported, close }) {
  const [file, setFile] = useState(null);
  const [content, setContent] = useState("");
  const [result, setResult] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  const [done, setDone] = useState(false);
  const [filter, setFilter] = useState("all");
  const [page, setPage] = useState(0);
  const controller = useRef(null);
  useEffect(() => {
    const current = new AbortController(); controller.current = current;
    return () => current.abort();
  }, []);
  function chooseFile(event) {
    setFile(event.target.files?.[0] || null); setContent(""); setResult(null); setError("");
    setConfirmed(false); setDone(false); setPage(0); setFilter("all");
  }
  async function preview(event) {
    event.preventDefault(); if (busy) return;
    setError(""); setResult(null); setConfirmed(false); setDone(false); setPage(0); setFilter("all");
    if (!file || !/\.csv$/i.test(file.name)) { setError("Pilih file Google CSV dengan ekstensi .csv."); return; }
    if (!file.size || file.size > MAX_BYTES) { setError("File harus berisi data dan berukuran maksimal 2 MB."); return; }
    const signal = controller.current.signal;
    setBusy(true);
    try {
      const encoded = await fileContent(file); if (signal.aborted) return;
      const response = await api("customers/import", { action: "preview", branch_id: branch, filename: file.name, content: encoded }, signal);
      if (!signal.aborted) { setContent(encoded); setResult(response); }
    } catch (e) { if (!signal.aborted) setError(e.message); }
    finally { if (!signal.aborted) setBusy(false); }
  }
  async function applyImport() {
    if (busy || !confirmed || !result || done) return;
    const signal = controller.current.signal;
    setBusy(true); setError("");
    try {
      const response = await api("customers/import", { action: "import", branch_id: branch, filename: file.name, content, preview_hash: result.preview_hash, confirmed: true }, signal);
      if (!signal.aborted) {
        setResult(response); setDone(true); setFilter("all"); setPage(0);
        imported(response.items.find(item => item.status === "imported")?.customer_id);
      }
    } catch (e) { if (!signal.aborted) setError(e.message); }
    finally { if (!signal.aborted) setBusy(false); }
  }
  const items = result?.items.filter(item => filter === "all" || item.status === filter) || [];
  const pages = Math.max(1, Math.ceil(items.length / 50));
  const destination = branchName || `Cabang ${branch}`;
  return <section className="panel customer-import" aria-labelledby="customer-import-title">
    <div className="panel-head">
      <div><h2 id="customer-import-title">Import Google CSV</h2><small>Tujuan: {destination}</small></div>
      <button type="button" disabled={busy} onClick={close}>{done ? "Selesai" : "Tutup"}</button>
    </div>
    <div className="panel-body form-stack">
      <p>Ekspor kontak dari Google Contacts dengan format <strong>Google CSV</strong>, lalu unggah file di sini. <a href="https://support.google.com/contacts/answer/7199294?hl=id" target="_blank" rel="noopener noreferrer">Panduan ekspor Google Contacts</a></p>
      <form className="form-stack" onSubmit={preview}>
        <label>File Google CSV<input type="file" accept=".csv,text/csv" required disabled={busy} onChange={chooseFile} /></label>
        <small>Maksimal 2 MB / 5.000 kontak. Nama, nomor telepon, dan Notes diimpor. Nomor valid pertama menjadi nomor utama; nomor lain disimpan dalam catatan.</small>
        <div className="actions"><button type="submit" disabled={busy || !file}>{busy ? "Memproses…" : "Pratinjau file"}</button></div>
      </form>
      {error && <p className="form-error" role="alert">{error}</p>}
      {result && <>
        <div className="stats customer-import-stats" aria-label="Ringkasan impor">
          {[["Total baris", result.summary.total], [done ? "Berhasil diimpor" : "Siap diimpor", done ? result.summary.imported : result.summary.ready], ["Duplikat", result.summary.duplicates], ["Tidak valid", result.summary.invalid]].map(([label, value]) => <div className="stat" key={label}><small>{label}</small><strong>{value}</strong></div>)}
        </div>
        {done ? <p className="hint" role="status">Impor selesai: {result.summary.imported} customer baru ditambahkan ke {destination}. Duplikat dan baris tidak valid dilewati.</p> : <p className="hint">Kontak dengan nama dan nomor yang sama dalam cabang ini dilewati. Kontak tanpa nama atau nomor valid juga dilewati. Nomor Indonesia disimpan sebagai 08; nomor luar Indonesia memakai +kode negara.</p>}
        <label className="customer-import-filter">Tampilkan baris<select value={filter} disabled={busy} onChange={event => { setFilter(event.target.value); setPage(0); }}>
          <option value="all">Semua baris</option><option value={done ? "imported" : "ready"}>{done ? "Berhasil diimpor" : "Siap diimpor"}</option><option value="duplicate">Duplikat</option><option value="invalid">Tidak valid</option>
        </select></label>
        <div className="table-wrap"><table>
          <thead><tr><th>Baris CSV</th><th>Nama / catatan</th><th>Nomor utama</th><th>Status / keterangan</th></tr></thead>
          <tbody>{items.slice(page * 50, (page + 1) * 50).map(item => <tr key={item.row}>
            <td>{item.row}</td><td><strong>{item.name || "—"}</strong>{item.notes && <small className="customer-import-note">Catatan: {item.notes.slice(0, 100)}{item.notes.length > 100 ? "…" : ""}</small>}</td><td>{item.phone || "—"}</td>
            <td><span className={`badge ${item.status === "invalid" ? "red" : item.status === "duplicate" ? "amber" : "green"}`}>{statuses[item.status]}</span>{item.reason && <small>{item.reason}</small>}{item.warnings.map(warning => <small key={warning}>{warning}</small>)}</td>
          </tr>)}</tbody>
        </table>{!items.length && <p className="panel-body muted">Tidak ada baris pada filter ini.</p>}</div>
        <div className="customer-import-pagination"><small>Halaman {page + 1} dari {pages} · {items.length} baris</small><div className="actions"><button type="button" disabled={busy || page === 0} onClick={() => setPage(value => value - 1)}>Sebelumnya</button><button type="button" disabled={busy || page + 1 >= pages} onClick={() => setPage(value => value + 1)}>Berikutnya</button></div></div>
        {!done && <>
          <label className="check customer-import-confirm"><input type="checkbox" checked={confirmed} disabled={busy || !result.summary.ready} onChange={event => setConfirmed(event.target.checked)} /><span>Saya sudah memeriksa pratinjau dan ingin mengimpor kontak baru ke <strong>{destination}</strong>.</span></label>
          <div className="actions"><button type="button" className="primary" disabled={busy || !confirmed || !result.summary.ready} onClick={applyImport}>{busy ? "Mengimpor…" : `Impor ${result.summary.ready} customer`}</button></div>
        </>}
      </>}
    </div>
  </section>;
}
