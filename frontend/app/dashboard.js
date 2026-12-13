"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Icon } from "./icons";
import TherapistSchedule from "./therapist-schedule";
import Hrd, { HrdSettings } from "./hrd";
import Customers, { CustomerPicker } from "./customers";
import UserForm from "./user-form";
import AccessSettings from "./access-settings";
import Catalog from "./catalog";
import TherapistQueue from "./therapist-queue";
import TherapistServices from "./therapist-services";
import { GiftVoucherForm, GiftVoucherReceipt } from "./gift-voucher";

const rupiah = (value) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);
const time = (value) => (value ? value.slice(11, 16).replace(":", ".") : "—");
const timestamp = (value) =>
  value
    ? `${new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" }).format(new Date(`${value}+07:00`))} WIB`
    : "—";
const days = ["Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu", "Minggu"];
const menu = [
  ["dashboard", "Ringkasan", "grid"],
  ["operations", "Operasional", "activity"],
  ["pos", "POS kasir", "wallet"],
  ["reservations", "Reservasi", "calendar"],
  ["customers", "Customer", "users"],
  ["team", "Jadwal & tim", "users"],
  ["discounts", "Persetujuan diskon", "shield"],
  ["reports", "Laporan", "chart"],
  ["hrd", "StaffComm", "users"],
  ["settings", "Settings", "settings"],
  ["catalog", "Produk / Jasa", "list"],
  ["studio", "Content Studio", "users"],
  ["knowledge", "Pengetahuan AI", "shield"],
  ["integrations", "Integrasi API", "settings"],
];
const settingsPages = [
  ["users", "Pengguna"],
  ["branches", "Cabang"],
  ["access", "Alokasi akses"],
  ["backup", "Backup data"],
  ["audit", "Riwayat aktivitas"],
  ["hrd-settings", "Uang harian"],
];
const field = (label, name, type = "text", value = "", extra = {}) => ({
  label,
  name,
  type,
  value,
  ...extra,
});
const choice = (label, name, options, value = "") => ({
  label,
  name,
  options,
  value,
});

function Badge({ children }) {
  const color = [
    "selesai",
    "lunas",
    "tersedia",
    "approved",
    "ready",
    "Aktif",
  ].includes(children)
    ? "green"
    : ["dibatalkan", "hold", "Nonaktif"].includes(children)
      ? "red"
      : "amber";
  return <span className={`badge ${color}`}>{children}</span>;
}
function Panel({ title, sub, action, children, body = true }) {
  return (
    <section className="panel">
      <div className="panel-head">
        <div>
          <h2>{title}</h2>
          {sub && <small>{sub}</small>}
        </div>
        {action}
      </div>
      {body ? <div className="panel-body">{children}</div> : children}
    </section>
  );
}
function Empty({ children = "Data yang dicatat akan muncul di sini." }) {
  return (
    <div className="empty">
      <Icon name="list" />
      <strong>Belum ada data</strong>
      <span>{children}</span>
    </div>
  );
}
function Input({ spec }) {
  const {
    label,
    name,
    type = "text",
    value,
    options,
    required = true,
    ...props
  } = spec;
  return (
    <label className={type === "checkbox" ? "check" : ""}>
      {label}
      {options ? (
        <select name={name} defaultValue={value} required={required}>
          {options.map(([v, text]) => (
            <option key={v} value={v}>
              {text}
            </option>
          ))}
        </select>
      ) : type === "textarea" ? (
        <textarea
          name={name}
          defaultValue={value}
          required={required}
          {...props}
        />
      ) : type === "checkbox" ? (
        <input
          name={name}
          type={type}
          defaultChecked={Boolean(value)}
          {...props}
        />
      ) : (
        <input
          name={name}
          type={type}
          defaultValue={value}
          required={required}
          {...props}
        />
      )}
    </label>
  );
}
function Modal({ modal, close, submit }) {
  const ref = useRef(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    ref.current.showModal();
    const previous = document.activeElement;
    return () => previous?.focus();
  }, []);
  async function save(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    for (const spec of modal.fields || []) {
      if (spec.type === "number" || spec.numeric)
        values[spec.name] = Number(values[spec.name]);
      if (spec.type === "checkbox")
        values[spec.name] = values[spec.name] === "on";
    }
    try {
      await submit(values);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <dialog
      ref={ref}
      className={modal.wide ? "reservation-modal" : undefined}
      aria-labelledby="modal-title"
      onCancel={(event) => {
        if (busy || modal.pending) event.preventDefault();
        else close();
      }}
    >
      <div className="dialog-header">
        <h2 id="modal-title">{modal.title}</h2>
        <button
          type="button"
          disabled={busy || modal.pending}
          onClick={close}
          className="icon ghost"
          aria-label="Tutup dialog"
        >
          <Icon name="close" />
        </button>
      </div>
      <div className="dialog-body">
        {modal.content}
        {modal.fields && (
          <form className="form-stack" onSubmit={save}>
            {modal.description && <p>{modal.description}</p>}
            {modal.fields.map((spec) => (
              <Input key={spec.name} spec={spec} />
            ))}
            {error && (
              <div className="form-error" role="alert">
                {error}
              </div>
            )}
            <div className="dialog-footer">
              <button type="button" disabled={busy} onClick={close}>
                Kembali
              </button>
              <button type="submit" disabled={busy} className="primary">
                {busy ? "Menyimpan…" : modal.label || "Simpan"}
              </button>
            </div>
          </form>
        )}
      </div>
    </dialog>
  );
}

