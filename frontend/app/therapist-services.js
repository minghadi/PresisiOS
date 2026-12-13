"use client";

import { useState } from "react";

export default function TherapistServices({
  data,
  branch,
  api,
  editable,
  open,
  close,
  saved,
}) {
  return (
    <section className="panel">
      <div className="panel-head">
        <div>
          <h2>Assignment jasa terapis</h2>
          <small>
            Kasir hanya dapat memilih terapis yang memiliki assignment jasa
            sesuai reservasi.
          </small>
        </div>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Terapis</th>
              <th>Jasa yang dapat dikerjakan</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            {data.queue.map((person) => (
              <tr key={person.id}>
                <td>
                  <strong>{person.name}</strong>
                </td>
                <td>
                  <div className="service-tags">
                    {person.assigned_services
                      ?.filter((service) => !service.deleted_at)
                      .map((service) => (
                        <span className="badge amber" key={service.id}>
                          {service.name} · {service.duration} menit
                          {!service.active && " · Nonaktif"}
                        </span>
                      ))}
                    {!person.assigned_services?.filter(
                      (service) => !service.deleted_at,
                    ).length && <span className="muted">Belum ada jasa</span>}
                  </div>
                </td>
                <td>
                  {editable && (
                    <button
                      className="small"
                      onClick={() =>
                        open({
                          title: `Assignment jasa · ${person.name}`,
                          content: (
                            <AssignmentForm
                              person={person}
                              services={data.services}
                              api={api}
                              branch={branch}
                              cancel={close}
                              saved={() => {
                                close();
                                saved();
                              }}
                            />
                          ),
                        })
                      }
                    >
                      Atur jasa
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {!data.queue.length && (
          <p className="empty">Belum ada terapis aktif di cabang ini.</p>
        )}
      </div>
    </section>
  );
}

function AssignmentForm({ person, services, api, branch, cancel, saved }) {
  const [selected, setSelected] = useState(person.service_ids || []);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const options = [
    ...services,
    ...(person.assigned_services || []).filter(
      (service) => !services.some((item) => item.id === service.id),
    ),
  ].sort((a, b) => a.name.localeCompare(b.name) || a.duration - b.duration);
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    try {
      await api("therapist-services", {
        branch_id: branch,
        therapist_id: person.id,
        version: person.skills_version,
        service_ids: selected,
      });
      saved();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <form className="form-stack" onSubmit={submit}>
      <p>
        Pilih jasa dan durasi yang dapat dikerjakan oleh{" "}
        <strong>{person.name}</strong>.
      </p>
      <div className="assignment-options">
        {options.map((service) => (
          <label className="check" key={service.id}>
            <input
              type="checkbox"
              checked={selected.includes(service.id)}
              disabled={
                busy ||
                (Boolean(service.deleted_at) && !selected.includes(service.id))
              }
              onChange={(event) =>
                setSelected((value) =>
                  event.target.checked
                    ? [...value, service.id]
                    : value.filter((id) => id !== service.id),
                )
              }
            />
            <span>
              {service.name} · {service.duration} menit
              {service.deleted_at
                ? " · Arsip"
                : !service.active
                  ? " · Nonaktif"
                  : ""}
            </span>
          </label>
        ))}
      </div>
      {!options.length && (
        <p>Tambahkan jasa melalui Produk / Jasa terlebih dahulu.</p>
      )}
      <p className="hint">
        Assignment yang masih dibutuhkan reservasi aktif tidak dapat dihapus
        sebelum jadwal dialihkan atau diselesaikan.
      </p>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <div className="dialog-footer">
        <button type="button" disabled={busy} onClick={cancel}>
          Batal
        </button>
        <button className="primary" disabled={busy}>
          {busy ? "Menyimpan…" : "Simpan assignment"}
        </button>
      </div>
    </form>
  );
}
