import test from "node:test";
import assert from "node:assert/strict";

import {
  formatCenterDateTime,
  fromCenterDateTimeLocal,
  getCohortAvailabilityState,
  getCohortRemainingSeats,
  getHandoffStateMeta,
  getPricingModeLabel,
  isCohortSelectable,
  requiresFinancialAuthorization,
  resolveCenterTimeZone,
  toCenterDateTimeLocal,
} from "../components/admin/students/students-helpers.mjs";

test("requiresFinancialAuthorization requires confirmation for paid and quote-based courses only", () => {
  assert.equal(requiresFinancialAuthorization("free"), false);
  assert.equal(requiresFinancialAuthorization("fixed"), true);
  assert.equal(requiresFinancialAuthorization("from"), true);
  assert.equal(requiresFinancialAuthorization("upon_request"), true);
});

test("getPricingModeLabel formats pricing modes cleanly", () => {
  assert.equal(getPricingModeLabel("free"), "Free");
  assert.equal(getPricingModeLabel("fixed", "1500.00", "MAD"), "Fixed · 1500.00 MAD");
  assert.equal(getPricingModeLabel("from", "900", "MAD"), "From 900 MAD");
  assert.equal(getPricingModeLabel("upon_request"), "Upon request");
});

test("getHandoffStateMeta covers all handoff states", () => {
  assert.equal(getHandoffStateMeta("active_enrollment").label, "Active enrollment");
  assert.equal(getHandoffStateMeta("pending_financial_confirmation").label, "Pending financial confirmation");
  assert.equal(getHandoffStateMeta("ready_to_enroll").label, "Ready to enroll (Free)");
  assert.equal(getHandoffStateMeta("course_unpublished").label, "Course unpublished");
  assert.equal(getHandoffStateMeta("no_course_requested").label, "Identity created · No course requested");
});

test("cohort capacity and selectability validate status and remaining seats", () => {
  assert.equal(getCohortRemainingSeats({ capacity: 10, active_enrollment_count: 7 }), 3);
  assert.equal(getCohortRemainingSeats({ capacity: 5, active_enrollment_count: 6 }), 0);

  assert.equal(isCohortSelectable({ status: "open", capacity: 10, active_enrollment_count: 9 }), true);
  assert.equal(isCohortSelectable({ status: "in_progress", capacity: 10, active_enrollment_count: 5 }), true);
  assert.equal(isCohortSelectable({ status: "open", capacity: 10, active_enrollment_count: 10 }), false);
  assert.equal(isCohortSelectable({ status: "draft", capacity: 10, active_enrollment_count: 0 }), false);
  assert.equal(isCohortSelectable({ status: "completed", capacity: 10, active_enrollment_count: 2 }), false);
});

test("getCohortAvailabilityState distinguishes no_cohorts, all_closed, all_full, and available", () => {
  assert.equal(getCohortAvailabilityState([]).status, "no_cohorts");
  assert.equal(getCohortAvailabilityState([]).hasEligible, false);

  assert.equal(
    getCohortAvailabilityState([
      { status: "draft", capacity: 10, active_enrollment_count: 0 },
      { status: "cancelled", capacity: 10, active_enrollment_count: 0 },
    ]).status,
    "all_closed"
  );

  assert.equal(
    getCohortAvailabilityState([
      { status: "open", capacity: 5, active_enrollment_count: 5 },
      { status: "in_progress", capacity: 3, active_enrollment_count: 3 },
    ]).status,
    "all_full"
  );

  assert.equal(
    getCohortAvailabilityState([
      { status: "open", capacity: 5, active_enrollment_count: 5 },
      { status: "open", capacity: 5, active_enrollment_count: 2 },
    ]).status,
    "available"
  );
});

test("center timezone datetime-local conversion handles round-trips, null, invalid dates, and DST", () => {
  assert.equal(resolveCenterTimeZone(""), "Africa/Casablanca");
  assert.equal(resolveCenterTimeZone("Invalid/Zone"), "Africa/Casablanca");
  assert.equal(resolveCenterTimeZone("America/New_York"), "America/New_York");

  // Null and empty preservation
  assert.equal(toCenterDateTimeLocal(null, "Africa/Casablanca"), "");
  assert.equal(fromCenterDateTimeLocal("", "Africa/Casablanca"), null);

  // Morocco's 2026 legal-time change: UTC+1 from March 22 to September 20, then permanent GMT (UTC+0).
  const casablancaIso = "2026-12-07T09:30:00.000Z";
  const localCasablanca = toCenterDateTimeLocal(casablancaIso, "Africa/Casablanca");
  assert.equal(localCasablanca, "2026-12-07T09:30");
  assert.equal(fromCenterDateTimeLocal(localCasablanca, "Africa/Casablanca"), casablancaIso);

  // Before the September 20, 2026 legal-time change, Morocco was UTC+1.
  const summerCasablancaIso = "2026-07-15T09:30:00.000Z";
  const summerLocalCasablanca = toCenterDateTimeLocal(summerCasablancaIso, "Africa/Casablanca");
  assert.equal(summerLocalCasablanca, "2026-07-15T10:30");
  assert.equal(fromCenterDateTimeLocal(summerLocalCasablanca, "Africa/Casablanca"), summerCasablancaIso);

  // After the September 20, 2026 legal-time change, Morocco remains on GMT (UTC+0).
  const winterCasablancaIso = "2026-12-07T09:30:00.000Z";
  const winterLocalCasablanca = toCenterDateTimeLocal(winterCasablancaIso, "Africa/Casablanca");
  assert.equal(winterLocalCasablanca, "2026-12-07T09:30");
  assert.equal(fromCenterDateTimeLocal(winterLocalCasablanca, "Africa/Casablanca"), winterCasablancaIso);

  // DST-aware zone (America/New_York: EST UTC-5 in Jan, EDT UTC-4 in Jul)
  assert.equal(toCenterDateTimeLocal("2026-01-15T15:00:00.000Z", "America/New_York"), "2026-01-15T10:00");
  assert.equal(fromCenterDateTimeLocal("2026-01-15T10:00", "America/New_York"), "2026-01-15T15:00:00.000Z");
  assert.equal(toCenterDateTimeLocal("2026-07-15T14:00:00.000Z", "America/New_York"), "2026-07-15T10:00");
  assert.equal(fromCenterDateTimeLocal("2026-07-15T10:00", "America/New_York"), "2026-07-15T14:00:00.000Z");

  // Nonexistent DST spring-forward local time in America/New_York (2026-03-08 02:30 skipped)
  assert.equal(fromCenterDateTimeLocal("2026-03-08T02:30", "America/New_York"), null);

  // Invalid calendar date
  assert.equal(fromCenterDateTimeLocal("2026-02-30T10:00", "Africa/Casablanca"), null);
  assert.equal(formatCenterDateTime(null, "Africa/Casablanca"), "Not set");
});
