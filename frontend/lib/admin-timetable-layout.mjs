/**
 * Time-grid helpers shared by the admin timetable UI.
 * The interval layout uses connected overlap clusters and interval partitioning.
 */

/**
 * Convert an HH:mm or HH:mm:ss value to minutes after midnight.
 * Invalid values return NaN so callers can safely exclude malformed events.
 *
 * @param {string} value
 * @returns {number}
 */
export function minuteOfDay(value) {
  if (typeof value !== "string") return Number.NaN;

  const match = /^(\d{2}):(\d{2})(?::\d{2})?$/.exec(value);
  if (!match) return Number.NaN;

  const hour = Number(match[1]);
  const minute = Number(match[2]);

  if (hour < 0 || hour > 23 || minute < 0 || minute > 59) {
    return Number.NaN;
  }

  return hour * 60 + minute;
}

/**
 * @typedef {{ id: string, start_time: string, end_time: string }} TimetableEvent
 */

/**
 * @typedef {{ event: TimetableEvent, lane: number, laneCount: number }} PlacedTimetableEvent
 */

/**
 * Place events in non-overlapping visual lanes.
 *
 * Events connected by any chain of overlaps form one cluster and share the
 * cluster's lane count. This fixes the common A=[09:00,12:00],
 * B=[09:00,10:00], C=[10:00,11:00] case: B and C reuse the same lane while
 * A occupies the other lane.
 *
 * Intervals are half-open: [start, end). A class ending at 10:00 does not
 * overlap a class starting at 10:00.
 *
 * @template {TimetableEvent} T
 * @param {T[]} events
 * @returns {{ items: Array<{ event: T, lane: number, laneCount: number }>, laneCount: number }}
 */
export function layoutDayEvents(events) {
  const sorted = events
    .map((event) => ({
      event,
      start: minuteOfDay(event.start_time),
      end: minuteOfDay(event.end_time),
    }))
    .filter(({ start, end }) => Number.isFinite(start) && Number.isFinite(end) && end > start)
    .sort((left, right) => {
      if (left.start !== right.start) return left.start - right.start;
      if (left.end !== right.end) return right.end - left.end;
      return String(left.event.id).localeCompare(String(right.event.id));
    });

  /** @type {Array<Array<(typeof sorted)[number]>>} */
  const clusters = [];

  /** @type {Array<(typeof sorted)[number]>} */
  let currentCluster = [];

  let currentClusterEnd = -1;

  for (const item of sorted) {
    if (currentCluster.length > 0 && item.start >= currentClusterEnd) {
      clusters.push(currentCluster);
      currentCluster = [];
      currentClusterEnd = -1;
    }

    currentCluster.push(item);
    currentClusterEnd = Math.max(currentClusterEnd, item.end);
  }

  if (currentCluster.length > 0) {
    clusters.push(currentCluster);
  }

  /** @type {Array<{ event: T, lane: number, laneCount: number }>} */
  const items = [];

  let maxLaneCount = 1;

  for (const cluster of clusters) {
    /** @type {number[]} */
    const laneEnds = [];

    /** @type {Array<{ event: T, lane: number }>} */
    const assigned = [];

    for (const item of cluster) {
      let lane = laneEnds.findIndex((laneEnd) => laneEnd <= item.start);

      if (lane === -1) {
        lane = laneEnds.length;
      }

      laneEnds[lane] = item.end;

      assigned.push({
        event: item.event,
        lane,
      });
    }

    const laneCount = Math.max(1, laneEnds.length);
    maxLaneCount = Math.max(maxLaneCount, laneCount);

    for (const item of assigned) {
      items.push({
        event: item.event,
        lane: item.lane,
        laneCount,
      });
    }
  }

  return {
    items,
    laneCount: maxLaneCount,
  };
}