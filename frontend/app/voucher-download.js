"use client";

import { useState } from "react";

export function voucherDate(value) {
  return value ? new Intl.DateTimeFormat("id-ID", {day:"numeric",month:"long",year:"numeric",timeZone:"Asia/Jakarta"}).format(new Date(`${value.slice(0,10)}T00:00:00+07:00`)) : "—";
}

export function defaultVoucherExpiry(day) {
  const [year,month] = day.split("-").map(Number);
  return new Date(Date.UTC(year,month+6,0)).toISOString().slice(0,10);
}

export default function VoucherDownload({ voucher, className = "small" }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const source = `/api/gift-vouchers/${voucher.id}/download`;
  async function download(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true); setError("");
    let sourceUrl;
    try {
      const response = await fetch(source, {cache:"no-store"});
      if (!response.ok) throw new Error((await response.json()).error || "Voucher belum dapat diunduh.");
      sourceUrl = URL.createObjectURL(await response.blob());
      const image = new Image();
      await new Promise((resolve,reject) => { image.onload = resolve; image.onerror = () => reject(new Error("Desain voucher belum dapat dimuat.")); image.src = sourceUrl; });
      const canvas = document.createElement("canvas");
      canvas.width = 3200; canvas.height = Math.round(canvas.width * image.naturalHeight / image.naturalWidth);
      const context = canvas.getContext("2d");
      context.fillStyle = "#F7F3EB"; context.fillRect(0,0,canvas.width,canvas.height);
      context.drawImage(image,0,0,canvas.width,canvas.height);
      const blob = await new Promise((resolve,reject) => canvas.toBlob((value) => value ? resolve(value) : reject(new Error("File voucher belum dapat dibuat.")),"image/png"));
      const target = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = target; link.download = `Kamalaya-Gift-Voucher-${voucher.code}.png`;
      document.body.appendChild(link); link.click(); link.remove();
      setTimeout(() => URL.revokeObjectURL(target),1000);
    } catch (e) { setError(e.message); }
    finally { if (sourceUrl) URL.revokeObjectURL(sourceUrl); setBusy(false); }
  }
  return <span className="voucher-download">
    <a href={source} download onClick={download} aria-disabled={busy} className={`button-link ${className}`}>{busy ? "Menyiapkan…" : "Unduh Gift Voucher"}</a>
    {error && <small className="form-error" role="alert">{error}</small>}
  </span>;
}

export function VoucherPreview({ voucher }) {
  return <div className="voucher-preview">
    <img src={`/api/gift-vouchers/${voucher.id}/download`} alt={`Gift Voucher Kamalaya ${voucher.code}, nilai Rp ${new Intl.NumberFormat("id-ID").format(voucher.amount)}, berlaku sampai ${voucherDate(voucher.expires_on)}`} width="1600" height="1160"/>
    <small>Unduh gambar PNG resolusi tinggi untuk dikirim ke customer.</small>
  </div>;
}
