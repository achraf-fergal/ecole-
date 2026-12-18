import test from "node:test";
import assert from "node:assert/strict";

import {
  buildStudentHistoryEvents,
  formatCenterDateTime,
  fromCenterDateTimeLocal,
  getCohortAvailabilityState,
  getCohortRemainingSeats,
  getEnrollmentStatusMeta,
  getHandoffStateMeta,
  getPricingModeLabel,
  getStudentStatusMeta,
  isCohortSelectable,
  requiresFinancialAuthorization,
  resolveCenterTimeZone,
  summarizeStudentRecord,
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

  
  // Null and empty preservation.
  assert.equal(toCenterDateTimeLocal(null, "Africa/Casablanca"), "");
  assert.equal(fromCenterDateTimeLocal("", "Africa/Casablanca"), null);

  // Under current IANA tzdata rules, Africa/Casablanca is UTC+1 in December 2026.
  const casablancaIso = "2026-12-07T09:30:00.000Z";

  const localCasablanca = toCenterDateTimeLocal(
    casablancaIso,
    "Africa/Casablanca"
  );

  assert.equal(localCasablanca, "2026-12-07T10:30");

  assert.equal(
    fromCenterDateTimeLocal(localCasablanca, "Africa/Casablanca"),
    casablancaIso
  );

  // Summer 2026 is also UTC+1 in Africa/Casablanca.
  const summerCasablancaIso = "2026-07-15T09:30:00.000Z";

  assert.equal(
    toCenterDateTimeLocal(summerCasablancaIso, "Africa/Casablanca"),
    "2026-07-15T10:30"
  );

  assert.equal(
    fromCenterDateTimeLocal(
      "2026-07-15T10:30",
      "Africa/Casablanca"
    ),
    summerCasablancaIso
  );

  // September 2026 is also UTC+1 in Africa/Casablanca.
  const postTransitionIso = "2026-09-21T09:30:00.000Z";

  assert.equal(
    toCenterDateTimeLocal(postTransitionIso, "Africa/Casablanca"),
    "2026-09-21T10:30"
  );

  assert.equal(
    fromCenterDateTimeLocal(
      "2026-09-21T10:30",
      "Africa/Casablanca"
    ),
    postTransitionIso
  );

  // DST-aware zone (America/New_York).
  assert.equal(
    toCenterDateTimeLocal(
      "2026-01-15T15:00:00.000Z",
      "America/New_York"
    ),
    "2026-01-15T10:00"
  );

  assert.equal(
    fromCenterDateTimeLocal("2026-01-15T10:00", "America/New_York"),
    "2026-01-15T15:00:00.000Z"
  );

  assert.equal(
    toCenterDateTimeLocal(
      "2026-07-15T14:00:00.000Z",
      "America/New_York"
    ),
    "2026-07-15T10:00"
  );

  assert.equal(
    fromCenterDateTimeLocal("2026-07-15T10:00", "America/New_York"),
    "2026-07-15T14:00:00.000Z"
  );

  // Nonexistent DST spring-forward local time.
  assert.equal(
    fromCenterDateTimeLocal("2026-03-08T02:30", "America/New_York"),
    null
  );

  // Invalid calendar date.
  assert.equal(
    fromCenterDateTimeLocal("2026-02-30T10:00", "Africa/Casablanca"),
    null
  );

  assert.equal(formatCenterDateTime(null, "Africa/Casablanca"), "Not set");

});

test("getStudentStatusMeta and getEnrollmentStatusMeta map statuses cleanly", () => {
  assert.equal(getStudentStatusMeta("active").label, "Active");
  assert.equal(getStudentStatusMeta("suspended").label, "Suspended");
  assert.equal(getStudentStatusMeta("archived").label, "Archived");
  assert.equal(getEnrollmentStatusMeta("active").label, "Active");
  assert.equal(getEnrollmentStatusMeta("completed").label, "Completed");
  assert.equal(getEnrollmentStatusMeta("cancelled").label, "Cancelled");
});

test("summarizeStudentRecord and buildStudentHistoryEvents derive real profile metrics and timeline", () => {
  const sampleStudent = {
    id: 12,
    student_code: "STU-2026-012",
    created_at: "2026-12-01T10:00:00.000Z",
    requested_courses: [
      {
        lead_id: 44,
        converted_at: "2026-12-02T12:00:00.000Z",
        handoff_state: "pending_financial_confirmation",
        course: { title: "IELTS Prep" },
      },
      {
        lead_id: 45,
        converted_at: "2026-12-01T11:00:00.000Z",
        handoff_state: "active_enrollment",
        course: { title: "French A1" },
      },
    ],
    enrollments: [
      {
        id: 7,
        status: "active",
        learning_access_active: true,
        start_at: "2026-12-03T09:00:00.000Z",
        end_at: null,
        financial_confirmed_at: "2026-12-03T08:55:00.000Z",
        financial_authorization_note: "Receipt #991",
        course: { title: "French A1" },
        cohort: { name: "Morning Group" },
      },
    ],
  };

  const summary = summarizeStudentRecord(sampleStudent);
  assert.equal(summary.totalEnrollmentsCount, 1);
  assert.equal(summary.activeEnrollmentsCount, 1);
  assert.equal(summary.activeLearningCount, 1);
  assert.equal(summary.requestedCoursesCount, 2);
  assert.equal(summary.pendingHandoffsCount, 1);

  const events = buildStudentHistoryEvents(sampleStudent);
  assert.equal(events.length, 5);
  assert.equal(events[0].type, "enrollment_started");
  assert.equal(events[1].type, "financial_confirmed");
  assert.equal(events[2].type, "lead_converted");
  assert.equal(events[4].type, "profile_created");
});
