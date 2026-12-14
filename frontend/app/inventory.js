"use client";

import { useEffect, useState } from "react";
import InventoryTrend from "./inventory-trend";

const qty = (milli) => new Intl.NumberFormat("id-ID", { maximumFractionDigits: 3 }).format((milli || 0) / 1000);
const dateLabel = (day) => new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(new Date(`${day}T00:00:00+07:00`));

export default function Inventory({ api, branch, today, user, editable, open, close }) {
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`);
  const [to, setTo] = useState(new Date(Date.UTC(Number(today.slice(0, 4)), Number(today.slice(5, 7)), 0)).toISOString().slice(0, 10));
  const [page, setPage] = useState(1);
  const [revision, setRevision] = useState(0);
  const [info, setInfo] = useState(null);
  const [search, setSearch] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  useEffect(() => { setPage(1); }, [branch, from, to]);
  useEffect(() => {
    const controller = new AbortController();
    let pending = false;
    setInfo(null);
    async function load() {
      if (pending || document.hidden || controller.signal.aborted) return;
      pending = true;
      try {
        const result = await api(`inventory?branch=${branch}&from=${from}&to=${to}&page=${page}`, undefined, controller.signal);
        setInfo(result); setError("");
      } catch (e) { if (e.name !== "AbortError") setError(e.message); }
      finally { pending = false; }
    }
    load();
    const interval = setInterval(load, 5000);
    return () => { controller.abort(); clearInterval(interval); };
  }, [api, branch, from, to, page, revision]);
  function saved(message) { close(); setNotice(message); setRevision((v) => v + 1); }
  function edit(item = null) {
    open({ title: item ? "Edit supply" : "Tambah supply", content: <ItemForm item={item} branch={branch} api={api} cancel={close} saved={() => saved("Supply tersimpan.")} /> });
  }
  function movement(item, direction) {
    open({ title: direction === "in" ? "Catat stok masuk" : "Catat stok keluar", content: <MovementForm item={item} direction={direction} branch={branch} today={today} user={user} cashiers={info.cashiers} api={api} cancel={close} saved={() => saved("Pergerakan stok tersimpan.")} /> });
  }
  function trend(item) {
    open({ title: `Pergerakan stok · ${item.name}`, wide: true, content: <InventoryTrend itemId={item.id} branch={branch} api={api}/> });
  }
  const items = info?.items.filter((item) => item.name.toLocaleLowerCase("id").includes(search.toLocaleLowerCase("id"))) || [];
  return <div className="stack">
    <section className="panel">
      <div className="panel-head"><div><h2>Inventory supplies</h2><small>Saldo dan riwayat supplies untuk cabang yang dipilih.</small></div>
        {editable && <button className="primary" onClick={() => edit()}>Tambah supply</button>}</div>
      <div className="panel-body inventory-filters">
        <label>Dari tanggal<input aria-label="Inventory dari tanggal" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label>Sampai tanggal<input aria-label="Inventory sampai tanggal" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label>
        <label>Cari supply<input placeholder="Nama supply" value={search} onChange={(e) => setSearch(e.target.value)} /></label>
      </div>
      {notice && <p className="panel-body hint" role="status">{notice}</p>}
      {error && <p className="panel-body form-error" role="alert">{error}</p>}
      {!info && !error && <p className="panel-body" role="status">Memuat inventory…</p>}
      {info && <>
        <div className="table-wrap"><table className="inventory-stock-table"><thead><tr><th>Supply</th><th>Satuan</th><th>Saldo saat ini</th><th>Masuk periode</th><th>Keluar periode</th>{editable && <th>Aksi</th>}</tr></thead>
          <tbody>{items.length ? items.map((item) => <tr key={item.id} className="inventory-item-row" onClick={(event) => { if (!event.target.closest("button,a,input,select")) trend(item); }}>
            <td><button className="inventory-item-link" onClick={() => trend(item)} aria-label={`Lihat grafik stok ${item.name}`}><strong>{item.name}</strong><small>Lihat grafik 30 hari</small></button></td><td>{item.unit}</td><td className="money"><strong>{qty(item.balance_milli)}</strong></td><td>{qty(item.in_milli)}</td><td>{qty(item.out_milli)}</td>
            {editable && <td><div className="inventory-actions"><button onClick={() => movement(item, "in")}>Masuk</button><button onClick={() => movement(item, "out")} disabled={!item.balance_milli}>Keluar</button><button onClick={() => edit(item)}>Edit</button></div></td>}
          </tr>) : <tr><td colSpan={editable ? 6 : 5}>Belum ada supply yang sesuai pencarian.</td></tr>}</tbody></table></div>
        <p className="section-footer">Klik supply untuk melihat grafik 30 hari terakhir. Saldo saat ini dihitung dari seluruh riwayat; kolom masuk/keluar mengikuti periode tanggal di atas.</p>
      </>}
    </section>
    <section className="panel"><div className="panel-head"><div><h2>Riwayat stok masuk & keluar</h2><small>Quantity, tanggal, dan PIC kasir tersimpan untuk setiap pergerakan stok.</small></div></div>
      <div className="table-wrap"><table className="inventory-history-table"><thead><tr><th>Tanggal</th><th>Supply</th><th>Masuk</th><th>Keluar</th><th>PIC kasir</th><th>Catatan</th></tr></thead>
        <tbody>{info?.movements.length ? info.movements.map((entry) => <tr key={entry.id}><td>{dateLabel(entry.day)}</td><td>{entry.item_name}<small className="inventory-unit">{entry.unit}</small></td><td>{entry.direction === "in" ? qty(entry.quantity_milli) : "—"}</td><td>{entry.direction === "out" ? qty(entry.quantity_milli) : "—"}</td><td>{entry.pic_name}</td><td>{entry.note || "—"}</td></tr>) : <tr><td colSpan={6}>Belum ada pergerakan stok pada periode ini.</td></tr>}</tbody>
      </table></div>
      {info && <div className="panel-body actions"><button disabled={page === 1} onClick={() => setPage((v) => v - 1)}>Sebelumnya</button><span>Halaman {page}</span><button disabled={!info.has_more} onClick={() => setPage((v) => v + 1)}>Berikutnya</button></div>}
    </section>
  </div>;
}

function ItemForm({ item, branch, api, cancel, saved }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault(); setBusy(true); setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    try { await api("inventory/items", { ...values, branch_id: branch, ...(item ? { id: item.id, version: item.version } : {}) }); saved(); }
    catch (e) { setError(e.message); }
    finally { setBusy(false); }
  }
  return <form className="form-stack" onSubmit={submit}><label>Nama supply<input name="name" defaultValue={item?.name || ""} required maxLength={160} autoFocus /></label><label>Satuan<input name="unit" defaultValue={item?.unit || "pcs"} required maxLength={32} placeholder="pcs, botol, liter, kg" /></label>
    <p className="hint">Gunakan satu satuan yang konsisten. Satuan dikunci setelah ada riwayat stok.</p>
    {error && <p className="form-error" role="alert">{error}</p>}<div className="dialog-footer"><button type="button" onClick={cancel} disabled={busy}>Batal</button><button className="primary" disabled={busy}>{busy ? "Menyimpan…" : "Simpan supply"}</button></div></form>;
}

function MovementForm({ item, direction, branch, today, user, cashiers, api, cancel, saved }) {
  const [key] = useState(() => crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault(); setBusy(true); setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    try { await api("inventory/movements", { ...values, quantity: Number(values.quantity).toFixed(3), branch_id: branch, item_id: item.id, direction, pic_id: Number(values.pic_id), request_key: key }); saved(); }
    catch (e) { setError(e.message); }
    finally { setBusy(false); }
  }
  return <form className="form-stack" onSubmit={submit}>
    <p><strong>{item.name}</strong> · saldo {qty(item.balance_milli)} {item.unit}</p>
    <div className="form-grid"><label>Quantity {direction === "in" ? "masuk" : "keluar"} ({item.unit})<input name="quantity" type="number" min="0.001" max="1000000" step="0.001" required autoFocus /></label><label>Tanggal<input name="day" type="date" defaultValue={today} max={today} required /></label></div>
    <label>PIC kasir<select name="pic_id" defaultValue={cashiers.some((person) => person.id === user.id) ? user.id : ""} required><option value="" disabled>Pilih kasir</option>{cashiers.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}</select></label>
    {!cashiers.length && <p className="form-error" role="alert">Belum ada kasir aktif di cabang ini. Tambahkan kasir dari Settings → Pengguna.</p>}
    <label>Catatan (opsional)<textarea name="note" maxLength={1000} rows={2} /></label>
    {error && <p className="form-error" role="alert">{error}</p>}<div className="dialog-footer"><button type="button" disabled={busy} onClick={cancel}>Batal</button><button className="primary" disabled={busy || !cashiers.length}>{busy ? "Menyimpan…" : "Simpan pergerakan stok"}</button></div>
  </form>;
}
