const DAY_MINUTES = 24 * 60;

export function formatMinute(value) {
  const minute = Math.round(value);
  return `${String(Math.floor(minute / 60)).padStart(2, "0")}.${String(minute % 60).padStart(2, "0")}`;
}

function shiftMinute(value) {
  const [hours, minutes] = value.split(":").map(Number);
  return hours * 60 + minutes;
}

export function buildSchedule(data, day) {
  const midnight = Date.parse(`${day}T00:00:00+07:00`);
  const minuteOnDay = (value) =>
    (Date.parse(`${value}+07:00`) - midnight) / 60000;
  const now = minuteOnDay(data.clock);
  const today = data.clock.slice(0, 10) === day;
  const jobs = [];
  for (const booking of data.bookings) {
    if (booking.status === "dibatalkan") continue;
    const planned = minuteOnDay(booking.planned);
    const allocatedEnd = booking.block_end ? minuteOnDay(booking.block_end) : planned + booking.duration;
    const waiting = booking.status === "menunggu";
    let start = minuteOnDay(!waiting && booking.actual_start || booking.planned);
    let end = !waiting && booking.actual_end
      ? minuteOnDay(booking.actual_end)
      : allocatedEnd;
    // Freely edited clock attributes must not hide the reservation from its allocated slot.
    if (!Number.isFinite(start) || !Number.isFinite(end) || start >= DAY_MINUTES || end <= 0 || end <= start) {
      start = planned;
      end = allocatedEnd;
    }
    if (booking.status === "berlangsung" && today) end = Math.max(end, now);
    if (start >= DAY_MINUTES || end <= 0 || end <= start) continue;
    jobs.push({
      booking,
      start: Math.max(0, start),
      end: Math.min(DAY_MINUTES, end),
    });
  }

  const assignedIds = new Set(
    jobs.map((job) => job.booking.therapist_id).filter(Boolean),
  );
  const weekday = (new Date(`${day}T00:00:00Z`).getUTCDay() + 6) % 7;
  const therapists = data.people
    .filter(
      (person) =>
        person.role === "terapis" &&
        (person.active || assignedIds.has(person.id)),
    )
    .map((person) => {
      const exception = data.exceptions.find(
        (item) => item.user_id === person.id && item.day === day,
      );
      const attendance = data.attendance.find(
        (item) => item.user_id === person.id,
      );
      return {
        ...person,
        working: exception
          ? exception.kind === "masuk"
          : person.off_day !== weekday,
        start: shiftMinute(person.shift_start),
        end: shiftMinute(person.shift_end),
        attendance,
      };
    });

  // A therapist can move branches after completing a booking. Keep that historical column visible.
  for (const id of assignedIds) {
    if (!therapists.some((person) => person.id === id)) {
      const job = jobs.find((item) => item.booking.therapist_id === id);
      therapists.push({
        id,
        name: job.booking.therapist || `Terapis #${id}`,
        working: false,
        start: null,
        end: null,
      });
    }
  }
  const first =
    Math.floor(
      Math.min(
        660,
        ...therapists.map((person) => person.start ?? 660),
        ...jobs.map((job) => job.start),
      ) / 30,
    ) * 30;
  const last =
    Math.ceil(
      Math.max(
        1200,
        ...therapists.map((person) => person.end ?? 1200),
        ...jobs.map((job) => job.end),
      ) / 30,
    ) * 30;
  const slots = [];
  for (let start = first; start < last; start += 30)
    slots.push({ start, end: start + 30 });
  return {
    therapists,
    jobs,
    slots,
    today,
    pastDay: day < data.clock.slice(0, 10),
    now,
    unassigned: jobs.filter((job) => !job.booking.therapist_id),
  };
}

export function jobsInSlot(jobs, therapistId, slot) {
  return jobs.filter(
    (job) =>
      job.booking.therapist_id === therapistId &&
      job.start < slot.end &&
      job.end > slot.start,
  );
}

export function reservationSelection(schedule, day, selection) {
  const person = schedule.therapists.find(
    (item) => item.id === selection.therapistId,
  );
  const start = Math.min(selection.anchor, selection.current);
  const end = Math.max(selection.anchor, selection.current) + 30;
  const duration = end - start;
  if (!person?.active || !person.working)
    return { error: "Terapis tidak aktif atau sedang libur." };
  if (![30, 60, 90, 120].includes(duration))
    return { error: "Pilih durasi treatment 30, 60, 90, atau 120 menit." };
  if (schedule.pastDay)
    return { error: "Tanggal reservasi tidak boleh sebelum hari ini." };
  if (
    start < 660 ||
    end + 15 >= 1200 ||
    start < person.start ||
    end + 15 > person.end
  )
    return {
      error:
        "Treatment dan buffer reservasi 15 menit harus berada dalam shift dan selesai sebelum 20.00.",
    };
  if (jobsInSlot(schedule.jobs, person.id, { start, end: end + 15 }).length)
    return {
      error:
        "Waktu pilihan beserta buffer 15 menit berbenturan dengan alokasi terapis.",
    };
  const clock = (minute) => formatMinute(minute).replace(".", ":");
  return {
    therapist_id: person.id,
    therapist_name: person.name,
    planned: `${day}T${clock(start)}`,
    duration,
    start,
    end,
  };
}
