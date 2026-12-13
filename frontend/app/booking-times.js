"use client";

import { useState } from "react";

export function formatClockInput(value) {
  const digits = value.replace(/\D/g, "").slice(0, 4);
  return digits.length > 2 ? `${digits.slice(0, 2)}:${digits.slice(2)}` : digits;
}

const fields = [
  ["customer_arrived_at", "arrival_time", "Datang", "arrive"],
  ["actual_start", "start_time", "Mulai", "start"],
  ["actual_end", "finish_time", "Selesai", "finish"],
];
export default function BookingTimes({ booking, clock, editable, canAct, api, action, saved }) {
  const [values, setValues] = useState(() => Object.fromEntries(fields.map(([column, input]) => [input, (booking[column] || clock).slice(11, 16)])));
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const recorded = fields.some(([column]) => booking[column]);
  async function save(event) {
    event.preventDefault();
    setBusy(true); setError("");
    try {
      await api(`bookings/${booking.id}/times`, {
        ...values,
        original_times: Object.fromEntries(fields.map(([column]) => [column, booking[column] ?? null])),
      });
      saved();
    } catch (e) { setError(e.message); }
    finally { setBusy(false); }
  }
  return (
    <form className="booking-time-editor" onSubmit={save}>
      <h3>Jam pelayanan <small>24 jam · WIB</small></h3>
      <div className="booking-time-grid">
        {fields.map(([column, input, label, kind]) => {
          const allowed = kind === "arrive" ? booking.status === "menunggu" && !booking.customer_arrived_at
            : kind === "start" ? booking.status === "menunggu" && Boolean(booking.customer_arrived_at)
            : booking.status === "berlangsung";
          return <div className="booking-time-field" key={column}>
            <label>{label} (HH:MM)
              <input name={input} aria-label={`Jam ${label.toLowerCase()}`} value={values[input]} readOnly={!editable} required
                inputMode="numeric" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" maxLength={5} placeholder="HH:MM"
                onChange={(e) => setValues((old) => ({ ...old, [input]: formatClockInput(e.target.value) }))} />
            </label>
            <small>{booking[column] ? "Sudah tercatat" : "Belum tercatat"}</small>
            <button type="button" disabled={busy || !canAct || !allowed}
              onClick={() => action(kind, editable ? values[input] : undefined)}>{label}</button>
          </div>;
        })}
      </div>
      <p className="hint">Jam kosong disiapkan ke jam saat ini. Tekan Datang, Mulai, atau Selesai untuk mencatat kejadian. Simpan perubahan untuk mengoreksi jam yang sudah tercatat.</p>
      {error && <p role="alert" className="form-error">{error}</p>}
      {editable && <button disabled={busy || !recorded} type="submit">{busy ? "Menyimpan…" : "Simpan perubahan jam"}</button>}
    </form>
  );
}
