"use client";

import { useState } from "react";

export function formatClockInput(value) {
  const digits = value.replace(/\D/g, "").slice(0, 4);
  return digits.length > 2 ? `${digits.slice(0, 2)}:${digits.slice(2)}` : digits;
}

const fields = [
  ["customer_arrived_at", "arrival_time", "Datang", "arrive"],
  ["wash_at", "wash_time", "Cuci", "wash"],
  ["actual_start", "start_time", "Mulai", "start"],
  ["actual_end", "finish_time", "Selesai", "finish"],
];
export default function BookingTimes({ booking, clock, editable, canAct, canAssign, therapists = [], api, action, saved }) {
  const [initial] = useState(() => Object.fromEntries(fields.map(([column, input]) => [input, (booking[column] || clock).slice(11, 16)])));
  const [values, setValues] = useState(initial);
  const originalTherapist = String(booking.therapist_id ?? "");
  const [therapist, setTherapist] = useState(originalTherapist);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const eligible = therapists.filter((person) => person.active && person.branch_id === booking.branch_id && person.service_ids?.includes(booking.service_id));
  const assignmentChanged = canAssign && therapist !== originalTherapist;
  const dirty = Object.fromEntries(Object.entries(values).filter(([key,value]) => value !== initial[key]));
  async function save(event) {
    event.preventDefault();
    setBusy(true); setError("");
    try {
      const assignment = assignmentChanged ? { therapist_id: therapist === "" ? null : Number(therapist), original_therapist_id: booking.therapist_id ?? null, original_status: booking.status } : {};
      if (assignmentChanged && (!editable || !Object.keys(dirty).length)) await api(`bookings/${booking.id}/therapist`, assignment);
      else await api(`bookings/${booking.id}/times`, {
        ...(assignmentChanged ? dirty : values), ...assignment,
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
            : kind === "wash" ? editable
            : kind === "start" ? booking.status === "menunggu" && Boolean(booking.customer_arrived_at)
            : booking.status === "berlangsung";
          return <div className="booking-time-field" key={column}>
            <label>{label} (HH:MM)
              <input name={input} aria-label={`Jam ${label.toLowerCase()}`} value={values[input]} readOnly={!editable}
                inputMode="numeric" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" maxLength={5} placeholder="HH:MM"
                onChange={(e) => setValues((old) => ({ ...old, [input]: formatClockInput(e.target.value) }))} />
            </label>
            <small>{booking[column] ? "Sudah tercatat" : "Belum tercatat"}</small>
            <button type="button" disabled={busy || !canAct || !allowed}
              onClick={() => action(kind, editable ? values[input] : undefined)}>{label}</button>
          </div>;
        })}
      </div>
      <p className="hint">Format 24 jam · WIB. Jam dapat diisi bebas, termasuk masa lalu atau masa depan, pada tanggal kunjungan. Menyimpan jam tidak mengubah status reservasi. Setiap perubahan dicatat di riwayat aktivitas.</p>
      <div className="booking-therapist-editor">
        <h3>Alokasi terapis</h3>
        {canAssign ? <label>Terapis
          <select name="therapist_id" aria-label="Alokasi terapis" value={therapist} onChange={(event) => setTherapist(event.target.value)} disabled={busy} required={!["menunggu","dibatalkan"].includes(booking.status)}>
            {["menunggu","dibatalkan"].includes(booking.status) && <option value="">Giliran otomatis saat mulai</option>}
            {!["menunggu","dibatalkan"].includes(booking.status) && !originalTherapist && <option value="" disabled>Pilih terapis</option>}
            {originalTherapist && !eligible.some((person) => String(person.id) === originalTherapist) && <option value={originalTherapist}>{booking.therapist || "Terapis saat ini"} (alokasi saat ini)</option>}
            {eligible.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </select>
        </label> : <p>{booking.therapist || "Giliran otomatis saat mulai"}</p>}
        <small>Pilihan mengikuti kompetensi jasa di cabang ini. Perubahan alokasi tersimpan dalam log.</small>
        {booking.status === "selesai" && canAssign && <small>Terapis yang dipilih menjadi dasar perhitungan komisi treatment ini.</small>}
      </div>
      {error && <p role="alert" className="form-error">{error}</p>}
      {(editable || canAssign) && <button disabled={busy || (!editable && !assignmentChanged)} type="submit">{busy ? "Menyimpan…" : "Simpan perubahan"}</button>}
    </form>
  );
}