export default function Dashboard() {
  const [auth, setAuth] = useState(null);
  const [data, setData] = useState(null);
  const [branch, setBranch] = useState(1);
  const [day, setDay] = useState("");
  const [page, setPage] = useState("dashboard");
  const [settingsSection, setSettingsSection] = useState("users");
  const [liveError, setLiveError] = useState("");
  const [drawer, setDrawer] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [modal, setModal] = useState(null);
  const [refresh, setRefresh] = useState(0);
  const csrf = useRef("");
  const accessSnapshot = useRef("");
  const own = auth?.user?.role === "owner";
  const permissions = data?.permissions || auth?.permissions || {};
  const can = (feature, level = 1) => (permissions[feature] || 0) >= level;
  const canPage = (id) =>
    id === "settings"
      ? settingsPages.some(([feature]) => can(feature))
      : id === "pos"
        ? can("pos") || can("vouchers")
        : id === "team"
          ? can("team") || can("attendance") || can("therapist_services")
          : id === "operations"
            ? can("operations") || can("queue_order")
            : can(id);
  const operator = can("reservations");

  useEffect(() => {
    if (!data?.permissions) return;
    const current = JSON.stringify(data.permissions);
    if (accessSnapshot.current && accessSnapshot.current !== current)
      setModal(null);
    accessSnapshot.current = current;
  }, [data?.permissions]);

  const api = useCallback(async (path, payload, signal) => {
    const response = await fetch(`/api/${path}`, {
      method: payload === undefined ? "GET" : "POST",
      signal,
      cache: "no-store",
      headers:
        payload === undefined
          ? {}
          : {
              "Content-Type": "application/json",
              "X-CSRF-Token": csrf.current,
            },
      body: payload === undefined ? undefined : JSON.stringify(payload),
    });
    let result;
    try {
      result = await response.json();
    } catch {
      throw new Error("Server tidak dapat dihubungi. Periksa layanan Symfony.");
    }
    if (!response.ok) {
      if (response.status === 401 && !["login", "bootstrap"].includes(path)) {
        setAuth(null);
        setData(null);
        setRefresh((v) => v + 1);
      }
      throw new Error(result.error || "Permintaan gagal.");
    }
    return result;
  }, []);

  useEffect(() => {
    if (auth) return;
    const controller = new AbortController();
    api("bootstrap", undefined, controller.signal)
      .then((result) => {
        csrf.current = result.csrf;
        setAuth(result);
        setDay(result.today);
        setBranch(result.user?.branch_id || 1);
        const permitted = (id) =>
          id === "settings"
            ? settingsPages.some(([feature]) => result.permissions?.[feature])
            : id === "pos"
              ? result.permissions?.pos || result.permissions?.vouchers
              : id === "team"
                ? result.permissions?.team ||
                  result.permissions?.attendance ||
                  result.permissions?.therapist_services
                : id === "operations"
                  ? result.permissions?.operations ||
                    result.permissions?.queue_order
                  : result.permissions?.[id];
        setPage(
          menu.find(([id]) => permitted(id))?.[0] ||
            (result.permissions?.cash ? "cash" : "none"),
        );
        setError("");
      })
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [auth, refresh, api]);

  useEffect(() => {
    if (!auth?.user || !day) return;
    const controller = new AbortController();
    setData(null);
    api(`state?branch=${branch}&day=${day}`, undefined, controller.signal)
      .then((result) => {
        setData(result);
        setError("");
      })
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [auth, branch, day, refresh, api]);

  useEffect(() => {
    if (!auth?.user || !day) return;
    const controller = new AbortController();
    let pending = false;
    setLiveError("");
    async function updateSchedule() {
      if (document.hidden || pending || controller.signal.aborted) return;
      pending = true;
      try {
        const result = await api(
          `state?branch=${branch}&day=${day}`,
          undefined,
          controller.signal,
        );
        if (!controller.signal.aborted) {
          setData(result);
          setLiveError("");
          setError("");
        }
      } catch (e) {
        if (e.name !== "AbortError") setLiveError(e.message);
      } finally {
        pending = false;
      }
    }
    const interval = setInterval(updateSchedule, 5000);
    document.addEventListener("visibilitychange", updateSchedule);
    window.addEventListener("focus", updateSchedule);
    return () => {
      controller.abort();
      clearInterval(interval);
      document.removeEventListener("visibilitychange", updateSchedule);
      window.removeEventListener("focus", updateSchedule);
    };
  }, [auth, operator, page, branch, day, refresh, api]);

  useEffect(() => {
    if (notice) {
      const timer = setTimeout(() => setNotice(""), 6500);
      return () => clearTimeout(timer);
    }
  }, [notice]);
  function navigate(next) {
    if (settingsPages.some(([id]) => id === next)) {
      setSettingsSection(next);
      setPage("settings");
    } else {
      setPage(next);
    }
    setDrawer(false);
  }
  function form(title, fields, action, description, label) {
    setModal({ title, fields, action, description, label });
  }
  async function mutate(path, payload) {
    await api(path, payload);
    setRefresh((v) => v + 1);
    setNotice("Perubahan tersimpan.");
  }
  async function saveModal(values) {
    await modal.action(values);
    setModal(null);
  }
  function confirm(title, path, payload, description) {
    form(title, [], () => mutate(path, payload), description, title);
  }
  function focusReservationSchedule() {
    document
      .getElementById("schedule-title")
      ?.scrollIntoView({ block: "start" });
    const slot = document.querySelector(".schedule-slot");
    if (slot) slot.focus();
    else
      setNotice(
        "Belum ada slot tersedia. Pilih tanggal atau terapis dengan jadwal kerja yang sesuai.",
      );
  }
  function reserveFromSchedule(selection) {
    setModal({
      title: "Reservasi baru",
      wide: true,
      content: (
        <Pos
          data={data}
          day={day}
          branch={branch}
          api={api}
          initial={selection}
          cancel={() => setModal(null)}
          saved={() => {
            setModal(null);
            setNotice("Reservasi tersimpan di jadwal terapis.");
            setRefresh((value) => value + 1);
          }}
        />
      ),
    });
  }
  const person = (id) => data?.people?.find((p) => p.id === id)?.name || "—";
  const currentCash = data?.cash?.find((c) => !c.closed_at);

  function bookingAction(booking, action) {
    const path = `bookings/${booking.id}/${action}`;
    if (action === "arrive")
      confirm(
        "Catat kedatangan",
        path,
        {},
        "Waktu kedatangan tamu dicatat otomatis menggunakan jam server (WIB).",
      );
    if (action === "start")
      confirm(
        "Mulai terapi",
        path,
        {},
        "Kasir memastikan pelanggan siap. Terapis dipilih sesuai giliran, kompetensi, dan kehadiran.",
      );
    if (action === "finish")
      form(
        "Selesaikan terapi",
        own
          ? [
              field(
                "Alasan pengecualian durasi, jika perlu",
                "reason",
                "text",
                "",
                { required: false, maxLength: 160 },
              ),
            ]
          : [],
        (p) => mutate(path, p),
        "Waktu selesai dicatat otomatis menggunakan jam server (WIB).",
      );
    if (action === "cancel")
      form(
        "Batalkan treatment",
        [field("Alasan pembatalan", "reason")],
        (p) => mutate(path, p),
        booking.paid != null
          ? "Pembayaran yang sudah tercatat akan hangus."
          : "Alokasi jadwal akan dilepaskan.",
      );
    if (action === "discount")
      form(
        "Ajukan diskon",
        [
          field("Nominal diskon (Rp)", "amount", "number", "", {
            min: 1,
            max: booking.price,
          }),
          field("Alasan", "reason"),
        ],
        (p) => mutate(path, p),
      );
    if (action === "pay")
      form(
        "Catat pembayaran",
        [
          choice(
            "Metode",
            "method",
            ["tunai", "qris", "transfer", "kartu"].map((v) => [
              v,
              v.toUpperCase(),
            ]),
            "tunai",
          ),
          field(
            "Uang diserahkan untuk tunai (Rp)",
            "tendered",
            "number",
            booking.price - booking.discount,
            { min: 0 },
          ),
          field("Referensi bukti non-tunai", "reference", "text", "", {
            required: false,
            maxLength: 160,
          }),
          field(
            "Saya sudah memeriksa bukti non-tunai",
            "verified",
            "checkbox",
            false,
          ),
        ],
        (p) => mutate(path, p),
        `Total tagihan ${rupiah(booking.price - booking.discount)}.`,
      );
  }
  function details(b) {
    setModal({
      title: `Transaksi #${b.id}`,
      content: (
        <div className="form-stack">
          <Badge>{b.status}</Badge>
          <h2>{b.customer}</h2>
          <p>
            {b.service_name} · {b.duration} menit
          </p>
          <p>
            {b.planned.slice(0, 10)} · {time(b.planned)}
            <br />
            {b.therapist || "Giliran otomatis saat mulai"}
          </p>
          <strong className="summary-total">
            {rupiah(b.price - b.discount)}
          </strong>
          <Badge>{b.paid != null ? "lunas" : "Belum dibayar"}</Badge>
          <dl className="booking-timestamps">
            {[
              ["Datang", b.customer_arrived_at],
              ["Mulai", b.actual_start],
              ["Selesai", b.actual_end],
            ].map(([label, value]) => (
              <div key={label}>
                <dt>{label}</dt>
                <dd>{timestamp(value)}</dd>
              </div>
            ))}
          </dl>
          <div className="actions">
            <button
              disabled={
                !can("reservations", 2) ||
                b.status !== "menunggu" ||
                Boolean(b.customer_arrived_at)
              }
              onClick={() => bookingAction(b, "arrive")}
            >
              Datang
            </button>
            <button
              disabled={
                !can("reservations", 2) ||
                b.status !== "menunggu" ||
                !b.customer_arrived_at
              }
              onClick={() => bookingAction(b, "start")}
            >
              Mulai
            </button>
            <button
              disabled={!can("reservations", 2) || b.status !== "berlangsung"}
              onClick={() => bookingAction(b, "finish")}
            >
              Selesai
            </button>
            <button
              disabled={!can("reservations", 2) || b.status !== "menunggu"}
              onClick={() => bookingAction(b, "cancel")}
            >
              Batalkan
            </button>
            <button onClick={() => receipt(b)}>Struk</button>
          </div>
          <div className="actions">
            {can("pos", 2) && b.paid == null && b.status !== "dibatalkan" && (
              <>
                <button
                  className="primary"
                  onClick={() => bookingAction(b, "pay")}
                >
                  Catat pembayaran
                </button>
                <button onClick={() => bookingAction(b, "discount")}>
                  Ajukan diskon
                </button>
              </>
            )}
          </div>
        </div>
      ),
    });
  }
  function receipt(b) {
    setModal({
      title: "Struk transaksi",
      content: (
        <>
          <div className="receipt">
            <h2>KAMALAYA</h2>
            <p>Family Reflexology</p>
            <p>{data.branches.find((c) => c.id === branch)?.name}</p>
            <hr />
            <p>
              #{b.id} · {b.created_at.slice(0, 10)} · {b.customer}
            </p>
            <p>Datang: {timestamp(b.customer_arrived_at)}</p>
            <p>Mulai: {timestamp(b.actual_start)}</p>
            <p>Selesai: {timestamp(b.actual_end)}</p>
            <hr />
            <p>
              {b.service_name} · {b.duration} menit
            </p>
            <div className="summary-row">
              <span>Harga</span>
              <span>{rupiah(b.price)}</span>
            </div>
            <div className="summary-row">
              <span>Diskon</span>
              <span>{rupiah(b.discount)}</span>
            </div>
            <div className="summary-row">
              <strong>Total</strong>
              <strong>{rupiah(b.price - b.discount)}</strong>
            </div>
            <hr />
            <p>
              {b.paid != null
                ? `LUNAS · ${b.method.toUpperCase()}`
                : "BELUM DIBAYAR"}
            </p>
            {b.status === "dibatalkan" && <p>PEMBAYARAN HANGUS · DIBATALKAN</p>}
            <p>Terima kasih telah berkunjung.</p>
          </div>
          <div className="dialog-footer">
            <button onClick={() => window.print()}>Cetak struk</button>
          </div>
        </>
      ),
    });
  }
  function userForm(u = {}) {
    const assigned = data.queue.find((p) => p.id === u.id)?.service_ids || [];
    const title = u.id ? "Edit pengguna" : "Tambah pengguna";
    setModal({
      title,
      content: (
        <UserForm
          user={{ ...u, service_ids: assigned }}
          branches={data.branches}
          branch={branch}
          services={data.services}
          allowedRoles={data.assignable_roles}
          cancel={() => setModal(null)}
          onBusy={(pending) =>
            setModal((value) =>
              value?.title === title ? { ...value, pending } : value,
            )
          }
          save={async (payload) => {
            await mutate("master", payload);
            setModal(null);
          }}
        />
      ),
    });
  }
  function voucherReceipt(voucher) {
    setModal({
      title: "Struk Gift Voucher",
      content: (
        <GiftVoucherReceipt
          voucher={voucher}
          branchName={data.branches.find((item) => item.id === branch)?.name}
        />
      ),
    });
  }
  function buyGiftVoucher() {
    setModal({
      title: "Pembelian Gift Voucher",
      content: (
        <GiftVoucherForm
          api={api}
          branch={branch}
          today={data.clock.slice(0, 10)}
          cashOpen={Boolean(
            currentCash && currentCash.day === data.clock.slice(0, 10),
          )}
          cancel={() => setModal(null)}
          onBusy={(pending) =>
            setModal((value) =>
              value?.title === "Pembelian Gift Voucher"
                ? { ...value, pending }
                : value,
            )
          }
          saved={(voucher) => {
            voucherReceipt(voucher);
            setRefresh((value) => value + 1);
            setNotice(
              "Pembayaran tersimpan dan kode Gift Voucher diterbitkan.",
            );
          }}
        />
      ),
    });
  }

  function stats() {
    const bookings = data.bookings || [];
    const entries = [
      [
        "Penerimaan pembayaran",
        rupiah(data.payments?.reduce((sum, p) => sum + p.amount, 0)),
        "Pada tanggal terpilih",
        "wallet",
      ],
      [
        "Treatment selesai",
        bookings.filter(
          (b) => b.status === "selesai" && b.actual_end?.startsWith(day),
        ).length,
        "Pelayanan selesai",
        "check",
      ],
      [
        "Belum lunas",
        bookings.filter((b) => b.paid == null && b.status !== "dibatalkan")
          .length,
        "Termasuk hari sebelumnya",
        "list",
      ],
      [
        "Terapis hadir",
        `${data.queue.filter((u) => u.arrived).length} / ${data.queue.length}`,
        "Pada tanggal terpilih",
        "users",
      ],
    ];
    return (
      <div className="stats">
        {entries.map(([label, value, sub, icon]) => (
          <div key={label} className="stat">
            <div className="stat-top">
              {label}
              <Icon name={icon} />
            </div>
            <strong>{value}</strong>
            <small>{sub}</small>
          </div>
        ))}
      </div>
    );
  }
  function queue(limit) {
    return data.queue?.length ? (
      data.queue.slice(0, limit).map((u, i) => (
        <div className="queue-row" key={u.id}>
          <span className="rank">{i + 1}</span>
          <div className="grow">
            <strong>{u.name}</strong>
            <small>
              {u.previous_count} treatment terakhir ·{" "}
              {u.arrived ? time(u.arrived) : "Belum hadir"}
            </small>
          </div>
          <Badge>
            {!u.working
              ? "Libur"
              : u.busy
                ? "berlangsung"
                : !u.arrived
                  ? "Belum hadir"
                  : !u.available
                    ? "Istirahat"
                    : "tersedia"}
          </Badge>
        </div>
      ))
    ) : (
      <Empty>Tambahkan terapis dan kompetensi layanan.</Empty>
    );
  }
  function bookingsTable(list, cashier = false) {
    return list.length ? (
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Pelanggan / treatment</th>
              <th>Waktu</th>
              <th>Terapis</th>
              <th>Status</th>
              <th>Total</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            {list.map((b) => (
              <tr key={b.id}>
                <td>
                  <strong>{b.customer}</strong>
                  <small>
                    {b.service_name} · {b.duration} menit
                  </small>
                </td>
                <td>
                  {time(b.planned)}
                  <small>
                    {b.planned.slice(0, 10)} · {b.kind}
                  </small>
                  <small>
                    Datang {time(b.customer_arrived_at)} · Mulai{" "}
                    {time(b.actual_start)} · Selesai {time(b.actual_end)}
                  </small>
                </td>
                <td>{b.therapist || person(b.therapist_id)}</td>
                <td>
                  <Badge>{b.status}</Badge>
                  <small>{b.paid != null ? "Lunas" : "Belum dibayar"}</small>
                </td>
                <td className="num">{rupiah(b.price - b.discount)}</td>
                <td>
                  {cashier &&
                    can("pos", 2) &&
                    b.paid == null &&
                    b.status !== "dibatalkan" && (
                      <button
                        className="small primary payment-link"
                        aria-label={`Payment reservasi #${b.id}`}
                        onClick={() => bookingAction(b, "pay")}
                      >
                        Payment
                      </button>
                    )}
                  <button className="small" onClick={() => details(b)}>
                    Detail
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    ) : (
      <Empty>Buat transaksi atau reservasi pertama.</Empty>
    );
  }
  function activity(limit = 100) {
    return data.audit.length ? (
      data.audit.slice(0, limit).map((a) => (
        <div className="timeline-item" key={a.id}>
          <time>{time(a.created_at)}</time>
          <div>
            <strong>{a.action.replace(/^HRD:/, "StaffComm:")}</strong>
            <small>
              {a.actor || "Sistem"} · {a.created_at.slice(0, 10)}
            </small>
            {(page === "audit" ||
              (page === "settings" && settingsSection === "audit") ||
              (page === "settings" && !own)) && <small>{a.details}</small>}
          </div>
        </div>
      ))
    ) : (
      <Empty>Perubahan operasional akan tercatat di sini.</Empty>
    );
  }
  function summary() {
    const used = data.queue.filter((u) => u.busy).length;
    const occupancy = data.queue.length
      ? Math.round((used / data.queue.length) * 100)
      : 0;
    const totals = ["tunai", "qris", "transfer", "kartu"].map((m) => [
      m,
      data.payments
        .filter((p) => p.method === m)
        .reduce((sum, p) => sum + p.amount, 0),
    ]);
    const max = Math.max(1, ...totals.map(([, n]) => n));
    return (
      <>
        <section className="overview">
          <div className="overview-copy">
            <div className="eyebrow">
              Pusat operasional ·{" "}
              {data.branches.find((b) => b.id === branch)?.name}
            </div>
            <h2>Selaras dalam pelayanan.</h2>
            <p>
              Pantau jadwal, siapkan tim, dan beri setiap pelanggan
              <br className="desktop-only" /> waktu untuk kembali tenang.
            </p>
            <div className="overview-links">
              <button
                className="hero-action"
                disabled={!can("operations")}
                onClick={() => navigate("operations")}
              >
                Lihat operasional
              </button>
              <button
                className="hero-secondary"
                disabled={!can("reservations")}
                onClick={() => navigate("reservations")}
              >
                <Icon name="calendar" />
                Reservasi
              </button>
            </div>
          </div>
          <div className="occupancy">
            <div
              className="orbit-ring"
              style={{ "--occupancy": `${occupancy * 3.6}deg` }}
            >
              <div>
                <strong>
                  {occupancy}
                  <span>%</span>
                </strong>
                <small>Terapis melayani</small>
              </div>
            </div>
            <p>
              {used} dari {data.queue.length} terapis · status aktual
            </p>
          </div>
        </section>
        {own &&
          (data.services.some((s) => s.price == null) ||
            !data.queue.length) && (
            <div className="setup-banner">
              <div>
                <h3>Lengkapi ruang kerja, mulai melayani.</h3>
                <p>
                  Tambahkan terapis dan lengkapi tarif layanan sebelum membuat
                  transaksi.
                </p>
              </div>
              <button
                onClick={() =>
                  navigate(!data.queue.length ? "users" : "catalog")
                }
              >
                Lengkapi pengaturan
              </button>
            </div>
          )}
        {stats()}
        <div className="grid">
          <div className="stack">
            <Panel
              title="Penerimaan per metode"
              sub={`Pembayaran tercatat · ${day}`}
            >
              {data.payments.length ? (
                <div className="breakdown">
                  {totals.map(([m, value]) => (
                    <div key={m}>
                      <div className="row">
                        <span>{m.toUpperCase()}</span>
                        <span>{rupiah(value)}</span>
                      </div>
                      <div className="meter">
                        <div
                          className="meter-fill"
                          style={{ width: `${(value / max) * 100}%` }}
                        />
                      </div>
                    </div>
                  ))}
                </div>
              ) : (
                <div className="chart-empty">
                  Belum ada penerimaan pada tanggal ini
                </div>
              )}
            </Panel>
            <Panel
              title="Aktivitas terbaru"
              action={
                <button
                  className="small ghost"
                  onClick={() => navigate("audit")}
                >
                  Lihat semua
                </button>
              }
            >
              {activity(5)}
            </Panel>
          </div>
          <div className="stack">
            <Panel title="Perlu perhatian">
              <div className="steps">
                <p>
                  Pengajuan diskon menunggu{" "}
                  <strong>
                    {
                      data.discounts.filter((d) => d.state === "menunggu")
                        .length
                    }
                  </strong>
                </p>
                <p>
                  Terapis tersedia{" "}
                  <strong>
                    {
                      data.queue.filter(
                        (u) => u.arrived && u.available && !u.busy,
                      ).length
                    }
                  </strong>
                </p>
                <p>
                  {currentCash
                    ? "Sesi kas sedang terbuka"
                    : "Sesi kas belum dibuka"}
                </p>
              </div>
            </Panel>
            <Panel
              title="Giliran terapis"
              sub="Prioritas dari hari terakhir bekerja"
              action={
                <button
                  className="small ghost"
                  onClick={() => navigate("team")}
                >
                  Lihat tim
                </button>
              }
              body={false}
            >
              {queue(5)}
            </Panel>
          </div>
        </div>
      </>
    );
  }
  function team() {
    return (
      <div className="stack">
        {can("therapist_services") && (
          <TherapistServices
            data={data}
            branch={branch}
            api={api}
            editable={can("therapist_services", 2)}
            open={setModal}
            close={() => setModal(null)}
            saved={() => setRefresh((v) => v + 1)}
          />
        )}
        <div className="grid">
          <div className="stack">
            <Panel title="Jadwal mingguan tetap">{peopleTable(false)}</Panel>
            <Panel
              title="Pengecualian jadwal"
              action={
                can("team", 2) && (
                  <button
                    className="small"
                    onClick={() =>
                      form(
                        "Pengecualian jadwal",
                        [
                          choice(
                            "Pegawai",
                            "user_id",
                            data.people
                              .filter((u) => u.role !== "owner")
                              .map((u) => [u.id, u.name]),
                          ),
                          field("Tanggal", "day", "date", day),
                          choice("Jenis", "type", [
                            ["izin", "Izin"],
                            ["masuk", "Masuk pada hari libur"],
                            ["hapus", "Hapus pengecualian"],
                          ]),
                          field("Alasan", "reason"),
                        ],
                        (p) =>
                          mutate("master", {
                            ...p,
                            kind: "exception",
                            user_id: Number(p.user_id),
                          }),
                      )
                    }
                  >
                    Catat izin / masuk
                  </button>
                )
              }
            >
              {data.exceptions.length ? (
                data.exceptions.map((e) => (
                  <div className="summary-row" key={`${e.user_id}-${e.day}`}>
                    <div>
                      {person(e.user_id)} · {e.day}
                      <small>{e.reason}</small>
                    </div>
                    <Badge>{e.kind}</Badge>
                  </div>
                ))
              ) : (
                <Empty />
              )}
            </Panel>
          </div>
          <div className="stack">
            <Panel title="Kehadiran & giliran" body={false}>
              {queue()}
            </Panel>
            {can("attendance") && (
              <Panel
                title="Catat kehadiran"
                sub="Hanya terapis aktif pada cabang ini."
              >
                {data.people
                  .filter((u) => u.active && u.role === "terapis")
                  .map((u) => {
                    const a = data.attendance.find((a) => a.user_id === u.id);
                    return (
                      <div className="summary-row" key={u.id}>
                        <span>
                          {u.name}
                          <small> · {u.role}</small>
                        </span>
                        <button
                          className="small"
                          disabled={!can("attendance", 2) || day !== auth.today}
                          onClick={() =>
                            confirm(
                              "Perbarui kehadiran",
                              "attendance",
                              {
                                user_id: u.id,
                                available: a ? !a.available : true,
                              },
                              u.name,
                            )
                          }
                        >
                          {!a
                            ? "Catat hadir"
                            : a.available
                              ? "Istirahat"
                              : "Kembali tersedia"}
                        </button>
                      </div>
                    );
                  })}
              </Panel>
            )}
          </div>
        </div>
      </div>
    );
  }
  function peopleTable(edit) {
    return (
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Pegawai</th>
              <th>Peran</th>
              <th>Jam kerja</th>
              <th>Libur</th>
              {edit && <th>Aksi</th>}
            </tr>
          </thead>
          <tbody>
            {data.people
              .filter((u) => edit || u.role !== "owner")
              .map((u) => (
                <tr key={u.id}>
                  <td>
                    {u.name}
                    <small>{u.email || "Tanpa akun login"}</small>
                  </td>
                  <td>
                    {u.role}
                    <small>{u.active ? "Aktif" : "Nonaktif"}</small>
                  </td>
                  <td>
                    {u.shift_start}–{u.shift_end}
                  </td>
                  <td>{days[u.off_day]}</td>
                  {edit && (
                    <td>
                      <button
                        disabled={
                          !data.assignable_roles?.includes(u.role) ||
                          (!own && u.id === auth.user.id)
                        }
                        className="small"
                        onClick={() => userForm(u)}
                      >
                        Edit
                      </button>
                    </td>
                  )}
                </tr>
              ))}
          </tbody>
        </table>
      </div>
    );
  }
  function cashView() {
    return (
      <div className="grid">
        <div className="stack">
          <Panel title="Laci kas bersama">
            {currentCash ? (
              <>
                <Badge>Sesi terbuka</Badge>
                <div className="summary-row">
                  <span>Saldo awal</span>
                  <strong>{rupiah(currentCash.opening)}</strong>
                </div>
                <div className="summary-row">
                  <span>Tunai diharapkan</span>
                  <strong className="summary-total">
                    {rupiah(currentCash.calculated)}
                  </strong>
                </div>
                <p>Kasir penutup · {currentCash.closer}</p>
                <div className="actions section-gap">
                  <button
                    className="primary"
                    disabled={
                      !can("cash", 2) ||
                      (!own && currentCash.closer_id !== auth.user.id)
                    }
                    onClick={() =>
                      form(
                        "Tutup sesi kas",
                        [
                          field(
                            "Uang fisik di laci (Rp)",
                            "actual",
                            "number",
                            "",
                            { min: 0 },
                          ),
                          field("Penjelasan selisih", "reason", "text", "", {
                            required: false,
                          }),
                        ],
                        (p) =>
                          mutate("cash", {
                            ...p,
                            action: "close",
                            branch_id: branch,
                          }),
                        `Tunai diharapkan ${rupiah(currentCash.calculated)}. Penjelasan wajib jika ada selisih.`,
                      )
                    }
                  >
                    Tutup kas
                  </button>
                  {can("cash_movements", 2) && can("cash", 2) && (
                    <button
                      onClick={() =>
                        form(
                          "Kas masuk / keluar",
                          [
                            choice(
                              "Jenis",
                              "direction",
                              [
                                [1, "Kas masuk"],
                                [-1, "Kas keluar"],
                              ],
                              1,
                            ),
                            field("Nominal (Rp)", "amount", "number", "", {
                              min: 1,
                            }),
                            field("Alasan", "reason"),
                          ],
                          (p) =>
                            mutate("cash", {
                              ...p,
                              amount: p.amount * Number(p.direction),
                              action: "movement",
                              branch_id: branch,
                            }),
                        )
                      }
                    >
                      Kas masuk / keluar
                    </button>
                  )}
                </div>
              </>
            ) : (
              <>
                <Empty>Buka sesi sebelum mencatat pembayaran.</Empty>
                <button
                  className="primary"
                  disabled={!can("cash", 2)}
                  onClick={() =>
                    form(
                      "Buka sesi kas",
                      [
                        field("Saldo awal (Rp)", "opening", "number", 0, {
                          min: 0,
                        }),
                        choice(
                          "Kasir penutup",
                          "closer_id",
                          data.people
                            .filter(
                              (u) =>
                                u.active && ["owner", "kasir"].includes(u.role),
                            )
                            .map((u) => [u.id, u.name]),
                        ),
                      ],
                      (p) =>
                        mutate("cash", {
                          ...p,
                          closer_id: Number(p.closer_id),
                          action: "open",
                          branch_id: branch,
                        }),
                    )
                  }
                >
                  Buka sesi kas
                </button>
              </>
            )}
          </Panel>
          <Panel title="Pergerakan kas">
            {data.movements.length ? (
              data.movements.map((m) => (
                <div className="summary-row" key={m.id}>
                  <div>
                    {m.reason}
                    <small>{m.created_at}</small>
                  </div>
                  <strong>{rupiah(m.amount)}</strong>
                </div>
              ))
            ) : (
              <Empty />
            )}
          </Panel>
        </div>
        <Panel title="Riwayat penutupan">
          {data.cash
            .filter((c) => c.closed_at)
            .map((c) => (
              <div className="summary-row" key={c.id}>
                <div>
                  {c.day} · {c.closer}
                  <small>
                    Aktual {rupiah(c.actual)} · Selisih{" "}
                    {rupiah(c.actual - c.expected)}
                  </small>
                  <small>{c.reason}</small>
                </div>
                <Badge>Ditutup</Badge>
              </div>
            ))}
        </Panel>
      </div>
    );
  }

  function content(view = page) {
    if (!canPage(view))
      return (
        <Empty>
          Anda belum memiliki akses ke fitur ini. Hubungi Owner untuk pengaturan
          akses.
        </Empty>
      );
    switch (view) {
      case "settings": {
        const available = settingsPages.filter(([id]) => can(id));
        const section = available.some(([id]) => id === settingsSection)
          ? settingsSection
          : available[0]?.[0];
        return (
          <div className="stack">
            <nav className="settings-nav" aria-label="Bagian Settings">
              {available.map(([id, label]) => (
                <button
                  key={id}
                  aria-current={section === id ? "page" : undefined}
                  className={section === id ? "active" : ""}
                  onClick={() => setSettingsSection(id)}
                >
                  {label}
                </button>
              ))}
            </nav>
            {content(section)}
          </div>
        );
      }
      case "hrd":
        return (
          <Hrd
            key={branch}
            api={api}
            branch={branch}
            today={auth.today}
            can={can}
            openSettings={
              can("hrd-settings") ? () => navigate("hrd-settings") : null
            }
          />
        );
      case "hrd-settings":
        return (
          <HrdSettings
            key={branch}
            api={api}
            branch={branch}
            today={auth.today}
            editable={can("hrd-settings", 2)}
          />
        );
      case "dashboard":
        return summary();
      case "customers":
        return (
          <Customers
            key={branch}
            api={api}
            branch={branch}
            editable={can("customers", 2)}
          />
        );
      case "pos":
        return (
          <div className="stack">
            {stats()}
            <div className="actions">
              {" "}
              <button
                className="primary"
                disabled={!can("vouchers", 2)}
                onClick={buyGiftVoucher}
              >
                <Icon name="gift" />
                Beli Gift Voucher
              </button>
            </div>
            {can("pos") && (
              <Panel
                title="Agenda reservasi"
                sub="Pembayaran layanan pada tanggal terpilih, termasuk tagihan sebelumnya yang belum lunas. Diperbarui otomatis setiap 5 detik."
                action={
                  <div className="actions">
                    <button
                      disabled={!can("reservations", 2)}
                      onClick={() => navigate("reservations")}
                    >
                      <Icon name="calendar" />
                      Buat reservasi
                    </button>
                  </div>
                }
                body={false}
              >
                {bookingsTable(
                  data.bookings.filter(
                    (booking) =>
                      booking.planned.startsWith(day) ||
                      (booking.planned.slice(0, 10) < day &&
                        booking.paid == null &&
                        booking.status !== "dibatalkan"),
                  ),
                  true,
                )}
              </Panel>
            )}
            {can("vouchers") && (
              <Panel
                title="Penjualan Gift Voucher"
                sub={`Pembayaran pada ${day} · Kode voucher terbit setelah pembayaran tersimpan.`}
                body={false}
              >
                {data.vouchers?.length ? (
                  <div className="table-wrap">
                    <table>
                      <thead>
                        <tr>
                          <th>Kode voucher</th>
                          <th>Customer</th>
                          <th>Nilai voucher</th>
                          <th>Pembayaran</th>
                          <th>Kasir</th>
                          <th>Aksi</th>
                        </tr>
                      </thead>
                      <tbody>
                        {data.vouchers.map((voucher) => (
                          <tr key={voucher.id}>
                            <td>
                              <strong className="voucher-code">
                                {voucher.code}
                              </strong>
                              <small>{time(voucher.created_at)} WIB</small>
                            </td>
                            <td>
                              {voucher.customer}
                              <small>{voucher.phone || "—"}</small>
                            </td>
                            <td className="num">{rupiah(voucher.amount)}</td>
                            <td>
                              {voucher.method.toUpperCase()}
                              <small>Lunas</small>
                            </td>
                            <td>{voucher.cashier}</td>
                            <td>
                              <button
                                className="small"
                                onClick={() => voucherReceipt(voucher)}
                              >
                                Struk voucher
                              </button>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                ) : (
                  <Empty>
                    Belum ada pembelian Gift Voucher pada tanggal ini.
                  </Empty>
                )}
              </Panel>
            )}
          </div>
        );
      case "operations":
        return (
          <>
            {stats()}
            <div className="grid">
              <Panel title="Pelayanan hari ini" body={false}>
                {bookingsTable(
                  data.bookings.filter((b) => b.planned.startsWith(day)),
                )}
              </Panel>
              <Panel title="Giliran terapis" body={false}>
                <TherapistQueue
                  rows={data.queue}
                  revision={data.queue_revision}
                  branch={branch}
                  day={day}
                  today={auth.today}
                  editable={can("queue_order", 2)}
                  api={api}
                  saved={() => {
                    setRefresh((v) => v + 1);
                    setNotice("Urutan giliran terapis tersimpan.");
                  }}
                />
              </Panel>
            </div>
          </>
        );
      case "reservations":
        return (
          <div className="stack">
            <TherapistSchedule
              data={data}
              day={day}
              onDayChange={setDay}
              onBooking={details}
              onReserve={can("reservations", 2) ? reserveFromSchedule : null}
              error={liveError}
            />
            <Panel
              title="Agenda reservasi"
              sub="Jadwal kerja terapis dengan buffer kedatangan 15 menit."
              action={
                <button
                  className="primary"
                  disabled={!can("reservations", 2)}
                  onClick={focusReservationSchedule}
                >
                  Pilih waktu pada tabel
                </button>
              }
              body={false}
            >
              {bookingsTable(
                data.bookings.filter(
                  (b) => b.kind === "reservasi" && b.planned.startsWith(day),
                ),
              )}
            </Panel>
          </div>
        );
      case "team":
        return team();
      case "cash":
        return cashView();
      case "discounts":
        return (
          <Panel title="Pengajuan diskon">
            {data.discounts.length ? (
              data.discounts.map((d) => (
                <div className="summary-row" key={d.id}>
                  <div>
                    <strong>
                      #{d.booking_id} · {d.customer} · {rupiah(d.amount)}
                    </strong>
                    <p>{d.reason}</p>
                    <Badge>{d.state}</Badge>
                  </div>
                  {can("discounts", 2) && d.state === "menunggu" && (
                    <div className="actions">
                      {["disetujui", "ditolak"].map((state) => (
                        <button
                          key={state}
                          className="small"
                          onClick={() =>
                            confirm(
                              state === "disetujui"
                                ? "Setujui diskon"
                                : "Tolak diskon",
                              `discounts/${d.id}`,
                              { state },
                              `Transaksi #${d.booking_id}`,
                            )
                          }
                        >
                          {state === "disetujui" ? "Setujui" : "Tolak"}
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              ))
            ) : (
              <Empty />
            )}
          </Panel>
        );
      case "catalog":
        return (
          <Catalog
            api={api}
            editable={can("catalog", 2)}
            open={setModal}
            close={() => setModal(null)}
            changed={() => setNotice("Produk / Jasa diperbarui.")}
          />
        );
      case "access":
        return <AccessSettings api={api} saved={() => {}} />;
      case "users":
        return (
          <Panel
            title="Pengguna"
            action={
              can("users", 2) && (
                <button className="primary" onClick={() => userForm()}>
                  Tambah pengguna
                </button>
              )
            }
          >
            {peopleTable(can("users", 2))}
          </Panel>
        );
      case "branches":
        return (
          <Panel title="Cabang">
            {data.branches.map((b) => (
              <div className="summary-row" key={b.id}>
                <span>
                  {b.name} · {b.timezone}
                </span>
                <button
                  disabled={!can("branches", 2)}
                  onClick={() =>
                    form(
                      "Ubah nama cabang",
                      [field("Nama cabang", "name", "text", b.name)],
                      (p) =>
                        mutate("master", { ...p, kind: "branch", id: b.id }),
                    )
                  }
                >
                  Ubah nama
                </button>
              </div>
            ))}
          </Panel>
        );
      case "backup":
        return (
          <Panel title="Data & pemulihan">
            <p>
              Backup memuat seluruh cabang, hash password, dan kredensial
              terenkripsi. Simpan secara privat.
            </p>
            <a className="download-link" href="/api/backup" download>
              Unduh backup SQLite
            </a>
          </Panel>
        );
      case "reports":
        return (
          <>
            {stats()}
            <div className="stack">
              <Panel
                title="Pembayaran pada tanggal terpilih"
                sub="Penerimaan bukan laba bersih."
                action={
                  can("reports", 2) && (
                    <a href={`/api/export?branch=${branch}`} download>
                      Ekspor CSV
                    </a>
                  )
                }
              >
                {data.payments.length ? (
                  data.payments.map((p) => (
                    <div className="summary-row" key={`${p.type}-${p.id}`}>
                      <div>
                        {p.type === "gift-voucher"
                          ? `Gift Voucher ${p.voucher_code}`
                          : `#${p.booking_id}`}{" "}
                        · {p.customer}
                        <small>
                          {p.method.toUpperCase()} · {time(p.created_at)}
                          {p.status === "dibatalkan" && " · Pembayaran hangus"}
                        </small>
                      </div>
                      <strong>{rupiah(p.amount)}</strong>
                    </div>
                  ))
                ) : (
                  <Empty />
                )}
              </Panel>
              <Panel title="Transaksi & tagihan" body={false}>
                {bookingsTable(data.bookings)}
              </Panel>
            </div>
          </>
        );
      case "audit":
        return (
          <Panel
            title="Riwayat aktivitas"
            sub="100 aktivitas terbaru yang dapat Anda akses"
          >
            {activity()}
          </Panel>
        );
      case "knowledge":
        return (
          <OwnerTools
            type="knowledge"
            api={api}
            form={form}
            mutate={mutate}
            revision={refresh}
            editable={can(view, 2)}
          />
        );
      case "studio":
        return (
          <OwnerTools
            type="studio"
            api={api}
            form={form}
            mutate={mutate}
            revision={refresh}
            editable={can(view, 2)}
          />
        );
      case "integrations":
        return (
          <OwnerTools
            type="integrations"
            api={api}
            form={form}
            mutate={mutate}
            revision={refresh}
            editable={can(view, 2)}
          />
        );
      default:
        return null;
    }
  }

  if (!auth)
    return (
      <main className="loading">
        <h1>Kamalaya</h1>
        {error ? (
          <>
            <p role="alert">{error}</p>
            <button onClick={() => setRefresh((v) => v + 1)}>Coba lagi</button>
          </>
        ) : (
          <p>Memuat ruang kerja…</p>
        )}
      </main>
    );
  if (!auth.user)
    return (
      <Auth
        auth={auth}
        api={api}
        entered={() => {
          setAuth(null);
          setRefresh((v) => v + 1);
        }}
      />
    );
  const visible = menu.filter(([id]) =>
    id === "pos" ? canPage("pos") || can("cash") : canPage(id),
  );
  const title =
    page === "cash"
      ? "Kas & Pembayaran"
      : visible.find(([id]) => id === page)?.[1] || "Ringkasan";
  return (
    <>
      <a className="skip" href="#main">
        Langsung ke konten
      </a>
      <div className={`layout ${drawer ? "menu-open" : ""}`}>
        <aside className="sidebar">
          <div className="brand">
            <img
              src="/logo.png"
              alt="Kamalaya Family Reflexology"
              width="120"
              height="120"
            />
            <small>OPERATIONS SYSTEM</small>
          </div>
          <div className="nav-label">Ruang kerja</div>
          <nav className="nav" aria-label="Navigasi utama">
            {visible.map(([id, label, icon]) =>
              id === "pos" ? (
                <div className="nav-group" key={id}>
                  <button
                    className={["pos", "cash"].includes(page) ? "active" : ""}
                    aria-expanded={["pos", "cash"].includes(page)}
                    onClick={() => navigate(canPage("pos") ? "pos" : "cash")}
                  >
                    <Icon name={icon} />
                    <span>{label}</span>
                  </button>
                  {["pos", "cash"].includes(page) && (
                    <nav className="pos-submenu" aria-label="Submenu POS kasir">
                      {[
                        ["pos", "Agenda reservasi"],
                        ["cash", "Kas & Pembayaran"],
                      ]
                        .filter(([section]) => canPage(section))
                        .map(([section, name]) => (
                          <button
                            key={section}
                            className={page === section ? "active" : ""}
                            aria-current={page === section ? "page" : undefined}
                            onClick={() => navigate(section)}
                          >
                            {name}
                          </button>
                        ))}
                    </nav>
                  )}
                </div>
              ) : (
                <button
                  key={id}
                  className={page === id ? "active" : ""}
                  aria-current={page === id ? "page" : undefined}
                  onClick={() => navigate(id)}
                >
                  <Icon name={icon} />
                  <span>{label}</span>
                </button>
              ),
            )}
          </nav>
          <div className="sidebar-foot">
            <div className="local">Database lokal</div>
            <small>Ruang kerja pribadi · WIB</small>
          </div>
        </aside>
        <div className="workspace">
          <header className="topbar">
            <div className="top-left">
              <button
                className="icon mobile-menu"
                aria-label="Buka menu"
                aria-expanded={drawer}
                onClick={() => setDrawer((v) => !v)}
              >
                <Icon name="menu" />
              </button>
              <select
                aria-label="Cabang aktif"
                value={branch}
                onChange={(e) => {
                  setBranch(Number(e.target.value));
                  setModal(null);
                }}
              >
                {(
                  data?.branches || [{ id: branch, name: "Memuat cabang…" }]
                ).map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name}
                  </option>
                ))}
              </select>
              <input
                aria-label="Tanggal laporan"
                type="date"
                value={day}
                required
                onChange={(e) => {
                  if (e.target.value) setDay(e.target.value);
                }}
              />
            </div>
            <div className="top-right">
              <small className="desktop-only">
                Diperbarui {time(data?.clock)} WIB
              </small>
              <div className="avatar">
                {auth.user.name.slice(0, 1).toUpperCase()}
              </div>
              <div className="account">
                {auth.user.name}
                <small>{auth.user.role}</small>
              </div>
              <button
                className="icon ghost"
                aria-label="Keluar"
                onClick={async () => {
                  try {
                    await api("logout", {});
                    setData(null);
                    setModal(null);
                    setAuth(null);
                    setPage("dashboard");
                  } catch (e) {
                    setNotice(e.message);
                  }
                }}
              >
                <Icon name="logout" />
              </button>
            </div>
          </header>
          <main
            id="main"
            className={`page ${page === "reservations" ? "reservations-page" : ""}`}
          >
            <div className="heading">
              <div>
                <div className="eyebrow">Kamalaya / {title}</div>
                <h1>{page === "dashboard" ? "Semua lebih terarah." : title}</h1>
                {page === "dashboard" && (
                  <p>
                    Lihat kabar bisnis dan hal yang perlu perhatian hari ini.
                  </p>
                )}
              </div>
              <div className="actions">
                {can("reservations", 2) &&
                  ["dashboard", "operations", "reservations"].includes(
                    page,
                  ) && (
                    <button
                      className="primary"
                      onClick={() =>
                        page === "reservations"
                          ? focusReservationSchedule()
                          : navigate("reservations")
                      }
                    >
                      <Icon name="plus" />{" "}
                      {page === "reservations"
                        ? "Reservasi baru"
                        : "Transaksi baru"}
                    </button>
                  )}
                <button
                  className="icon ghost"
                  aria-label="Muat ulang data"
                  onClick={() => setRefresh((v) => v + 1)}
                >
                  <Icon name="activity" />
                </button>
              </div>
            </div>
            {error ? (
              <div className="form-error" role="alert">
                {error}
              </div>
            ) : data ? (
              content()
            ) : (
              <p role="status">Memuat data cabang…</p>
            )}
          </main>
        </div>
      </div>
      {modal && (
        <Modal
          key={modal.title}
          modal={modal}
          close={() => setModal(null)}
          submit={saveModal}
        />
      )}
      <div id="notice" role="status" aria-live="polite">
        {notice}
      </div>
      {can("chat") && (
        <Chat
          key={`${auth.user.id}-${branch}-${day}`}
          api={api}
          branch={branch}
          day={day}
        />
      )}
    </>
  );
}

function Auth({ auth, api, entered }) {
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  async function submit(e) {
    e.preventDefault();
    setBusy(true);
    setError("");
    const p = Object.fromEntries(new FormData(e.currentTarget));
    if (auth.setup_required) p.branches = [p.branch1, p.branch2];
    try {
      await api(auth.setup_required ? "setup" : "login", p);
      entered();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="auth">
      <section className="auth-story">
        <div className="brand">
          <img src="/logo.png" alt="Kamalaya" width="120" height="120" />
          <small>OPERATIONS SYSTEM</small>
        </div>
        <div>
          <div className="eyebrow">Kejelasan dalam setiap hari.</div>
          <h1>
            Ruang tenang.
            <br />
            Operasional
            <br />
            <span>tertata.</span>
          </h1>
          <p>
            Satu tempat untuk menyambut pelanggan, mengatur tim, dan melihat
            bisnis Anda tumbuh.
          </p>
        </div>
        <div className="orbit" />
        <footer>KAMALAYA · FAMILY REFLEXOLOGY</footer>
      </section>
      <main className="auth-form">
        <div className="eyebrow">Selamat datang</div>
        <h2>
          {auth.setup_required ? "Siapkan ruang kerja" : "Masuk ke Kamalaya"}
        </h2>
        <p>
          {auth.setup_required
            ? "Buat akun owner dan beri nama kedua cabang."
            : "Masuk dengan akun yang diberikan oleh owner."}
        </p>
        <form className="form-stack" onSubmit={submit}>
          {auth.setup_required && (
            <Input
              spec={field("Nama owner", "name", "text", "", {
                autoComplete: "name",
              })}
            />
          )}
          <Input
            spec={field("Email", "email", "email", "", {
              autoComplete: "username",
            })}
          />
          <Input
            spec={field("Password", "password", "password", "", {
              minLength: 10,
              maxLength: 128,
              autoComplete: auth.setup_required
                ? "new-password"
                : "current-password",
            })}
          />
          {auth.setup_required && (
            <>
              <Input spec={field("Nama cabang pertama", "branch1")} />
              <Input spec={field("Nama cabang kedua", "branch2")} />
            </>
          )}
          {error && (
            <div className="form-error" role="alert">
              {error}
            </div>
          )}
          <button className="primary" disabled={busy}>
            {busy
              ? "Memproses…"
              : auth.setup_required
                ? "Buat ruang kerja"
                : "Masuk"}
          </button>
        </form>
        <p className="auth-note">Database lokal · Akses sesuai peran</p>
      </main>
    </div>
  );
}

function Pos({ data, day, branch, api, saved, initial = null, cancel }) {
  const [customer, setCustomer] = useState(null);
  const [customerName, setCustomerName] = useState("");
  const [phone, setPhone] = useState("");
  const [pickingCustomer, setPickingCustomer] = useState(false);
  const services = [
    ...new Set(
      data.services.filter((item) => item.active).map((item) => item.name),
    ),
  ];
  const [therapistId, setTherapistId] = useState(initial?.therapist_id || "");
  const [name, setName] = useState(() => {
    const therapist = data.queue.find(
      (person) => person.id === initial?.therapist_id,
    );
    return initial
      ? services.find((service) =>
          data.services.some(
            (item) =>
              item.name === service &&
              therapist?.service_ids.includes(item.id) &&
              item.duration === initial.duration &&
              item.active &&
              item.price > 0,
          ),
        ) ||
          services[0] ||
          ""
      : services[0] || "";
  });
  const [duration, setDuration] = useState(initial?.duration || 60);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const key = useRef(null);
  const service = data.services.find(
    (s) => s.name === name && s.duration === duration,
  );
  const eligible = service
    ? data.queue.filter((person) => person.service_ids.includes(service.id))
    : [];
  const ready = service?.active && service.price > 0 && eligible.length > 0;
  useEffect(() => {
    if (
      therapistId &&
      !eligible.some((person) => person.id === Number(therapistId))
    )
      setTherapistId("");
  }, [service?.id, therapistId, data.queue]);
  const durations = data.services
    .filter((item) => item.name === name && item.active)
    .map((item) => item.duration)
    .sort((a, b) => a - b);
  async function submit(e) {
    e.preventDefault();
    setBusy(true);
    setError("");
    key.current ||= crypto.randomUUID();
    const p = Object.fromEntries(new FormData(e.currentTarget));
    try {
      await api("bookings", {
        ...p,
        customer_id: customer?.id || null,
        branch_id: branch,
        service_id: service.id,
        therapist_id: p.therapist_id ? Number(p.therapist_id) : null,
        request_key: key.current,
      });
      saved();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <form className="split" onSubmit={submit}>
      <div className="stack">
        <Panel title="Pilih treatment">
          <div className="service-list">
            {services.map((n) => (
              <button
                type="button"
                key={n}
                className={`service-choice ${n === name ? "active" : ""}`}
                aria-pressed={n === name}
                onClick={() => {
                  setName(n);
                  const choices = data.services.filter(
                    (item) => item.name === n && item.active,
                  );
                  if (!choices.some((item) => item.duration === duration))
                    setDuration(choices[0]?.duration || 60);
                }}
              >
                <strong>{n}</strong>
                <small>Perawatan & relaksasi</small>
              </button>
            ))}
          </div>
          <div className="segments section-gap">
            {durations.map((d) => (
              <button
                type="button"
                key={d}
                className={d === duration ? "active" : ""}
                aria-pressed={d === duration}
                onClick={() => setDuration(d)}
              >
                {d} menit
              </button>
            ))}
          </div>
        </Panel>
        <Panel title="Pelanggan & jadwal">
          {initial && (
            <div className="reservation-prefill">
              <strong>Dipilih dari tabel: {initial.therapist_name}</strong>
              <span>
                {day} · {time(initial.planned)} WIB · {initial.duration} menit
                treatment
              </span>
              <small>
                Jam, terapis, dan durasi sudah diisi. Kompetensi dan
                ketersediaan terapis diperiksa kembali saat menyimpan.
              </small>
            </div>
          )}
          <div className="customer-pos-picker">
            <button
              type="button"
              aria-expanded={pickingCustomer}
              onClick={() => setPickingCustomer((value) => !value)}
            >
              <Icon name="search" />
              {customer
                ? "Ganti customer tersimpan"
                : "Pilih customer tersimpan"}
            </button>
            {customer && (
              <div className="hint">
                Customer #{customer.id} · {customer.name}
                <button
                  type="button"
                  onClick={() => {
                    setCustomer(null);
                    setCustomerName("");
                    setPhone("");
                  }}
                >
                  Gunakan customer baru
                </button>
              </div>
            )}
            {pickingCustomer && (
              <CustomerPicker
                api={api}
                branch={branch}
                selected={customer?.id}
                onSelect={(value) => {
                  setCustomer(value);
                  setCustomerName(value.name);
                  setPhone(value.phone);
                  setPickingCustomer(false);
                }}
              />
            )}
          </div>
          <div className="form-grid">
            <label>
              Nama pelanggan
              <input
                name="customer"
                required
                maxLength={160}
                value={customerName}
                readOnly={Boolean(customer)}
                onChange={(e) => setCustomerName(e.target.value)}
              />
            </label>
            <label>
              Nomor telepon (opsional)
              <input
                name="phone"
                type="tel"
                maxLength={40}
                value={phone}
                readOnly={Boolean(customer)}
                onChange={(e) => setPhone(e.target.value)}
              />
            </label>
            <Input
              spec={choice(
                "Jenis kedatangan",
                "kind",
                [
                  ["walk-in", "Walk-in"],
                  ["reservasi", "Reservasi"],
                ],
                initial ? "reservasi" : "walk-in",
              )}
            />
            <Input
              spec={field(
                "Jadwal mulai (WIB)",
                "planned",
                "datetime-local",
                initial?.planned ||
                  (day === data.clock.slice(0, 10)
                    ? data.clock.slice(0, 16)
                    : `${day}T11:00`),
              )}
            />
            <label>
              Terapis
              <select
                name="therapist_id"
                value={therapistId}
                onChange={(event) => setTherapistId(event.target.value)}
              >
                <option value="">Giliran otomatis saat mulai</option>
                {eligible.map((person) => (
                  <option key={person.id} value={person.id}>
                    {person.name} ·{" "}
                    {person.busy
                      ? "Sedang melayani"
                      : person.arrived && person.available
                        ? "Hadir & tersedia"
                        : "Sesuai assignment jasa"}
                  </option>
                ))}
              </select>
              <small>
                Hanya terapis dengan assignment jasa dan durasi yang sesuai.
              </small>
            </label>
          </div>
        </Panel>
      </div>
      <Panel title="Ringkasan transaksi">
        <div className="form-stack">
          <h2>{name}</h2>
          <p>{duration} menit</p>
          <div className="summary-row">
            <span>Total</span>
            <strong className="summary-total">
              {ready ? rupiah(service.price) : "Belum diatur"}
            </strong>
          </div>
          <p className="muted">
            Pembayaran dicatat dari detail transaksi setelah tersimpan.
          </p>
          {!ready && (
            <div className="hint warning">
              {!service || !service.price
                ? "Atur jasa dan tarif melalui Produk / Jasa."
                : "Belum ada terapis yang memiliki assignment jasa ini. Atur melalui Jadwal & tim."}
            </div>
          )}
          {error && (
            <div className="form-error" role="alert">
              {error}
            </div>
          )}
          <button className="primary" disabled={!ready || busy}>
            {busy
              ? "Menyimpan…"
              : initial
                ? "Simpan reservasi"
                : "Simpan transaksi"}
          </button>
          {cancel && (
            <button type="button" disabled={busy} onClick={cancel}>
              Batal reservasi
            </button>
          )}
        </div>
      </Panel>
    </form>
  );
}

function OwnerTools({ type, api, form, mutate, revision, editable }) {
  const [result, setResult] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const path = type === "knowledge" ? "ai/knowledge" : type;
  useEffect(() => {
    const controller = new AbortController();
    api(path, undefined, controller.signal)
      .then(setResult)
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [path, api, revision]);
  function knowledge(item = {}) {
    form(
      item.id ? "Edit pengetahuan" : "Tambah pengetahuan",
      [
        field("Judul", "title", "text", item.title || "", { maxLength: 120 }),
        field("Isi", "body", "textarea", item.body || "", { maxLength: 16000 }),
        choice(
          "Akses",
          "audience",
          [
            ["team", "Seluruh tim"],
            ["owner", "Owner"],
          ],
          item.audience || "team",
        ),
        field("Aktif", "active", "checkbox", item.active ?? true),
      ],
      (p) => mutate(path, { ...p, id: item.id }),
    );
  }
  function draft(item = {}) {
    form(
      item.id ? "Revisi draft" : "Draft konten baru",
      [
        field("Judul", "title", "text", item.title || "", { maxLength: 120 }),
        field("Brief", "brief", "textarea", item.brief || "", {
          maxLength: 1200,
        }),
        choice(
          "Platform",
          "platform",
          [
            ["Instagram Reels", "Instagram Reels"],
            ["TikTok", "TikTok"],
          ],
          item.platform || "Instagram Reels",
        ),
        choice(
          "Durasi",
          "duration",
          [
            [20, "20 detik"],
            [30, "30 detik"],
            [40, "40 detik"],
          ],
          item.duration || 30,
        ),
        field("Gaya", "tone", "text", item.tone || "Hangat dan tenang"),
        field("Tujuan", "goal", "text", item.goal || "Pengenalan layanan"),
        field(
          "Sumber, bukti, dan tanggal observasi",
          "sources",
          "textarea",
          item.sources || "",
          { required: false, maxLength: 16000 },
        ),
        field("Script", "script", "textarea", item.script || "", {
          required: false,
          maxLength: 20000,
        }),
      ],
      (p) => mutate(path, { ...p, id: item.id, duration: Number(p.duration) }),
      item.id
        ? "Menyimpan revisi akan mengulang evaluasi dari riset."
        : "Isi bukti sebelum menjalankan tahap AI.",
    );
  }
  async function advance(item, action) {
    setBusy(true);
    setError("");
    try {
      await mutate(`studio/${item.id}/${action}`, {});
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  if (error && !result)
    return (
      <div role="alert" className="form-error">
        {error}
      </div>
    );
  if (!result) return <p>Memuat…</p>;
  if (type === "integrations")
    return (
      <div className="stack">
        {result.items.map((item) => (
          <Panel key={item.provider} title={item.name}>
            <p>
              {item.configured
                ? `Tersimpan · ${item.masked}`
                : "Belum dikonfigurasi"}
            </p>
            <div className="actions section-gap">
              <button
                disabled={!editable}
                onClick={() =>
                  form(
                    `API key ${item.name}`,
                    [
                      field("API key", "key", "password", "", {
                        minLength: 8,
                        maxLength: 4096,
                        autoComplete: "off",
                      }),
                    ],
                    (p) => mutate(`integrations/${item.provider}`, p),
                  )
                }
              >
                {item.configured ? "Ganti key" : "Tambah key"}
              </button>
              {item.configured && (
                <button
                  disabled={!editable}
                  onClick={() =>
                    form(
                      "Hapus API key",
                      [],
                      () =>
                        mutate(`integrations/${item.provider}`, {
                          action: "delete",
                        }),
                      `Hapus key ${item.name} dari penyimpanan lokal.`,
                    )
                  }
                >
                  Hapus key
                </button>
              )}
            </div>
          </Panel>
        ))}
      </div>
    );
  return (
    <div className="stack">
      <div className="actions">
        <button
          className="primary"
          disabled={!editable}
          onClick={() => (type === "knowledge" ? knowledge() : draft())}
        >
          {type === "knowledge" ? "Tambah pengetahuan" : "Draft baru"}
        </button>
        <span className="muted">
          AI {result.connected ? "dikonfigurasi" : "belum terhubung"}
        </span>
      </div>
      {error && (
        <div role="alert" className="form-error">
          {error}
        </div>
      )}
      {!result.items.length && <Empty />}
      {result.items.map((item) => (
        <Panel
          key={item.id}
          title={item.title}
          action={
            <button
              className="small"
              disabled={!editable || busy || item.status === "processing"}
              onClick={() =>
                type === "knowledge" ? knowledge(item) : draft(item)
              }
            >
              Edit
            </button>
          }
        >
          {type === "knowledge" ? (
            <>
              <p className="knowledge-preview">{item.body}</p>
              <small>
                {item.audience === "owner" ? "Owner" : "Seluruh tim"} ·{" "}
                {item.active ? "Aktif" : "Nonaktif"}
              </small>
            </>
          ) : (
            <>
              <div className="row">
                <Badge>{item.status}</Badge>
                <small>
                  Revisi {item.revision} · {item.stage}/5 tahap
                </small>
              </div>
              <p className="section-gap">{item.brief}</p>
              <pre className="output-text">{item.script}</pre>
              <div className="actions section-gap">
                <button
                  disabled={!editable || busy || item.status !== "draft"}
                  onClick={() => advance(item, "advance")}
                >
                  {busy
                    ? "Menjalankan…"
                    : `Jalankan ${result.stages[item.stage] || "tahap berikut"}`}
                </button>
                {item.status === "ready" && (
                  <button
                    className="primary"
                    disabled={!editable || busy}
                    onClick={() => advance(item, "approve")}
                  >
                    Setujui versi
                  </button>
                )}
                <button
                  onClick={() => {
                    const blob = new Blob([item.title, "\n\n", item.script], {
                      type: "text/plain;charset=utf-8",
                    });
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement("a");
                    a.href = url;
                    a.download = `kamalaya-draft-${item.id}.txt`;
                    a.click();
                    URL.revokeObjectURL(url);
                  }}
                >
                  Unduh teks
                </button>
              </div>
              {JSON.parse(item.outputs).map((output, i) => (
                <details className="section-gap" key={i}>
                  <summary>{result.stages[i]}</summary>
                  <pre className="output-text">{output.text}</pre>
                  {output.evidence && <p>{output.evidence}</p>}
                  {output.scores && (
                    <pre className="output-text">
                      {JSON.stringify(output.scores, null, 2)}
                    </pre>
                  )}
                </details>
              ))}
            </>
          )}
        </Panel>
      ))}
    </div>
  );
}

function Chat({ api, branch, day }) {
  const [open, setOpen] = useState(false);
  const [history, setHistory] = useState([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const end = useRef(null);
  useEffect(() => {
    if (open) end.current?.scrollIntoView({ block: "nearest" });
  }, [history, open]);
  async function send(e) {
    e.preventDefault();
    const form = e.currentTarget;
    const message = new FormData(form).get("message");
    setBusy(true);
    setError("");
    try {
      const answer = await api(`ai/chat?branch=${branch}&day=${day}`, {
        message,
        history: history.slice(-12),
      });
      setHistory((h) => [
        ...h,
        { role: "user", content: message },
        { role: "assistant", content: answer.answer },
      ]);
      form.reset();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div id="ai-root">
      <button
        id="ai-toggle"
        aria-expanded={open}
        aria-controls="ai-chat"
        onClick={() => setOpen((v) => !v)}
      >
        ✦ Tanya Kamalaya
      </button>
      {open && (
        <section id="ai-chat" aria-label="Chat Kamalaya">
          <header>
            <div>
              <h2>Tanya Kamalaya</h2>
              <small>Konteks sesuai akses dan cabang</small>
            </div>
            <button
              disabled={busy}
              onClick={() => {
                setHistory([]);
                setError("");
              }}
            >
              Chat baru
            </button>
          </header>
          <div id="ai-messages" aria-live="polite">
            {history.length ? (
              history.map((m, i) => (
                <div className="ai-message" key={i}>
                  <strong>{m.role === "user" ? "Anda" : "Kamalaya"}</strong>
                  <p>{m.content}</p>
                </div>
              ))
            ) : (
              <p className="muted">
                Tanyakan tentang operasional pada tanggal terpilih.
              </p>
            )}
            <div ref={end} />
          </div>
          <form id="ai-form" onSubmit={send}>
            <label>
              Pertanyaan
              <textarea name="message" maxLength={4000} required />
            </label>
            {error && (
              <p id="ai-error" role="alert">
                {error}
              </p>
            )}
            <button className="primary" disabled={busy}>
              {busy ? "Memproses…" : "Kirim"}
            </button>
          </form>
        </section>
      )}
    </div>
  );
}
