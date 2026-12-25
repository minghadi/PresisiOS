"use client";

import { useEffect, useId, useState } from "react";
import { Icon } from "./icons";
import { voucherDate } from "./voucher-download";
import {WhatsAppMessages} from "./whatsapp";
import CustomerPhoneInput from "./customer-phone-input";
import CustomerImport from "./customer-import";

const money = (value) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);
const dateTime = (value) =>
  value
    ? new Intl.DateTimeFormat("id-ID", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Jakarta",
      }).format(new Date(`${value}+07:00`))
    : "—";

export function CustomerPicker({ api, branch, selected, onSelect }) {
  const inputId = useId();
  const [query, setQuery] = useState("");
  const [result, setResult] = useState(null);
  const [error, setError] = useState("");
  useEffect(() => {
    const controller = new AbortController();
    const timer = setTimeout(() => {
      api(
        `customers?branch=${branch}&q=${encodeURIComponent(query)}`,
        undefined,
        controller.signal,
      )
        .then(setResult)
        .catch((e) => {
          if (e.name !== "AbortError") setError(e.message);
        });
    }, 250);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [api, branch, query]);
  return (
    <div className="customer-search">
      <label htmlFor={inputId}>Cari nama atau nomor telepon</label>
      <div className="customer-search-input">
        <Icon name="search" />
        <input
          id={inputId}
          type="search"
          placeholder="Nama, 0812…, atau +62…"
          maxLength={160}
          value={query}
          onChange={(e) => {
            setQuery(e.target.value);
            setResult(null);
            setError("");
          }}
        />
      </div>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      {!result && !error && (
        <p className="muted" role="status">
          Mencari customer…
        </p>
      )}
      {result && (
        <>
          <p className="muted customer-result-count" role="status">
            {result.items.length} customer
            {result.has_more
              ? "+ · Persempit pencarian untuk hasil lainnya."
              : " ditemukan"}
          </p>
          <div
            className="customer-results"
            aria-label="Hasil pencarian customer"
          >
            {result.items.map((customer) => (
              <button
                type="button"
                key={customer.id}
                className={`customer-result ${selected === customer.id ? "active" : ""}`}
                aria-pressed={selected === customer.id}
                onClick={() => onSelect(customer)}
              >
                <span className="customer-avatar" aria-hidden="true">
                  {customer.name.trim().slice(0, 1).toUpperCase()}
                </span>
                <span className="customer-result-info">
                  <strong>{customer.name}</strong>
                  <small>{customer.phone || "Nomor telepon belum diisi"}</small>
                  <small>{customer.visit_count} kunjungan selesai</small>
                </span>
                <Icon name="arrow" />
              </button>
            ))}
            {result.items.length === 0 && (
              <div className="customer-empty">
                <Icon name="users" />
                <strong>Customer belum ditemukan</strong>
                <span>
                  Coba nama atau nomor lain. Customer baru juga tersimpan saat
                  membuat transaksi.
                </span>
              </div>
            )}
          </div>
        </>
      )}
    </div>
  );
}

export default function Customers({ api, branch, branchName, editable = true,initialCustomer=null,canWhatsApp=false }) {
  const [selected, setSelected] = useState(initialCustomer);
  useEffect(()=>{if(initialCustomer)setSelected(initialCustomer);},[initialCustomer]);
  const [creating, setCreating] = useState(false);
  const [importing, setImporting] = useState(false);
  const [revision, setRevision] = useState(0);
  return (
    <div className="stack">
      <div className="customer-intro">
        <div>
          <span className="eyebrow">CUSTOMER RELATIONSHIP</span>
          <h2>Kenali setiap kunjungan.</h2>
          <p className="muted">
            Riwayat treatment dan perhatian personal, dalam satu profil.
          </p>
        </div>
        <div className="actions"><button
          className="primary"
          disabled={!editable}
          onClick={() => { setCreating(value => !value); setImporting(false); }}
          aria-expanded={creating}
        >
          <Icon name="plus" />
          Tambah customer
        </button>
        <button disabled={!editable} onClick={() => { setImporting(value => !value); setCreating(false); }} aria-expanded={importing}>Import Google CSV</button></div>
      </div>
      {importing && editable && <CustomerImport key={branch} api={api} branch={branch} branchName={branchName}
        close={() => setImporting(false)} imported={id => { if (id) setSelected(id); setRevision(value => value + 1); }} />}
      {creating && editable && (
        <CreateCustomer
          api={api}
          branch={branch}
          saved={(id) => {
            setSelected(id);
            setCreating(false);
            setRevision((value) => value + 1);
          }}
          cancel={() => setCreating(false)}
        />
      )}
      <div className="customer-layout">
        <section className="panel customer-directory">
          <div className="panel-head">
            <div>
              <h2>Direktori customer</h2>
              <small>Data cabang yang dipilih</small>
            </div>
            <Icon name="users" />
          </div>
          <div className="panel-body">
            <CustomerPicker
              key={revision}
              api={api}
              branch={branch}
              selected={selected}
              onSelect={(customer) => setSelected(customer.id)}
            />
          </div>
        </section>
        {selected ? (
          <CustomerProfile
            key={selected}
            api={api}
            id={selected}
            editable={editable}
            canWhatsApp={canWhatsApp}
          />
        ) : (
          <section className="panel customer-welcome">
            <div className="customer-welcome-icon">
              <Icon name="users" />
            </div>
            <h2>Setiap customer punya cerita</h2>
            <p>
              Pilih customer untuk melihat treatment, biaya, terapis, dan
              catatan kunjungannya.
            </p>
            <span className="customer-log-hint">
              <Icon name="shield" />
              Perubahan catatan tersimpan beserta nama staff dan waktunya.
            </span>
          </section>
        )}
      </div>
    </div>
  );
}

function CreateCustomer({ api, branch, saved, cancel }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      const result = await api("customers", { ...form, branch_id: branch });
      saved(result.id);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <section className="panel">
      <div className="panel-head">
        <h2>Customer baru</h2>
      </div>
      <form className="panel-body form-stack" onSubmit={submit}>
        <div className="form-grid">
          <label>
            Nama customer
            <input name="name" required maxLength={160} autoComplete="name" />
          </label>
          <CustomerPhoneInput />
        </div>
        <p className="muted">
          Gunakan nomor telepon agar kunjungan berikutnya mudah dikenali. Untuk
          customer tanpa nomor, pilih profil tersimpan saat membuat transaksi.
        </p>
        {error && (
          <p className="form-error" role="alert">
            {error}
          </p>
        )}
        <div className="actions">
          <button className="primary" disabled={busy}>
            {busy ? "Menyimpan…" : "Simpan customer"}
          </button>
          <button type="button" onClick={cancel} disabled={busy}>
            Batal
          </button>
        </div>
      </form>
    </section>
  );
}

