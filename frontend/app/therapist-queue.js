"use client";

import { useEffect, useRef, useState } from "react";

export default function TherapistQueue({
  rows,
  revision,
  branch,
  day,
  today,
  editable,
  api,
  saved,
}) {
  const [order, setOrder] = useState(rows.map((row) => row.id));
  const [busy, setBusy] = useState(false);
  const [dragging, setDragging] = useState(null);
  const [error, setError] = useState("");
  const drag = useRef(null);
  const canEdit = editable && day >= today && !busy;
  useEffect(() => {
    if (!drag.current && !busy) setOrder(rows.map((row) => row.id));
  }, [rows, busy]);
  function moved(ids, id, target) {
    const result = ids.filter((value) => value !== id);
    result.splice(ids.indexOf(target), 0, id);
    return result;
  }
  async function save(ids, expected) {
    if (ids.join() === rows.map((row) => row.id).join()) return;
    setBusy(true);
    setError("");
    setOrder(ids);
    try {
      await api("queue-order", {
        branch_id: branch,
        day,
        order: ids,
        revision: expected,
      });
      saved();
    } catch (e) {
      setError(e.message);
      setOrder(rows.map((row) => row.id));
    } finally {
      setBusy(false);
    }
  }
  function start(event, id) {
    if (!canEdit || event.button !== 0 || !event.isPrimary) return;
    event.preventDefault();
    event.currentTarget.focus();
    event.currentTarget.setPointerCapture(event.pointerId);
    drag.current = {
      id,
      order: [...order],
      revision,
      pointer: event.pointerId,
    };
    setDragging(id);
    setError("");
  }
  function move(event) {
    const active = drag.current;
    if (!active || active.pointer !== event.pointerId) return;
    const target = document
      .elementFromPoint(event.clientX, event.clientY)
      ?.closest("[data-queue-person]");
    const id = Number(target?.dataset.queuePerson);
    if (!id || id === active.id || !active.order.includes(id)) return;
    active.order = moved(active.order, active.id, id);
    setOrder([...active.order]);
  }
  function finish(event) {
    const active = drag.current;
    if (!active || active.pointer !== event.pointerId) return;
    drag.current = null;
    setDragging(null);
    save(active.order, active.revision);
  }
  function cancel() {
    drag.current = null;
    setDragging(null);
    setOrder(rows.map((row) => row.id));
  }
  useEffect(() => {
    window.addEventListener("blur", cancel);
    return () => window.removeEventListener("blur", cancel);
  }, [rows]);
  return (
    <div className="therapist-queue" aria-busy={busy}>
      {editable && (
        <p className="queue-help">
          Tarik pegangan untuk mengatur prioritas. Urutan disimpan per tanggal
          dan cabang. Terapis yang mulai treatment berpindah ke urutan terakhir.
        </p>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      {busy && (
        <p role="status" className="queue-help">
          Menyimpan urutan…
        </p>
      )}
      <ol
        className="queue-list"
        aria-label="Urutan giliran terapis"
        onPointerMove={move}
        onPointerUp={finish}
        onPointerCancel={cancel}
      >
        {order.map((id, index) => {
          const person = rows.find((row) => row.id === id);
          if (!person) return null;
          return (
            <li
              key={id}
              data-queue-person={id}
              className={`queue-row ${dragging === id ? "dragging" : ""}`}
            >
              {editable && (
                <button
                  className="queue-handle"
                  disabled={!canEdit}
                  aria-label={`Geser urutan ${person.name}`}
                  onPointerDown={(event) => start(event, id)}
                  onKeyDown={(event) => {
                    if (event.key === "Escape") cancel();
                    if (["ArrowUp", "ArrowDown"].includes(event.key)) {
                      event.preventDefault();
                      const next = index + (event.key === "ArrowUp" ? -1 : 1);
                      if (canEdit && order[next])
                        save(moved(order, id, order[next]), revision);
                    }
                  }}
                >
                  ⠿
                </button>
              )}
              <span className="rank">{index + 1}</span>
              <div className="grow">
                <strong>{person.name}</strong>
                <small>
                  {person.skills?.join(", ") || "Belum ada assignment jasa"}
                </small>
                <small>
                  {person.previous_count} treatment terakhir ·{" "}
                  {person.arrived
                    ? `Hadir ${person.arrived.slice(11, 16)}`
                    : "Belum hadir"}
                </small>
              </div>
              <span
                className={`badge ${person.working && person.arrived && person.available && !person.busy ? "green" : "amber"}`}
              >
                {!person.working
                  ? "Libur"
                  : person.busy
                    ? "berlangsung"
                    : !person.arrived
                      ? "Belum hadir"
                      : !person.available
                        ? "Istirahat"
                        : "tersedia"}
              </span>
              {editable && (
                <div className="queue-arrows">
                  <button
                    className="small"
                    aria-label={`Naikkan ${person.name}`}
                    disabled={!canEdit || index === 0}
                    onClick={() =>
                      save(moved(order, id, order[index - 1]), revision)
                    }
                  >
                    ↑
                  </button>
                  <button
                    className="small"
                    aria-label={`Turunkan ${person.name}`}
                    disabled={!canEdit || index === order.length - 1}
                    onClick={() =>
                      save(moved(order, id, order[index + 1]), revision)
                    }
                  >
                    ↓
                  </button>
                </div>
              )}
            </li>
          );
        })}
      </ol>
      {!rows.length && (
        <p className="empty">Tambahkan terapis aktif untuk mengatur giliran.</p>
      )}
    </div>
  );
}
