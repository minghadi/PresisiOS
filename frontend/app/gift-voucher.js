"use client";

import { useRef, useState } from "react";
import { CustomerPicker } from "./customers";
import VoucherDownload, { VoucherPreview, defaultVoucherExpiry, voucherDate } from "./voucher-download";

const money = (value) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);

export function GiftVoucherForm({
  api,
  branch,
  today,
  cashOpen,
  saved,
  cancel,
  onBusy,
}) {
  const [customer, setCustomer] = useState(null);
  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [picking, setPicking] = useState(false);
  const [amount, setAmount] = useState("");
  const [expires, setExpires] = useState(() => defaultVoucherExpiry(today));
  const [method, setMethod] = useState("tunai");
  const [tendered, setTendered] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const requestKey = useRef(null);
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    const values = Object.fromEntries(new FormData(event.currentTarget));
    requestKey.current ||= crypto.randomUUID();
    setBusy(true);
    onBusy(true);
    setError("");
    try {
      const result = await api("gift-vouchers", {
        customer: name,
        phone,
        customer_id: customer?.id || null,
        amount: Number(amount),
        expires_on: expires,
        method,
        tendered: method === "tunai" ? Number(tendered) : Number(amount),
        reference: values.reference || "",
        verified: values.verified === "on",
        branch_id: branch,
        request_key: requestKey.current,
      });
      saved(result.voucher);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
      onBusy(false);
    }
  }
  return (
    <form className="form-stack" onSubmit={submit}>
      <div className="hint">
        Nominal yang dimasukkan menjadi harga pembelian sekaligus nilai Gift
        Voucher. Kode voucher diterbitkan setelah pembayaran tersimpan.
        Penjualan dicatat pada {today} WIB.
      </div>
      {!cashOpen && (
        <p className="form-error" role="alert">
          Buka sesi kas hari ini melalui Kas &amp; Pembayaran sebelum
          menjual voucher.
        </p>
      )}
      <button
        type="button"
        onClick={() => setPicking((value) => !value)}
        aria-expanded={picking}
      >
        Pilih customer tersimpan
      </button>
      {picking && (
        <CustomerPicker
          api={api}
          branch={branch}
          selected={customer?.id}
          onSelect={(value) => {
            setCustomer(value);
            setName(value.name);
            setPhone(value.phone);
            setPicking(false);
          }}
        />
      )}
      {customer && (
        <div className="hint">
          Customer #{customer.id} · {customer.name}
          <button
            type="button"
            onClick={() => {
              setCustomer(null);
              setName("");
              setPhone("");
            }}
          >
            Gunakan customer baru
          </button>
        </div>
      )}
      <div className="form-grid">
        <label>
          Nama pembeli
          <input
            name="customer"
            value={name}
            onChange={(event) => setName(event.target.value)}
            readOnly={Boolean(customer)}
            required
            maxLength={160}
          />
        </label>
        <label>
          Nomor telepon (opsional)
          <input
            name="phone"
            type="tel"
            value={phone}
            onChange={(event) => setPhone(event.target.value)}
            readOnly={Boolean(customer)}
            maxLength={40}
          />
        </label>
      </div>
      <label>
        Harga / nilai Gift Voucher (Rp)
        <input
          name="amount"
          type="number"
          min="1"
          max="1000000000"
          step="1"
          required
          value={amount}
          onChange={(event) => setAmount(event.target.value)}
          placeholder="Masukkan nominal"
        />
      </label>
      <label>
        Berlaku sampai
        <input name="expires_on" type="date" value={expires} min={today} required onChange={(event) => setExpires(event.target.value)} />
        <small>Default akhir bulan keenam setelah pembelian. Berlaku hingga pukul 23.59 WIB.</small>
      </label>
      <label>
        Metode pembayaran
        <select
          name="method"
          value={method}
          onChange={(event) => setMethod(event.target.value)}
        >
          {["tunai", "qris", "transfer", "kartu"].map((value) => (
            <option value={value} key={value}>
              {value.toUpperCase()}
            </option>
          ))}
        </select>
      </label>
      {method === "tunai" ? (
        <>
          <label>
            Uang diserahkan (Rp)
            <input
              name="tendered"
              type="number"
              min={Number(amount) || 1}
              max="1000000000"
              step="1"
              value={tendered}
              onChange={(event) => setTendered(event.target.value)}
              required
            />
          </label>
          <div className="summary-row">
            <span>Kembalian</span>
            <strong>
              {money(Math.max(0, Number(tendered) - Number(amount)))}
            </strong>
          </div>
        </>
      ) : (
        <>
          <label>
            Referensi bukti non-tunai
            <input name="reference" required maxLength={160} />
          </label>
          <label className="check">
            <input name="verified" type="checkbox" required />
            Saya sudah memeriksa bukti non-tunai
          </label>
        </>
      )}
      <div className="summary-row">
        <span>Total pembayaran</span>
        <strong className="summary-total">{money(Number(amount))}</strong>
      </div>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <div className="dialog-footer">
        <button type="button" disabled={busy} onClick={cancel}>
          Batal
        </button>
        <button className="primary" disabled={busy || !cashOpen}>
          {busy ? "Menyimpan…" : "Bayar & terbitkan voucher"}
        </button>
      </div>
    </form>
  );
}

export function GiftVoucherReceipt({ voucher, branchName }) {
  return (
    <>
      <VoucherPreview voucher={voucher}/>
      <div className="voucher-validity"><span>Berlaku sampai</span><strong>{voucherDate(voucher.expires_on)} · 23.59 WIB</strong></div>
      <VoucherDownload voucher={voucher} className="primary"/>
      <div className="receipt">
        <h2>KAMALAYA</h2>
        <p>Family Reflexology</p>
        <p>{branchName}</p>
        <hr />
        <h3>GIFT VOUCHER</h3>
        <p className="voucher-code">{voucher.code}</p>
        <p>{voucher.created_at.replace("T", " ")} WIB</p>
        <p>Berlaku sampai {voucherDate(voucher.expires_on)} · 23.59 WIB</p>
        <hr />
        <p>Pembeli: {voucher.customer}</p>
        {voucher.phone && <p>Telepon: {voucher.phone}</p>}
        <p>
          Nilai voucher: <strong>{money(voucher.amount)}</strong>
        </p>
        <p>Pembayaran: {voucher.method.toUpperCase()} · LUNAS</p>
        {voucher.method === "tunai" ? (
          <>
            <p>Uang diserahkan: {money(voucher.tendered)}</p>
            <p>Kembalian: {money(voucher.tendered - voucher.amount)}</p>
          </>
        ) : (
          <p>Referensi: {voucher.reference}</p>
        )}
        <hr />
        <p>Terima kasih atas kunjungan Anda.</p>
      </div>
      <div className="dialog-footer">
        <button className="primary" onClick={() => window.print()}>
          Cetak struk voucher
        </button>
      </div>
    </>
  );
}
