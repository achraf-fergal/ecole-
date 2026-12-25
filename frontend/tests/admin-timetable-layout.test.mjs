import test from "node:test";
import assert from "node:assert/strict";

import {
  layoutDayEvents,
  minuteOfDay,
} from "../lib/admin-timetable-layout.mjs";

function event(id, start_time, end_time) {
  return {
    id,
    start_time,
    end_time,
  };
}

test("minuteOfDay parses supported 24-hour values", () => {
  assert.equal(minuteOfDay("00:00"), 0);
  assert.equal(minuteOfDay("09:30"), 570);
  assert.equal(minuteOfDay("23:59:00"), 1439);

  assert.ok(Number.isNaN(minuteOfDay("25:00")));
  assert.ok(Number.isNaN(minuteOfDay("9:30")));
});

test("adjacent lessons do not overlap and reuse the same lane", () => {
  const result = layoutDayEvents([
    event("second", "10:00", "11:00"),
    event("first", "09:00", "10:00"),
  ]);

  assert.equal(result.laneCount, 1);

  assert.deepEqual(
    result.items.map((item) => [
      item.event.id,
      item.lane,
      item.laneCount,
    ]),
    [
      ["first", 0, 1],
      ["second", 0, 1],
    ],
  );
});

test("a long lesson and two sequential overlapping lessons use two lanes", () => {
  const result = layoutDayEvents([
    event("A", "09:00", "12:00"),
    event("B", "09:00", "10:00"),
    event("C", "10:00", "11:00"),
  ]);

  assert.equal(result.laneCount, 2);

  const lanes = Object.fromEntries(
    result.items.map((item) => [
      item.event.id,
      item.lane,
    ]),
  );

  assert.equal(lanes.A, 0);
  assert.equal(lanes.B, 1);
  assert.equal(lanes.C, 1);

  assert.ok(
    result.items.every(
      (item) => item.laneCount === 2,
    ),
  );
});

test("three simultaneous lessons receive three distinct lanes", () => {
  const result = layoutDayEvents([
    event("A", "09:00", "10:30"),
    event("B", "09:15", "10:00"),
    event("C", "09:30", "11:00"),
  ]);

  assert.equal(result.laneCount, 3);

  assert.deepEqual(
    result.items.map((item) => item.lane).sort(),
    [0, 1, 2],
  );
});

test("overlap chains share a consistent cluster width", () => {
  const result = layoutDayEvents([
    event("A", "09:00", "10:00"),
    event("B", "09:30", "11:00"),
    event("C", "10:30", "11:30"),
    event("D", "13:00", "14:00"),
  ]);

  assert.equal(result.laneCount, 2);

  const byId = Object.fromEntries(
    result.items.map((item) => [
      item.event.id,
      item,
    ]),
  );

  assert.equal(byId.A.laneCount, 2);
  assert.equal(byId.B.laneCount, 2);
  assert.equal(byId.C.laneCount, 2);

  assert.equal(byId.D.laneCount, 1);
  assert.equal(byId.D.lane, 0);
});

test("invalid and zero-duration events are excluded", () => {
  const result = layoutDayEvents([
    event("valid", "09:00", "10:00"),
    event("zero", "10:00", "10:00"),
    event("reversed", "11:00", "10:00"),
    event("bad", "99:00", "12:00"),
  ]);

  assert.equal(result.items.length, 1);
  assert.equal(result.items[0].event.id, "valid");
});

test("generated overlapping schedules never place intersecting lessons in the same lane", () => {
  let seed = 91723;

  const random = () => {
    seed = (seed * 48271) % 2147483647;
    return seed / 2147483647;
  };

  for (let batch = 0; batch < 100; batch += 1) {
    const events = Array.from(
      { length: 24 },
      (_, index) => {
        const start = Math.floor(random() * (18 * 60));

        const duration =
          15 + Math.floor(random() * 8) * 15;

        const end = Math.min(
          24 * 60,
          start + duration,
        );

        const asTime = (minutes) =>
          `${String(Math.floor(minutes / 60)).padStart(2, "0")}:${String(minutes % 60).padStart(2, "0")}`;

        return event(
          `batch-${batch}-event-${index}`,
          asTime(start),
          asTime(end),
        );
      },
    );

    const result = layoutDayEvents(events);

    for (const placed of result.items) {
      assert.ok(placed.lane >= 0);
      assert.ok(placed.lane < placed.laneCount);
    }

    for (
      let left = 0;
      left < result.items.length;
      left += 1
    ) {
      for (
        let right = left + 1;
        right < result.items.length;
        right += 1
      ) {
        const first = result.items[left];
        const second = result.items[right];

        const overlaps =
          minuteOfDay(first.event.start_time) <
            minuteOfDay(second.event.end_time) &&
          minuteOfDay(second.event.start_time) <
            minuteOfDay(first.event.end_time);

        if (overlaps) {
          assert.notEqual(
            first.lane,
            second.lane,
          );
        }
      }
    }
  }
});