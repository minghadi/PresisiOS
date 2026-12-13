"use client";

import { useEffect, useState } from "react";

const levels = [
  [0, "Tanpa akses"],
  [1, "Lihat"],
  [2, "Kelola"],
];

export default function AccessSettings({ api, saved }) {
  const [data, setData] = useState(null);
  const [values, setValues] = useState(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [reload, setReload] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    api("access", undefined, controller.signal)
      .then((result) => {
        setData(result);
        setValues(result.values);
        setError("");
      })
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, reload]);
  const dirty = data && JSON.stringify(values) !== JSON.stringify(data.values);
  async function save(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await api("access", { revision: data.revision, values });
      setData(result);
      setValues(result.values);
      setNotice(
        "Alokasi akses tersimpan dan langsung berlaku untuk semua pengguna.",
      );
      saved();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <section className="panel access-settings">
      <div className="panel-head">
        <div>
          <h2>Alokasi akses role</h2>
          <small>
            Pengaturan berlaku untuk seluruh cabang. Pengguna tetap mengikuti
            batas cabangnya.
          </small>
        </div>
      </div>
      <div className="panel-body">
        <p>
          <strong>Lihat</strong> untuk membuka data. <strong>Kelola</strong>{" "}
          untuk menambah atau mengubah data. Pengaturan komisi dan denda juga
          memerlukan akses StaffComm.
        </p>
        <p className="hint">
          Akses Owner, pengaturan akses, dan backup seluruh database dilindungi.
          Perubahan akses dicatat di Riwayat aktivitas.
        </p>
        {error && (
          <div className="form-error" role="alert">
            {error}{" "}
            <button
              type="button"
              disabled={busy}
              onClick={() => setReload((v) => v + 1)}
            >
              Muat ulang tabel
            </button>
          </div>
        )}
        {notice && (
          <p role="status" className="hint">
            {notice}
          </p>
        )}
      </div>
      {!data ? (
        <p className="panel-body" role="status">
          Memuat tabel akses…
        </p>
      ) : (
        <form onSubmit={save}>
          <div className="table-wrap">
            <table className="access-table">
              <thead>
                <tr>
                  <th scope="col">Fitur</th>
                  {Object.entries(data.roles).map(([role, label]) => (
                    <th scope="col" key={role}>
                      {label}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {data.features.map((feature) => (
                  <tr key={feature.id}>
                    <th scope="row">{feature.label}</th>
                    {Object.entries(data.roles).map(([role, label]) => {
                      const locked =
                        role === "owner" ||
                        ["access", "backup"].includes(feature.id);
                      return (
                        <td key={role}>
                          <select
                            aria-label={`${feature.label} — ${label}`}
                            value={values[role][feature.id]}
                            disabled={locked || busy}
                            onChange={(event) => {
                              const level = Number(event.target.value);
                              setValues((v) => ({
                                ...v,
                                [role]: { ...v[role], [feature.id]: level },
                              }));
                              setNotice("");
                            }}
                          >
                            {levels.map(([level, text]) => (
                              <option key={level} value={level}>
                                {text}
                              </option>
                            ))}
                          </select>
                        </td>
                      );
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="access-footer">
            <span>
              {dirty
                ? "Ada perubahan yang belum disimpan."
                : "Semua pengaturan tersimpan."}
            </span>
            <div className="actions">
              <button
                type="button"
                disabled={busy || !dirty}
                onClick={() => {
                  setValues(data.values);
                  setError("");
                }}
              >
                Batalkan perubahan
              </button>
              <button className="primary" disabled={busy || !dirty}>
                {busy ? "Menyimpan…" : "Simpan alokasi akses"}
              </button>
            </div>
          </div>
        </form>
      )}
    </section>
  );
}
