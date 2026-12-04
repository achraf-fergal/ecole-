import test from "node:test";
import assert from "node:assert/strict";

import {
  getCohortRemainingSeats,
  getHandoffStateMeta,
  getPricingModeLabel,
  isCohortSelectable,
  requiresFinancialAuthorization,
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
