import { useEffect, useRef, useState } from "react";
import {
  buildSchedule,
  formatMinute,
  jobsInSlot,
  reservationSelection,
} from "./schedule.mjs";

const statusLabels = {
  menunggu: "Menunggu",
  berlangsung: "Berlangsung",
  selesai: "Selesai",
};

export default function TherapistSchedule({
  data,
  day,
  onDayChange,
  onBooking,
  onReserve,
  error,
}) {
  const schedule = buildSchedule(data, day);
  const { therapists, jobs, slots, today, now, unassigned } = schedule;
  const [selection, setSelection] = useState(null);
  const [selectionError, setSelectionError] = useState("");
  const drag = useRef(null);
  const preview = selection
    ? reservationSelection(schedule, day, selection)
    : null;
  function cancelSelection() {
    drag.current = null;
    setSelection(null);
  }
  useEffect(() => {
    window.addEventListener("blur", cancelSelection);
    return () => window.removeEventListener("blur", cancelSelection);
  }, []);
  function startSelection(event, person, slot) {
    if (!onReserve || event.button !== 0 || !event.isPrimary) return;
    event.preventDefault();
    event.currentTarget.focus({ preventScroll: true });
    event.currentTarget.setPointerCapture(event.pointerId);
    const next = {
      therapistId: person.id,
      anchor: slot.start,
      current: slot.start,
      pointerId: event.pointerId,
      outside: false,
    };
    drag.current = next;
    setSelection(next);
    setSelectionError("");
  }
  function moveSelection(event) {
    const current = drag.current;
    if (!current || current.pointerId !== event.pointerId) return null;
    const cell = document
      .elementFromPoint(event.clientX, event.clientY)
      ?.closest("[data-schedule-cell]");
    const outside =
      !cell || Number(cell.dataset.therapist) !== current.therapistId;
    const next = {
      ...current,
      outside,
      current: outside ? current.current : Number(cell.dataset.start),
    };
    drag.current = next;
    setSelection(next);
    return next;
  }
  function finishSelection(event) {
    const current = moveSelection(event);
    if (!current) return;
    event.preventDefault();
    cancelSelection();
    if (current.outside) {
      setSelectionError(
        "Pilihan dibatalkan. Tarik waktu pada satu kolom terapis, lalu lepas di dalam tabel.",
      );
      return;
    }
    const draft = reservationSelection(schedule, day, current);
    if (draft.error) setSelectionError(draft.error);
    else onReserve(draft);
  }
  function chooseSlot(person, slot) {
    const draft = reservationSelection(schedule, day, {
      therapistId: person.id,
      anchor: slot.start,
      current: slot.start,
    });
    if (draft.error) setSelectionError(draft.error);
    else {
      setSelectionError("");
      onReserve(draft);
    }
  }
  return (
    <section
      className="panel therapist-schedule"
      aria-labelledby="schedule-title"
    >
      <div className="panel-head">
        <div>
          <h2 id="schedule-title">Alokasi kerja terapis</h2>
          <small>
            {new Intl.DateTimeFormat("id-ID", {
              dateStyle: "full",
              timeZone: "Asia/Jakarta",
            }).format(new Date(`${day}T00:00:00+07:00`))}{" "}
            · WIB
          </small>
        </div>
        <div className="schedule-controls">
          <label className="schedule-date">
            Tanggal jadwal terapis
            <input
              type="date"
              value={day}
              required
              onChange={(event) => {
                if (event.target.value) {
                  cancelSelection();
                  setSelectionError("");
                  onDayChange(event.target.value);
                }
              }}
            />
          </label>
          <div className="schedule-sync" role="status">
            <strong>
              {error ? "Pembaruan tertunda" : "Otomatis setiap 5 detik"}
            </strong>
            <small>
              Terakhir {data.clock.slice(11, 19).replaceAll(":", ".")} WIB
            </small>
          </div>
        </div>
      </div>
      {error && (
        <p className="schedule-error" role="alert">
          {error} Menampilkan data terakhir yang berhasil dimuat.
        </p>
      )}
      <div className="schedule-legend" aria-label="Keterangan jadwal">
        <span className="schedule-key menunggu">Menunggu</span>
        <span className="schedule-key berlangsung">Berlangsung</span>
        <span className="schedule-key selesai">Selesai</span>
        <span className="schedule-key unavailable">Di luar shift / libur</span>
      </div>
      <div className="schedule-selection-help">
        <p>
          <strong>
            {onReserve
              ? "Reservasi langsung dari tabel."
              : "Jadwal alokasi terapis · Akses lihat."}
          </strong>{" "}
          Tarik slot kosong ke bawah atau ke atas pada kolom satu terapis, lalu
          lepas. Klik satu slot untuk 30 menit; durasi bisa diubah pada form.
        </p>
        <small>
          Rentang pilihan adalah durasi treatment. Buffer kedatangan 15 menit
          dihitung di luar rentang.
        </small>
        <div
          className={`schedule-selection-status ${selectionError || preview?.error || selection?.outside ? "invalid" : ""}`}
          role="status"
          aria-live="polite"
        >
          {selection
            ? selection.outside
              ? "Tetap pada kolom terapis yang dipilih. Lepas di luar kolom untuk membatalkan."
              : preview.error ||
                `${preview.therapist_name} · ${formatMinute(preview.start)}–${formatMinute(preview.end)} WIB · ${preview.duration} menit. Lepas untuk mengisi reservasi.`
            : selectionError ||
              "Keyboard: fokus pada slot kosong lalu tekan Enter. Tekan Escape untuk membatalkan pilihan."}
        </div>
      </div>
      {therapists.length ? (
        <div
          className="schedule-scroll"
          onPointerMove={moveSelection}
          onPointerUp={finishSelection}
          onPointerCancel={cancelSelection}
          onLostPointerCapture={cancelSelection}
          onKeyDown={(event) => {
            if (event.key === "Escape") {
              cancelSelection();
              setSelectionError("");
            }
          }}
          tabIndex={0}
          role="region"
          aria-label="Jadwal terapis dalam interval 30 menit"
        >
          <table
            className="schedule-table"
            style={{ "--schedule-width": `${64 + therapists.length * 110}px` }}
          >
            <caption className="sr-only">
              Alokasi treatment per terapis dalam interval 30 menit. Pilih
              treatment untuk membuka detail. Tarik slot kosong pada satu kolom
              terapis untuk membuat reservasi.
            </caption>
            <thead>
              <tr>
                <th scope="col" className="schedule-time">
                  Waktu WIB
                </th>
                {therapists.map((person) => (
                  <th scope="col" key={person.id}>
                    <strong>{person.name}</strong>
                    <small>
                      {person.start == null
                        ? "Alokasi tercatat"
                        : `${person.shift_start}–${person.shift_end}`}
                    </small>
                    <span className="schedule-attendance">
                      {!person.working
                        ? "Libur / di luar jadwal"
                        : !today
                          ? "Terjadwal"
                          : !person.attendance
                            ? "Belum hadir"
                            : person.attendance.available
                              ? "Hadir"
                              : "Istirahat"}
                    </span>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {slots.map((slot) => {
                const current = today && slot.start <= now && now < slot.end;
                return (
                  <tr
                    key={slot.start}
                    className={current ? "schedule-now" : ""}
                  >
                    <th scope="row" className="schedule-time">
                      <time>{formatMinute(slot.start)}</time>
                      <small>{formatMinute(slot.end)}</small>
                      {current && (
                        <span className="schedule-current">Sekarang</span>
                      )}
                    </th>
                    {therapists.map((person) => {
                      const allocations = jobsInSlot(jobs, person.id, slot);
                      const inShift =
                        person.working &&
                        person.start < slot.end &&
                        person.end > slot.start;
                      const single = reservationSelection(schedule, day, {
                        therapistId: person.id,
                        anchor: slot.start,
                        current: slot.start,
                      });
                      const selectable =
                        Boolean(onReserve) &&
                        !allocations.length &&
                        !single.error;
                      const selected =
                        selection?.therapistId === person.id &&
                        slot.start >=
                          Math.min(selection.anchor, selection.current) &&
                        slot.start <=
                          Math.max(selection.anchor, selection.current);
                      return (
                        <td
                          key={person.id}
                          data-schedule-cell=""
                          data-therapist={person.id}
                          data-start={slot.start}
                          className={`${inShift ? "" : "schedule-unavailable"} ${selected ? `schedule-selected ${preview?.error || selection.outside ? "invalid" : ""}` : ""}`}
                        >
                          {allocations.length ? (
                            allocations.map((job) => {
                              const booking = job.booking;
                              const label =
                                statusLabels[booking.status] || booking.status;
                              const fullTime = `${formatMinute(job.start)}–${formatMinute(job.end)}`;
                              return (
                                <button
                                  type="button"
                                  key={booking.id}
                                  className={`schedule-booking ${booking.status}`}
                                  onClick={() => onBooking(booking)}
                                  title={`#${booking.id} · ${booking.customer} · ${booking.service_name} · ${fullTime} · ${label}`}
                                  aria-label={`Transaksi #${booking.id}, ${booking.customer}, ${booking.service_name}, ${fullTime} WIB, ${label}`}
                                >
                                  <strong>{booking.customer}</strong>
                                  <small>
                                    {formatMinute(
                                      Math.max(job.start, slot.start),
                                    )}
                                    –{formatMinute(Math.min(job.end, slot.end))}{" "}
                                    · {label}
                                  </small>
                                  <span>
                                    #{booking.id} · {booking.service_name}
                                  </span>
                                </button>
                              );
                            })
                          ) : selectable ? (
                            <button
                              type="button"
                              className="schedule-slot"
                              aria-label={`Reservasi ${person.name}, ${formatMinute(slot.start)}–${formatMinute(slot.end)} WIB, 30 menit`}
                              onPointerDown={(event) =>
                                startSelection(event, person, slot)
                              }
                              onClick={(event) => {
                                if (event.detail === 0)
                                  chooseSlot(person, slot);
                              }}
                            >
                              <strong>
                                {selected ? "Dipilih" : "+ Reservasi"}
                              </strong>
                              <small>
                                {formatMinute(slot.start)}–
                                {formatMinute(slot.end)}
                              </small>
                            </button>
                          ) : (
                            <span
                              className="schedule-empty"
                              title={single.error || ""}
                            >
                              {!inShift
                                ? person.working
                                  ? "Di luar shift"
                                  : "Libur"
                                : slot.start < Math.floor(now)
                                  ? "Sudah lewat"
                                  : "Tidak tersedia"}
                            </span>
                          )}
                        </td>
                      );
                    })}
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="empty">
          <strong>Belum ada terapis di cabang ini</strong>
          <span>
            Tambahkan terapis melalui Settings, lalu atur kompetensi dan jam
            kerjanya.
          </span>
        </div>
      )}
      {unassigned.length > 0 && (
        <div className="schedule-unassigned">
          <h3>Belum dialokasikan · {unassigned.length}</h3>
          <p>Terapis akan ditentukan saat treatment dimulai.</p>
          <div className="schedule-unassigned-list">
            {unassigned.map(({ booking, start, end }) => (
              <button
                type="button"
                key={booking.id}
                onClick={() => onBooking(booking)}
              >
                <strong>{booking.customer}</strong>
                <small>
                  #{booking.id} · {formatMinute(start)}–{formatMinute(end)} ·{" "}
                  {booking.service_name}
                </small>
              </button>
            ))}
          </div>
        </div>
      )}
    </section>
  );
}
