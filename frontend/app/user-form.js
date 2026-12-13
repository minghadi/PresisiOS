"use client";

import { useState } from "react";

const roles = [
  ["owner", "Owner"],
  ["terapis", "Terapis"],
  ["manager", "Manager"],
  ["kasir", "Kasir"],
  ["ob", "OB"],
];
const days = ["Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu", "Minggu"];

export default function UserForm({
  user,
  branches,
  branch,
  services,
  save,
  cancel,
  onBusy,
  allowedRoles = roles.map(([role]) => role),
}) {
  const [role, setRole] = useState(user.role || "terapis");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const credentialsRequired = !user.id || user.login_enabled === 0;
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    onBusy(true);
    setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    try {
      await save({
        ...values,
        id: user.id,
        kind: "user",
        role,
        branch_id: Number(values.branch_id),
        off_day: Number(values.off_day),
        active: values.active === "1",
        service_ids:
          role === "terapis"
            ? services
                .filter((_, index) => values[`skill${index}`] === "on")
                .map((service) => service.id)
            : [],
      });
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
      onBusy(false);
    }
  }
  return (
    <form className="form-stack" onSubmit={submit}>
      <label>
        Nama
        <input
          name="name"
          defaultValue={user.name || ""}
          required
          maxLength={160}
        />
      </label>
      <label>
        Peran
        <select
          name="role"
          value={role}
          onChange={(event) => setRole(event.target.value)}
        >
          {roles
            .filter(([value]) => allowedRoles.includes(value))
            .map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
        </select>
      </label>
      {role !== "terapis" && (
        <>
          <label>
            Email
            <input
              name="email"
              type="email"
              defaultValue={user.email || ""}
              required
              maxLength={160}
              autoComplete="off"
            />
          </label>
          <label>
            {credentialsRequired ? "Password awal" : "Password baru (opsional)"}
            <input
              name="password"
              type="password"
              required={credentialsRequired}
              minLength={10}
              maxLength={128}
              autoComplete="new-password"
            />
          </label>
        </>
      )}
      <label>
        Cabang
        <select name="branch_id" defaultValue={user.branch_id || branch}>
          {branches.map((item) => (
            <option key={item.id} value={item.id}>
              {item.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        Libur tetap
        <select name="off_day" defaultValue={user.off_day ?? 6}>
          {days.map((day, index) => (
            <option key={day} value={index}>
              {day}
            </option>
          ))}
        </select>
      </label>
      <div className="form-grid">
        <label>
          Mulai shift
          <input
            name="shift_start"
            type="time"
            defaultValue={user.shift_start || "11:00"}
            required
          />
        </label>
        <label>
          Akhir shift
          <input
            name="shift_end"
            type="time"
            defaultValue={user.shift_end || "20:00"}
            required
          />
        </label>
      </div>
      <label>
        Status
        <select name="active" defaultValue={user.active ?? 1}>
          <option value="1">Aktif</option>
          <option value="0">Nonaktif</option>
        </select>
      </label>
      {role === "terapis" && (
        <div className="form-stack">
          <strong>Jasa yang dapat dikerjakan</strong>
          {services.map((service, index) => (
            <label className="check" key={service.id}>
              <input
                name={`skill${index}`}
                type="checkbox"
                defaultChecked={user.service_ids.includes(service.id)}
              />
              {service.name} · {service.duration} menit
            </label>
          ))}
        </div>
      )}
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
          {busy ? "Menyimpan…" : "Simpan pengguna"}
        </button>
      </div>
    </form>
  );
}