function CustomerProfile({ api, id, editable,canWhatsApp=false }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    setError("");
    api(`customers/${id}`, undefined, controller.signal)
      .then(setData)
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, id, revision]);
  if (!data)
    return (
      <section className="panel panel-body">
        {error ? (
          <p className="form-error" role="alert">
            {error}
          </p>
        ) : (
          <p role="status">Memuat profil customer…</p>
        )}
      </section>
    );
  const updated = (booking, note) =>
    setData((previous) =>
      booking === null
        ? { ...previous, note }
        : {
            ...previous,
            visits: previous.visits.map((visit) =>
              visit.id === booking
                ? {
                    ...visit,
                    note_body: note.body,
                    note_revision: note.revision,
                    note_actor: note.actor_name,
                    note_updated_at: note.created_at,
                  }
                : visit,
            ),
          },
    );
  return (
    <div className="stack customer-profile">
      <section className="panel">
        <div className="customer-profile-head">
          <span className="customer-avatar large" aria-hidden="true">
            {data.customer.name.trim().slice(0, 1).toUpperCase()}
          </span>
          <div>
            <span className="eyebrow">CUSTOMER #{id}</span>
            <h2>{data.customer.name}</h2>
            <p>{data.customer.phone || "Nomor telepon belum diisi"}</p>
          </div>
        </div>
        <div className="customer-metrics">
          <div>
            <small>Kunjungan selesai</small>
            <strong>
              {data.summary.visits}
              <span> kunjungan</span>
            </strong>
          </div>
          <div>
            <small>Total pembayaran</small>
            <strong>{money(data.summary.paid)}</strong>
          </div>
        </div>
        <div className="panel-body customer-profile-note">
          <NoteEditor
            editable={editable}
            key={`profile-${data.note.revision}`}
            api={api}
            customer={id}
            booking={null}
            title="Catatan khusus customer"
            note={data.note}
            saved={(note) => updated(null, note)}
            reload={() => setRevision((v) => v + 1)}
          />
        </div>
      </section>
      {canWhatsApp && <WhatsAppMessages key={`wa-${id}`} api={api} branch={data.customer.branch_id} customer={id} compact/>}
      {data.vouchers?.length > 0 && (
        <section className="panel">
          <div className="panel-head">
            <div>
              <h2>Pembelian Gift Voucher</h2>
              <small>{data.vouchers.length} voucher tercatat</small>
            </div>
            <Icon name="gift" />
          </div>
          <div className="panel-body">
            {data.vouchers.map((voucher) => (
              <div className="summary-row" key={voucher.id}>
                <div>
                  <strong className="voucher-code">{voucher.code}</strong>
                  <small>
                    {dateTime(voucher.created_at)} WIB ·{" "}
                    {voucher.method.toUpperCase()} · Lunas
                  </small>
                  <small>Berlaku sampai {voucherDate(voucher.expires_on)} · 23.59 WIB</small>
                </div>
                <strong>{money(voucher.amount)}</strong>
              </div>
            ))}
          </div>
        </section>
      )}
      <section className="panel">
        <div className="panel-head">
          <div>
            <h2>Riwayat kunjungan</h2>
            <small>
              Seluruh tanggal · {data.visits.length} treatment dan reservasi
              tercatat
            </small>
          </div>
          <Icon name="calendar" />
        </div>
        {data.visits.length ? (
          <div className="customer-visits">
            {data.visits.map((visit) => (
              <article className="customer-visit" key={visit.id}>
                <div className="customer-visit-heading">
                  <div>
                    <span className="eyebrow">
                      KUNJUNGAN #{visit.id} ·{" "}
                      {dateTime(visit.actual_start || visit.planned)} WIB
                    </span>
                    <h3>
                      {visit.service_name} <span>· {visit.duration} menit</span>
                    </h3>
                    {visit.addons?.map(line=><p key={line.service_id} className="muted">Add On · {line.name} × {line.quantity} · {money(line.unit_price*line.quantity)}</p>)}
                  </div>
                  <span
                    className={`badge ${visit.status === "selesai" ? "green" : visit.status === "dibatalkan" ? "red" : "amber"}`}
                  >
                    {visit.status}
                  </span>
                </div>
                <dl className="customer-visit-facts">
                  <div>
                    <dt>Datang</dt>
                    <dd>{dateTime(visit.customer_arrived_at)}</dd>
                  </div>
                  <div>
                    <dt>Cuci</dt>
                    <dd>{dateTime(visit.wash_at)}</dd>
                  </div>
                  <div>
                    <dt>Mulai terapi</dt>
                    <dd>{dateTime(visit.actual_start)}</dd>
                  </div>
                  <div>
                    <dt>Selesai terapi</dt>
                    <dd>{dateTime(visit.actual_end)}</dd>
                  </div>
                  <div>
                    <dt>Terapis</dt>
                    <dd>{visit.therapist || "Belum dialokasikan"}</dd>
                  </div>
                  <div>
                    <dt>Biaya treatment</dt>
                    <dd>{money(visit.price)}</dd>
                  </div>
                  <div>
                    <dt>Diskon</dt>
                    <dd>{money(visit.discount)}</dd>
                  </div>
                  <div>
                    <dt>Total tagihan</dt>
                    <dd>{money(visit.total)}</dd>
                  </div>
                </dl>
                <p className="customer-payment">
                  <Icon name="wallet" />
                  {visit.paid !== null
                    ? `Dibayar ${money(visit.paid)} · ${visit.method}${visit.status === "dibatalkan" ? " · transaksi dibatalkan" : ""}`
                    : "Belum ada pembayaran"}
                </p>
                <NoteEditor
                  editable={editable}
                  key={`${visit.id}-${visit.note_revision}`}
                  api={api}
                  customer={id}
                  booking={visit.id}
                  title={`Catatan kunjungan #${visit.id}`}
                  note={{
                    body: visit.note_body,
                    revision: visit.note_revision,
                    actor_name: visit.note_actor,
                    created_at: visit.note_updated_at,
                  }}
                  saved={(note) => updated(visit.id, note)}
                  reload={() => setRevision((v) => v + 1)}
                />
              </article>
            ))}
          </div>
        ) : (
          <div className="customer-empty">
            <Icon name="calendar" />
            <strong>Belum ada kunjungan</strong>
            <span>Pilih customer ini saat membuat transaksi di POS kasir.</span>
          </div>
        )}
      </section>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

function NoteEditor({
  api,
  customer,
  booking,
  title,
  note,
  saved,
  reload,
  editable,
}) {
  const inputId = useId();
  const [editing, setEditing] = useState(false);
  const [body, setBody] = useState(note.body);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [history, setHistory] = useState(false);
  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    try {
      const result = await api(`customers/${customer}/notes`, {
        booking_id: booking,
        body,
        revision: note.revision,
      });
      saved(result.note);
      setEditing(false);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="customer-note">
      <div className="customer-note-heading">
        <h3>{title}</h3>
        {!editing && editable && (
          <button
            type="button"
            className="customer-text-button"
            onClick={() => setEditing(true)}
          >
            {note.body ? "Ubah catatan" : "Tambah catatan"}
          </button>
        )}
      </div>
      {editing && editable ? (
        <form className="form-stack" onSubmit={submit}>
          <label htmlFor={inputId}>Isi {title.toLowerCase()}</label>
          <textarea
            id={inputId}
            value={body}
            onChange={(e) => setBody(e.target.value)}
            maxLength={4000}
            rows={4}
            autoFocus
          />
          <small className="muted">
            {body.length}/4.000 karakter · Setiap perubahan akan masuk riwayat.
          </small>
          {error && (
            <div className="form-error" role="alert">
              {error}
              <button type="button" onClick={reload}>
                Muat ulang catatan
              </button>
            </div>
          )}
          <div className="actions">
            <button className="primary" disabled={busy}>
              {busy ? "Menyimpan…" : "Simpan catatan"}
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => {
                setBody(note.body);
                setEditing(false);
                setError("");
              }}
            >
              Batal
            </button>
          </div>
        </form>
      ) : (
        <>
          <p className={`customer-note-body ${note.body ? "" : "muted"}`}>
            {note.body || "Belum ada catatan."}
          </p>
          {note.revision > 0 && (
            <small className="muted">
              Terakhir diubah oleh {note.actor_name} ·{" "}
              {dateTime(note.created_at)} WIB
            </small>
          )}
        </>
      )}
      {note.revision > 0 && (
        <button
          type="button"
          className="customer-history-toggle"
          aria-expanded={history}
          onClick={() => setHistory((v) => !v)}
        >
          <Icon name="history" />
          {history ? "Tutup riwayat" : `Riwayat perubahan (${note.revision})`}
        </button>
      )}
      {history && (
        <NoteHistory api={api} customer={customer} booking={booking} />
      )}
    </div>
  );
}

function NoteHistory({ api, customer, booking }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  useEffect(() => {
    const controller = new AbortController();
    api(
      `customers/${customer}/notes${booking === null ? "" : `?booking=${booking}`}`,
      undefined,
      controller.signal,
    )
      .then(setData)
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, customer, booking]);
  return (
    <div className="customer-note-history" aria-label="Log perubahan catatan">
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      {!data && !error && <p role="status">Memuat riwayat…</p>}
      {data?.items.map((change) => (
        <article key={change.id}>
          <div className="customer-change-heading">
            <strong>
              {change.actor_name} <span>· Revisi {change.revision}</span>
            </strong>
            <small>{dateTime(change.created_at)} WIB</small>
          </div>
          <div className="customer-change-diff">
            <div>
              <small>Sebelum</small>
              <p>{change.before_text || "(Kosong)"}</p>
            </div>
            <div>
              <small>Sesudah</small>
              <p>{change.after_text || "(Dikosongkan)"}</p>
            </div>
          </div>
        </article>
      ))}
    </div>
  );
}
