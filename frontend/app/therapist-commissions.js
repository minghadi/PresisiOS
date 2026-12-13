"use client";

import { useState } from "react";

export default function TherapistCommissions({
  api,
  branch,
  today,
  therapists,
  history,
  saved,
  editable = true,
}) {
  const [editing, setEditing] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault();
    const values = Object.fromEntries(new FormData(event.currentTarget));
    setBusy(true);
    setError("");
    try {
      await api("hrd/commissions", {
        branch_id: branch,
        therapist_id: editing.id,
        commission_basis_points: Math.round(Number(values.commission) * 100),
        effective_from: values.effective_from,
      });
      setEditing(null);
      saved();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <section className="panel">
      <div className="panel-head">
        <div>
          <h2>Komisi per terapis</h2>
          <small>
            Komisi personal terapis · Dikelola melalui StaffComm sesuai alokasi akses
            role.
          </small>
        </div>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Terapis</th>
              <th>Komisi saat ini</th>
              <th>Status</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            {therapists.map((person) => (
              <tr key={person.id}>
                <td>{person.name}</td>
                <td>{person.commission_basis_points / 100}%</td>
                <td>{person.active ? "Aktif" : "Nonaktif"}</td>
                <td>
                  <button
                    className="small"
                    disabled={busy || !editable}
                    onClick={() => {
                      setEditing(person);
                      setError("");
                    }}
                  >
                    Edit komisi
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {!therapists.length && (
        <div className="empty">Belum ada terapis di cabang ini.</div>
      )}
      {editing && editable && (
        <form
          className="panel-body form-stack"
          onSubmit={submit}
          key={editing.id}
        >
          <h3>Edit komisi · {editing.name}</h3>
          <div className="form-grid">
            <label>
              Komisi terapis (%)
              <input
                name="commission"
                type="number"
                min="0"
                max="100"
                step="0.01"
                defaultValue={editing.commission_basis_points / 100}
                required
              />
            </label>
            <label>
              Berlaku mulai tanggal
              <input
                name="effective_from"
                type="date"
                defaultValue={today}
                required
              />
            </label>
          </div>
          <p className="muted">
            Komisi dihitung dari pembayaran treatment yang selesai pada atau
            setelah tanggal berlaku. Tarif awal 25%. Tanggal lampau menghitung
            ulang estimasi sejak tanggal tersebut; tanggal sebelumnya mengikuti
            riwayat komisi.
          </p>
          {error && (
            <p className="form-error" role="alert">
              {error}
            </p>
          )}
          <div className="actions">
            <button className="primary" disabled={busy}>
              {busy ? "Menyimpan…" : "Simpan komisi"}
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => setEditing(null)}
            >
              Batal
            </button>
          </div>
        </form>
      )}
      {history?.length > 0 && (
        <details className="hrd-detail">
          <summary>Riwayat komisi per terapis</summary>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Terapis</th>
                  <th>Berlaku mulai</th>
                  <th>Komisi</th>
                  <th>Diatur oleh</th>
                </tr>
              </thead>
              <tbody>
                {history.map((rate) => (
                  <tr key={`${rate.user_id}-${rate.effective_from}`}>
                    <td>{rate.therapist_name}</td>
                    <td>{rate.effective_from}</td>
                    <td>{rate.commission_basis_points / 100}%</td>
                    <td>{rate.updated_by_name}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </details>
      )}
    </section>
  );
}
