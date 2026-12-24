"use client";

import { useState } from "react";
import AddOnPicker from "./addon-picker";
import {addonTotal,addonSelection} from "./addons.mjs";

const money = (value) => new Intl.NumberFormat("id-ID", { style:"currency", currency:"IDR", maximumFractionDigits:0 }).format(value || 0);

export default function ReservationPayment({ booking, api, addons=[], cashOpen, paymentDay, saved, cancel, onBusy }) {
  const [selectedAddons,setSelectedAddons]=useState(booking.addons || []);
  const basePrice=booking.base_price ?? booking.price;
  const subtotal=basePrice+addonTotal(selectedAddons);
  const [discount, setDiscount] = useState(String(booking.discount || 0));
  const [method, setMethod] = useState("tunai");
  const [tendered, setTendered] = useState(String(booking.price - booking.discount));
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const total = Math.max(0, subtotal - Number(discount));
  function changeAddons(next){
    const nextTotal=Math.max(0,basePrice+addonTotal(next)-Number(discount));
    if(Number(tendered)===total)setTendered(String(nextTotal));
    setSelectedAddons(next);
  }
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    const form = new FormData(event.currentTarget);
    setBusy(true); onBusy(true); setError("");
    try {
      await api(`bookings/${booking.id}/pay`, {
        discount: Number(discount), original_discount: booking.discount,
        addons:addonSelection(selectedAddons),original_addons_version:booking.addons_version,
        method, tendered: method === "tunai" ? Number(tendered) : total,
        reference: form.get("reference") || "", verified: form.get("verified") === "on",
      });
      saved();
    } catch (e) { setError(e.message); }
    finally { setBusy(false); onBusy(false); }
  }
  return <form className="form-stack" onSubmit={submit}>
    <div className="payment-customer"><strong>{booking.customer}</strong><small>{booking.service_name} · {booking.duration} menit · Transaksi #{booking.id}</small></div>
    {paymentDay && booking.planned.slice(0,10)<paymentDay && <p className="hint">Reservasi tanggal {booking.planned.slice(0,10)}. Pembayaran dicatat pada sesi kas hari ini, {paymentDay}.</p>}
    <div className="summary-row"><span>Harga treatment utama</span><strong>{money(basePrice)}</strong></div>
    <AddOnPicker items={addons} value={selectedAddons} onChange={changeAddons} saved={booking.addons || []} disabled={busy}/>
    <div className="summary-row"><span>Subtotal</span><strong>{money(subtotal)}</strong></div>
    <label>Diskon (Rp)
      <input name="discount" type="number" min="0" max={subtotal} step="1" required value={discount}
        onChange={(event) => {
          const next = event.target.value;
          if (Number(tendered) === total) setTendered(String(Math.max(0, subtotal - Number(next))));
          setDiscount(next);
        }} />
      <small>Masukkan nominal rupiah. Diskon langsung diterapkan saat pembayaran disimpan.</small>
    </label>
    <div className="payment-total" aria-live="polite"><span>Total pembayaran</span><strong>{money(total)}</strong></div>
    <label>Metode pembayaran
      <select name="method" value={method} onChange={(event) => setMethod(event.target.value)}>
        {["tunai","qris","transfer","kartu"].map((item) => <option key={item} value={item}>{item.toUpperCase()}</option>)}
      </select>
    </label>
    {method === "tunai" ? <>
      <label>Uang diserahkan (Rp)<input name="tendered" type="number" min={total} max="1000000000" step="1" required value={tendered} onChange={(event) => setTendered(event.target.value)} /></label>
      <div className="summary-row"><span>Kembalian</span><strong>{money(Math.max(0,Number(tendered)-total))}</strong></div>
    </> : <>
      <label>Referensi bukti non-tunai<input name="reference" required maxLength={160}/></label>
      <label className="check"><input name="verified" type="checkbox" required/>Saya sudah memeriksa bukti non-tunai</label>
    </>}
    {!cashOpen && <p className="form-error" role="alert">Buka sesi kas hari ini melalui Kas &amp; Pembayaran terlebih dahulu.</p>}
    {error && <p className="form-error" role="alert">{error}</p>}
    <p className="hint">Pembayaran dan diskon disimpan bersamaan serta tercatat di riwayat aktivitas.</p>
    <div className="dialog-footer">
      <button type="button" disabled={busy} onClick={cancel}>Batal</button>
      <button className="primary" disabled={busy || !cashOpen}>{busy ? "Menyimpan…" : "Catat pembayaran"}</button>
    </div>
  </form>;
}
