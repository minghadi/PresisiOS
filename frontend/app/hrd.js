"use client";

import { useEffect, useRef, useState } from "react";
import TherapistCommissions from "./therapist-commissions";

const money = (value) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);
const percent = (value) => `${value / 100}%`;
const dateLabel = (value) =>
  new Intl.DateTimeFormat("id-ID", {
    dateStyle: "medium",
    timeZone: "Asia/Jakarta",
  }).format(new Date(`${value}T00:00:00+07:00`));

function currentMonth(today) {
  const [year, month] = today.split("-").map(Number);
  return {
    from: `${today.slice(0, 7)}-01`,
    to: new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10),
  };
}

export function HrdSettings({ api, branch, today, editable = true }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    setData(null);
    setError("");
    api(`hrd/settings?branch=${branch}`, undefined, controller.signal)
      .then(setData)
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, branch, revision]);
  if (!data)
    return error ? (
      <p className="form-error" role="alert">
        {error}
      </p>
    ) : (
      <p role="status">Memuat pengaturan StaffComm…</p>
    );
  const current =
    data.rates.find((rate) => rate.effective_from <= today) || data.defaults;
  return (
    <div className="stack">
      {revision > 0 && (
        <p className="hint" role="status">
          Tarif StaffComm tersimpan.
        </p>
      )}
      <section className="panel">
        <div className="panel-head">
          <div>
            <h2>Uang harian</h2>
            <small>Berlaku untuk cabang yang dipilih.</small>
          </div>
        </div>
        <div className="panel-body">
          {editable ? (
            <RateForm
              key={`${branch}-${revision}`}
              api={api}
              branch={branch}
              today={today}
              current={current}
              saved={() => setRevision((v) => v + 1)}
            />
          ) : (
            <p>
              Uang harian saat ini:{" "}
              <strong>{money(current.daily_allowance)}</strong>
            </p>
          )}
        </div>
      </section>
      <section className="panel">
        <div className="panel-head">
          <h2>Riwayat tarif StaffComm</h2>
        </div>
        <div className="panel-body">
          <p className="muted">
            Uang harian awal {money(25000)} berlaku sebelum tanggal pengaturan
            pertama. Perhitungan mengikuti tanggal hadir. Komisi setiap terapis
            diatur melalui fitur StaffComm.
          </p>
        </div>
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Berlaku mulai</th>
                <th>Uang harian</th>
                <th>Diatur oleh</th>
              </tr>
            </thead>
            <tbody>
              {data.rates.map((rate) => (
                <tr key={rate.effective_from}>
                  <td>{dateLabel(rate.effective_from)}</td>
                  <td>{money(rate.daily_allowance)}</td>
                  <td>{rate.updated_by_name}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>
    </div>
  );
}

function RateForm({ api, branch, today, current, saved }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    try {
      await api("hrd/settings", {
        branch_id: branch,
        effective_from: values.effective_from,
        daily_allowance: Number(values.daily_allowance),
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
      <div className="form-grid">
        <label>
          Uang harian per hari hadir (Rp)
          <input
            name="daily_allowance"
            type="number"
            min="0"
            max="1000000000"
            step="1"
            defaultValue={current.daily_allowance}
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
        Tanggal berlaku yang sudah tercatat akan diperbarui jika disimpan
        kembali. Memilih tanggal lampau akan menghitung ulang estimasi sejak
        tanggal tersebut.
      </p>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <div>
        <button className="primary" disabled={busy}>
          {busy ? "Menyimpan…" : "Simpan uang harian"}
        </button>
      </div>
    </form>
  );
}

export default function Hrd({ api, branch, today, openSettings, can }) {
  const [tab, setTab] = useState("commission");
  const [period, setPeriod] = useState(() => currentMonth(today));
  const [therapist, setTherapist] = useState("");
  const [report, setReport] = useState(null);
  const [therapistOptions, setTherapistOptions] = useState([]);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);
  const [adding, setAdding] = useState(false);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState("");
  const [notice, setNotice] = useState("");
  const key = useRef(null);
  useEffect(() => {
    if (!period.from || !period.to) return;
    const controller = new AbortController();
    setReport(null);
    setError("");
    const query = new URLSearchParams({
      branch: String(branch),
      from: period.from,
      to: period.to,
      therapist,
    });
    api(`hrd?${query}`, undefined, controller.signal)
      .then((result) => {
        setReport(result);
        setTherapistOptions(result.therapists);
      })
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, branch, period.from, period.to, therapist, revision]);

  async function addViolation(event) {
    event.preventDefault();
    setBusy(true);
    setFormError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    key.current ||= crypto.randomUUID();
    try {
      await api("hrd/violations", {
        ...values,
        request_key: key.current,
        branch_id: branch,
        employee_id: Number(values.employee_id),
        amount: Number(values.amount),
      });
      key.current = null;
      setAdding(false);
      setRevision((v) => v + 1);
      setNotice(
        values.occurred_on < period.from || values.occurred_on > period.to
          ? "Catatan tersimpan. Tanggal kejadian berada di luar periode yang sedang ditampilkan."
          : "Catatan pelanggaran dan denda tersimpan.",
      );
    } catch (e) {
      setFormError(e.message);
    } finally {
      setBusy(false);
    }
  }

  const totals = report?.summaries.reduce(
    (sum, item) => ({
      commission: sum.commission + item.commission,
      daily: sum.daily + item.daily_allowance,
      fines: sum.fines + item.fines,
      total: sum.total + item.estimated_total,
    }),
    { commission: 0, daily: 0, fines: 0, total: 0 },
  );
  return (
    <div className="stack hrd">
      <nav className="settings-nav" aria-label="Bagian StaffComm">
        <button
          className={tab === "commission" ? "active" : ""}
          aria-current={tab === "commission" ? "page" : undefined}
          onClick={() => setTab("commission")}
        >
          Perhitungan Komisi
        </button>
        <button
          disabled={!can("hrd_violations")}
          className={tab === "violations" ? "active" : ""}
          aria-current={tab === "violations" ? "page" : undefined}
          onClick={() => setTab("violations")}
        >
          Pelanggaran & Denda
        </button>
      </nav>
      <section className="panel">
        <div className="panel-body hrd-filters">
          <label>
            Dari tanggal
            <input
              type="date"
              value={period.from}
              required
              max={period.to || undefined}
              onChange={(e) => {
                if (e.target.value)
                  setPeriod((p) => ({ ...p, from: e.target.value }));
              }}
            />
          </label>
          <label>
            Sampai tanggal
            <input
              type="date"
              value={period.to}
              required
              min={period.from || undefined}
              onChange={(e) => {
                if (e.target.value)
                  setPeriod((p) => ({ ...p, to: e.target.value }));
              }}
            />
          </label>
          {tab === "commission" && (
            <label>
              Terapis
              <select
                value={therapist}
                onChange={(e) => setTherapist(e.target.value)}
              >
                <option value="">Semua terapis</option>
                {therapistOptions.map((person) => (
                  <option key={person.id} value={person.id}>
                    {person.name}
                    {person.active ? "" : " (Nonaktif)"}
                  </option>
                ))}
              </select>
            </label>
          )}
          <button onClick={() => setPeriod(currentMonth(today))}>
            Bulan ini
          </button>
        </div>
      </section>
      {notice && (
        <p className="hint" role="status">
          {notice}
        </p>
      )}
      {error && (
        <div className="form-error" role="alert">
          {error}
          <button className="small" onClick={() => setRevision((v) => v + 1)}>
            Coba lagi
          </button>
        </div>
      )}
      {!report && !error && <p role="status">Memuat data StaffComm…</p>}
      {report && tab === "commission" && (
        <>
          <TherapistCommissions
            editable={can("hrd_commissions", 2)}
            key={branch}
            api={api}
            branch={branch}
            today={today}
            therapists={report.therapists}
            history={report.commission_history}
            saved={() => {
              setNotice("Komisi terapis tersimpan.");
              setRevision((value) => value + 1);
            }}
          />
          <div className="stats">
            {[
              ["Komisi treatment", totals.commission],
              ["Uang harian", totals.daily],
              ["Denda periode ini", totals.fines],
              ["Estimasi penerimaan", totals.total],
            ].map(([label, value]) => (
              <div className="stat" key={label}>
                <div className="stat-top">{label}</div>
                <strong>{money(value)}</strong>
              </div>
            ))}
          </div>
          <section className="panel">
            <div className="panel-head">
              <div>
                <h2>Komisi terapis</h2>
                <small>
                  Treatment selesai dan lunas. Komisi dihitung dari harga awal
                  transaksi, termasuk Add On, sebelum diskon.
                </small>
              </div>
              <button
                className="small"
                disabled={!openSettings}
                onClick={openSettings}
              >
                Atur uang harian
              </button>
            </div>
            <div className="panel-body">
              <p className="muted">
                Uang harian dihitung satu kali per tanggal hadir. Estimasi
                penerimaan adalah komisi ditambah uang harian, dikurangi denda
                pada periode yang dipilih.
              </p>
            </div>
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Terapis</th>
                    <th>Treatment</th>
                    <th>Dasar komisi</th>
                    <th>Komisi</th>
                    <th>Hari hadir</th>
                    <th>Uang harian</th>
                    <th>Denda</th>
                    <th>Estimasi penerimaan</th>
                  </tr>
                </thead>
                <tbody>
                  {report.summaries.map((item) => (
                    <tr key={item.therapist.id}>
                      <td>{item.therapist.name}</td>
                      <td>{item.treatment_count}</td>
                      <td>{money(item.basis_amount)}</td>
                      <td>{money(item.commission)}</td>
                      <td>{item.attendance_days}</td>
                      <td>{money(item.daily_allowance)}</td>
                      <td>{money(item.fines)}</td>
                      <td>
                        <strong>{money(item.estimated_total)}</strong>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {!report.summaries.length && (
              <div className="empty">Belum ada terapis di cabang ini.</div>
            )}
          </section>
          {report.summaries.map((item) => (
            <details className="panel hrd-detail" key={item.therapist.id}>
              <summary>
                Rincian {item.therapist.name} · {money(item.estimated_total)}
              </summary>
              <div className="panel-body">
                <h3>Treatment selesai dan lunas</h3>
              </div>
              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>Transaksi</th>
                      <th>Selesai</th>
                      <th>Layanan</th>
                      <th>Dasar komisi sebelum diskon</th>
                      <th>Tarif komisi</th>
                      <th>Komisi</th>
                    </tr>
                  </thead>
                  <tbody>
                    {item.treatments.map((t) => (
                      <tr key={t.id}>
                        <td>
                          #{t.id} · {t.customer}
                        </td>
                        <td>{dateLabel(t.actual_end.slice(0, 10))}</td>
                        <td>{t.service_name}{t.addons?.map(line=><small key={line.service_id}>Add On · {line.name} × {line.quantity}</small>)}</td>
                        <td>{money(t.basis_amount)}<small>Dibayar {money(t.amount)}</small></td>
                        <td>{percent(t.commission_basis_points)}</td>
                        <td>{money(t.commission)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="panel-body">
                <h3>Kehadiran & uang harian</h3>
                <div className="hrd-attendance">
                  {item.attendance.length ? (
                    item.attendance.map((a) => (
                      <span key={a.day}>
                        {dateLabel(a.day)} · {money(a.allowance)}
                      </span>
                    ))
                  ) : (
                    <p className="muted">
                      Belum ada kehadiran pada periode ini.
                    </p>
                  )}
                </div>
                <h3>Denda</h3>
                {item.violations.length ? (
                  item.violations.map((v) => (
                    <div className="summary-row" key={v.id}>
                      <span>
                        {dateLabel(v.occurred_on)} · {v.description}
                      </span>
                      <strong>{money(v.amount)}</strong>
                    </div>
                  ))
                ) : (
                  <p className="muted">Tidak ada denda pada periode ini.</p>
                )}
              </div>
            </details>
          ))}
        </>
      )}
      {report && can("hrd_violations") && tab === "violations" && (
        <>
          <div className="hrd-violations-heading">
            <p>
              {report.violations.length} catatan · Total denda{" "}
              <strong>
                {money(report.violations.reduce((sum, v) => sum + v.amount, 0))}
              </strong>
            </p>
            <button
              className="primary"
              disabled={adding || !can("hrd_violations", 2)}
              onClick={() => {
                key.current = null;
                setFormError("");
                setAdding(true);
              }}
            >
              Tambah catatan
            </button>
          </div>
          {adding && can("hrd_violations", 2) && (
            <section className="panel">
              <div className="panel-head">
                <h2>Catat pelanggaran & denda</h2>
              </div>
              <form className="panel-body form-stack" onSubmit={addViolation}>
                <div className="form-grid">
                  <label>
                    Pegawai
                    <select name="employee_id" defaultValue="" required>
                      <option value="" disabled>
                        Pilih pegawai
                      </option>
                      {report.employees.map((person) => (
                        <option key={person.id} value={person.id}>
                          {person.name} · {person.role}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Tanggal kejadian
                    <input
                      name="occurred_on"
                      type="date"
                      defaultValue={today}
                      required
                    />
                  </label>
                  <label className="full">
                    Catatan pelanggaran
                    <textarea name="description" maxLength={2000} required />
                  </label>
                  <label>
                    Nominal denda (Rp)
                    <input
                      name="amount"
                      type="number"
                      min="0"
                      max="1000000000"
                      step="1"
                      defaultValue="0"
                      required
                    />
                  </label>
                </div>
                {formError && (
                  <p className="form-error" role="alert">
                    {formError}
                  </p>
                )}
                <div className="actions">
                  <button className="primary" disabled={busy}>
                    {busy ? "Menyimpan…" : "Simpan catatan"}
                  </button>
                  <button
                    type="button"
                    disabled={busy}
                    onClick={() => setAdding(false)}
                  >
                    Batal
                  </button>
                </div>
              </form>
            </section>
          )}
          <section className="panel">
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Tanggal kejadian</th>
                    <th>Pegawai</th>
                    <th>Pelanggaran</th>
                    <th>Denda</th>
                    <th>Dicatat oleh</th>
                  </tr>
                </thead>
                <tbody>
                  {report.violations.map((v) => (
                    <tr key={v.id}>
                      <td>{dateLabel(v.occurred_on)}</td>
                      <td>
                        {v.employee_name}
                        <small>{v.employee_role}</small>
                      </td>
                      <td className="hrd-description">{v.description}</td>
                      <td>{money(v.amount)}</td>
                      <td>
                        {v.created_by_name}
                        <small>{v.created_at.slice(0, 10)}</small>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {!report.violations.length && (
              <div className="empty">
                Belum ada pelanggaran pada periode ini.
              </div>
            )}
          </section>
        </>
      )}
    </div>
  );
}
