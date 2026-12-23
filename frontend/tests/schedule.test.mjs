import test from "node:test";
import assert from "node:assert/strict";
import {
  buildSchedule,
  jobsInSlot,
  reservationSelection,
} from "../app/schedule.mjs";

const person = {
  id: 1,
  name: "Terapis A",
  role: "terapis",
  active: 1,
  off_day: 6,
  shift_start: "11:00",
  shift_end: "20:00",
};
const booking = {
  id: 1,
  therapist_id: 1,
  status: "menunggu",
  planned: "2026-11-26T11:15:00",
  block_end: "2026-11-26T12:15:00",
  duration: 60,
};
function data(bookings = [booking]) {
  return {
    people: [person],
    bookings,
    exceptions: [],
    attendance: [],
    clock: "2026-11-26T11:45:00",
  };
}

test("waiting allocations retain their slot when recorded clocks are edited freely", () => {
  const schedule = buildSchedule(data([{ ...booking, actual_start:"2026-11-26T23:45:00", actual_end:"2026-11-26T00:01:00" }]),"2026-11-26");
  assert.equal(schedule.jobs.length,1);
  assert.equal(schedule.jobs[0].start,675); assert.equal(schedule.jobs[0].end,735);
});

test("out-of-order recorded clocks keep active and completed bookings visible", () => {
  for (const status of ["berlangsung","selesai"]) {
    const schedule=buildSchedule(data([{...booking,status,actual_start:"2026-11-26T23:45:00",actual_end:"2026-11-26T00:01:00"}]),"2026-11-26");
    assert.equal(schedule.jobs.length,1); assert.equal(schedule.jobs[0].start,675); assert.equal(schedule.jobs[0].end,735);
  }
});

test("timeline uses half-hour slots and half-open booking intervals", () => {
  const schedule = buildSchedule(data(), "2026-11-26");
  assert.equal(schedule.slots.length, 18);
  assert.equal(
    jobsInSlot(schedule.jobs, 1, { start: 660, end: 690 }).length,
    1,
  );
  assert.equal(
    jobsInSlot(schedule.jobs, 1, { start: 735, end: 765 }).length,
    0,
  );
  assert.equal(schedule.therapists[0].working, true);
});

test("unassigned, cancelled, previous-day unpaid and completed jobs are handled correctly", () => {
  const schedule = buildSchedule(
    data([
      { ...booking, therapist_id: null },
      { ...booking, id: 2, status: "dibatalkan" },
      {
        ...booking,
        id: 3,
        planned: "2026-11-25T11:00:00",
        block_end: "2026-11-25T12:00:00",
      },
      {
        ...booking,
        id: 4,
        status: "selesai",
        actual_start: "2026-11-26T11:10:00",
        actual_end: "2026-11-26T11:35:00",
      },
    ]),
    "2026-11-26",
  );
  assert.equal(schedule.jobs.length, 2);
  assert.equal(schedule.unassigned.length, 1);
  assert.equal(
    jobsInSlot(schedule.jobs, 1, { start: 690, end: 720 }).length,
    1,
  );
  assert.equal(
    jobsInSlot(schedule.jobs, 1, { start: 720, end: 750 }).length,
    0,
  );
});

test("holidays, exceptions, inactive therapists, and historical transfers remain visible", () => {
  const input = data([
    { ...booking, therapist_id: 7, therapist: "Terapis lama" },
  ]);
  input.exceptions = [{ user_id: 1, day: "2026-11-26", kind: "izin" }];
  const schedule = buildSchedule(input, "2026-11-26");
  assert.equal(schedule.therapists[0].working, false);
  assert.equal(schedule.therapists[1].id, 7);
  input.people = [{ ...person, active: 0 }];
  assert.equal(
    buildSchedule(input, "2026-11-26").therapists.some((p) => p.id === 1),
    false,
  );
  input.bookings = [booking];
  assert.equal(
    buildSchedule(input, "2026-11-26").therapists.some((p) => p.id === 1),
    true,
  );
});

