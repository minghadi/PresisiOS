"use client";

import { useEffect, useState } from "react";

const money = (value) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);

export default function Catalog({ api, branch, branchName, owner, editable, open, close, changed }) {
  const [items, setItems] = useState(null);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);
  const [filter, setFilter] = useState("all");
  const [search, setSearch] = useState("");
  const [notice, setNotice] = useState("");
  useEffect(() => {
    const controller = new AbortController();
    setItems(null);
    api(`catalog?branch=${branch}`, undefined, controller.signal)
      .then((result) => {
        setItems(result.items);
        setError("");
      })
      .catch((e) => {
        if (e.name !== "AbortError") setError(e.message);
      });
    return () => controller.abort();
  }, [api, branch, revision]);
  function saved() {
    close();
    setRevision((v) => v + 1);
    changed();
    setNotice("Katalog tersimpan.");
  }
  function edit(item = null) {
    open({
      title: item ? "Edit Produk / Jasa" : "Tambah Produk / Jasa",
      content: (
        <CatalogForm item={item} branch={branch} branchName={branchName} owner={owner} api={api} saved={saved} cancel={close} />
      ),
    });
  }
  function remove(item) {
    open({
      title: "Hapus item katalog",
      description: `Hapus ${item.name}${item.duration ? ` · ${item.duration} menit` : ""} dari penawaran ${branchName}? Riwayat transaksi tetap tersimpan.`,
      fields: [],
      label: "Hapus item",
      action: async () => {
        await api("catalog", {
          action: "delete",
          kind: item.kind,
          id: item.id,
          version: item.version,
          price_version: item.price_version,
          branch_id: branch,
        });
        saved();
      },
    });
  }
  const visible = items?.filter(
    (item) =>
      (filter === "all" || item.kind === filter) &&
      item.name
        .toLocaleLowerCase("id")
        .includes(search.toLocaleLowerCase("id")),
  );
  return (
    <div className="stack">
      <section className="panel">
        <div className="panel-head">
          <div>
            <h2>Produk / Jasa</h2>
            <small>
              Harga dan status penawaran untuk {branchName}. Pilih cabang di bagian atas untuk mengatur daftar harga cabang lain.
            </small>
          </div>
          {editable && (
            <button className="primary" onClick={() => edit()}>
              Tambah Produk / Jasa
            </button>
          )}
        </div>
        <div className="panel-body catalog-filters">
          <label>
            Cari item
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Nama produk atau jasa"
            />
          </label>
          <label>
            Jenis
            <select value={filter} onChange={(e) => setFilter(e.target.value)}>
              <option value="all">Semua</option>
              <option value="product">Produk</option>
              <option value="service">Jasa</option>
            </select>
          </label>
        </div>
        {notice && (
          <p className="panel-body hint" role="status">
            {notice}
          </p>
        )}
        {error && (
          <p role="alert" className="form-error">
            {error}{" "}
            <button onClick={() => setRevision((v) => v + 1)}>
              Muat ulang
            </button>
          </p>
        )}
        {!items ? (
          <p role="status" className="panel-body">
            Memuat katalog…
          </p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Nama</th>
                  <th>Jenis</th>
                  <th>Durasi</th>
                  <th>Harga</th>
                  <th>Status</th>
                  <th>Aksi</th>
                </tr>
              </thead>
              <tbody>
                {visible.map((item) => (
                  <tr key={`${item.kind}-${item.id}`}>
                    <td>
                      <strong>{item.name}</strong>
                      <small>
                        {item.kind === "service"
                          ? item.duration===0 ? "Tambahan tanpa waktu treatment" : "Dapat diassign ke terapis"
                          : "Tanpa assignment terapis"}
                      </small>
                    </td>
                    <td>
                      <span
                        className={`badge ${item.kind === "service" ? "amber" : "green"}`}
                      >
                        {item.kind === "service" ? "Jasa" : "Produk"}
                      </span>
                    </td>
                    <td>{item.kind==="service" && item.duration===0?"Add On":item.duration ? `${item.duration} menit` : "—"}</td>
                    <td className="num">
                      {item.price == null ? "Belum diatur" : money(item.price)}
                    </td>
                    <td>{item.active ? "Aktif" : "Nonaktif"}</td>
                    <td>
                      <div className="actions">
                        {editable && (
                          <>
                            <button
                              className="small"
                              onClick={() => edit(item)}
                            >
                              Edit
                            </button>
                            <button
                              className="small"
                              onClick={() => remove(item)}
                            >
                              Hapus
                            </button>
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {!visible.length && (
              <p className="empty">Tidak ada item yang sesuai.</p>
            )}
          </div>
        )}
      </section>
    </div>
  );
}

function CatalogForm({ item, branch, branchName, owner, api, saved, cancel }) {
  const [kind, setKind] = useState(item?.kind || "service");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    const values = Object.fromEntries(new FormData(event.currentTarget));
    try {
      await api("catalog", {
        action: item ? "edit" : "create",
        kind,
        id: item?.id,
        version: item?.version,
        price_version: item?.price_version,
        branch_id: branch,
        name: values.name,
        price: Number(values.price),
        duration: kind === "service" ? Number(values.duration) : null,
        active: values.active === "1",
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
      <p className="hint">Harga dan status penawaran berlaku untuk <strong>{branchName}</strong>.</p>
      <label>
        Jenis
        <select
          value={kind}
          disabled={Boolean(item) || busy}
          onChange={(e) => setKind(e.target.value)}
        >
          <option value="service">Jasa</option>
          <option value="product">Produk</option>
        </select>
      </label>
      <label>
        Nama
        <input
          name="name"
          required
          maxLength={120}
          defaultValue={item?.name || ""}
          readOnly={Boolean(item) && !owner}
        />
      </label>
      {kind === "service" && (
        <label>
          Durasi jasa
          <select name="duration" defaultValue={item?.duration ?? 60} disabled={Boolean(item) && !owner}>
            <option value={0}>Add On — tanpa durasi</option>
            {[30, 60, 90, 120].map((value) => (
              <option key={value} value={value}>
                {value} menit
              </option>
            ))}
          </select>
          {item && !owner && <input type="hidden" name="duration" value={item.duration}/>}
        </label>
      )}
      <label>
        Harga (Rp)
        <input
          name="price"
          type="number"
          min={1}
          max={1000000000}
          step={1}
          required
          defaultValue={item?.price ?? ""}
        />
      </label>
      <label>
        Status
        <select name="active" defaultValue={item?.active ?? 1}>
          <option value="1">Aktif</option>
          <option value="0">Nonaktif</option>
        </select>
      </label>
      <p className="hint">
        Nama dan durasi merupakan identitas item bersama. Perubahan nama/durasi hanya oleh Owner dan berlaku di seluruh cabang. Harga, status, dan penghapusan penawaran hanya berlaku di cabang ini.
      </p>
      <p className="hint">
        {kind === "service"
          ? "Treatment berdurasi diatur melalui Jadwal & tim → Assignment jasa terapis. Add On mengikuti terapis reservasi tanpa menambah durasi."
          : "Produk tidak membutuhkan durasi atau assignment terapis."}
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
          {busy ? "Menyimpan…" : "Simpan item"}
        </button>
      </div>
    </form>
  );
}