test("active treatments use actual start and extend to current WIB time when overdue", () => {
  const input = data([
    { ...booking, status: "berlangsung", actual_start: "2026-11-26T11:20:00" },
  ]);
  input.clock = "2026-11-26T12:45:00";
  const schedule = buildSchedule(input, "2026-11-26");
  assert.equal(schedule.jobs[0].start, 680);
  assert.equal(schedule.jobs[0].end, 765);
  assert.equal(schedule.now, 765);
});

test("drag selection pre-fills date, therapist and duration in both directions", () => {
  const schedule = buildSchedule(data([]), "2026-11-27");
  const selected = reservationSelection(schedule, "2026-11-27", {
    therapistId: 1,
    anchor: 720,
    current: 750,
  });
  assert.equal(selected.planned, "2026-11-27T12:00");
  assert.equal(selected.duration, 60);
  assert.equal(selected.therapist_id, 1);
  assert.equal(selected.therapist_name, "Terapis A");
  assert.deepEqual(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 750,
      current: 720,
    }),
    selected,
  );
  assert.equal(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 720,
      current: 720,
    }).duration,
    30,
  );
  assert.equal(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 720,
      current: 810,
    }).duration,
    120,
  );
  assert.match(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 720,
      current: 840,
    }).error,
    /durasi/,
  );
});

test("drag selection accepts elapsed times today and rejects earlier dates", () => {
  const choice = { therapistId: 1, anchor: 660, current: 660 };
  assert.equal(
    reservationSelection(
      buildSchedule(data([]), "2026-11-26"),
      "2026-11-26",
      choice,
    ).planned,
    "2026-11-26T11:00",
  );
  assert.match(
    reservationSelection(
      buildSchedule(data([]), "2026-11-25"),
      "2026-11-25",
      choice,
    ).error,
    /sebelum hari ini/,
  );
  const midnightInput = {...data([]), clock:"2026-11-27T00:00:00"};
  assert.match(reservationSelection(buildSchedule(midnightInput,"2026-11-26"),"2026-11-26",choice).error,/sebelum hari ini/);
  assert.equal(reservationSelection(buildSchedule(midnightInput,"2026-11-27"),"2026-11-27",choice).planned,"2026-11-27T11:00");
});

test("drag selection rejects holidays, inactive or historical therapists", () => {
  const choice = { therapistId: 1, anchor: 660, current: 660 };
  assert.match(
    reservationSelection(
      buildSchedule(data([]), "2026-11-29"),
      "2026-11-29",
      choice,
    ).error,
    /libur/,
  );
  const input = data([{ ...booking, therapist_id: 7, therapist: "Lama" }]);
  assert.match(
    reservationSelection(buildSchedule(input, "2026-11-26"), "2026-11-26", {
      ...choice,
      therapistId: 7,
    }).error,
    /aktif/,
  );
  input.people[0] = { ...person, active: 0 };
  assert.match(
    reservationSelection(
      buildSchedule(input, "2026-11-27"),
      "2026-11-27",
      choice,
    ).error,
    /aktif/,
  );
});

test("drag selection includes arrival buffer in shift and collision checks", () => {
  const input = data([
    {
      ...booking,
      planned: "2026-11-27T13:00:00",
      block_end: "2026-11-27T14:15:00",
    },
  ]);
  const schedule = buildSchedule(input, "2026-11-27");
  assert.match(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 720,
      current: 750,
    }).error,
    /berbenturan/,
  );
  assert.match(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 720,
      current: 840,
    }).error,
    /durasi/,
  );
  assert.match(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 840,
      current: 870,
    }).error,
    /berbenturan/,
  );
  assert.equal(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 900,
      current: 930,
    }).duration,
    60,
  );
  assert.match(
    reservationSelection(schedule, "2026-11-27", {
      therapistId: 1,
      anchor: 1140,
      current: 1170,
    }).error,
    /20.00/,
  );
  input.people = [{ ...person, shift_start: "12:00", shift_end: "17:00" }];
  const shift = buildSchedule(input, "2026-11-27");
  assert.match(
    reservationSelection(shift, "2026-11-27", {
      therapistId: 1,
      anchor: 660,
      current: 690,
    }).error,
    /shift/,
  );
  assert.match(
    reservationSelection(shift, "2026-11-27", {
      therapistId: 1,
      anchor: 960,
      current: 990,
    }).error,
    /shift/,
  );
});
