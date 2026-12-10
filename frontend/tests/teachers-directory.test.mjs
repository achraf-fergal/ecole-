import test from "node:test";
import assert from "node:assert/strict";

import {
  formatEffectiveWindow,
  getAssignmentRoleLabel,
  getAssignmentStatusMeta,
  getMembershipStatusMeta,
} from "../components/admin/teachers/teachers-helpers.mjs";

test("getMembershipStatusMeta maps active, suspended, inactive, and unknown statuses", () => {
  assert.equal(getMembershipStatusMeta("active").label, "Active");
  assert.equal(getMembershipStatusMeta("suspended").label, "Suspended");
  assert.equal(getMembershipStatusMeta("inactive").label, "Inactive");
  assert.equal(getMembershipStatusMeta("other").label, "other");
});

test("getAssignmentStatusMeta and getAssignmentRoleLabel format assignment lifecycle and roles", () => {
  assert.equal(getAssignmentStatusMeta("current").label, "Current");
  assert.equal(getAssignmentStatusMeta("scheduled").label, "Scheduled");
  assert.equal(getAssignmentStatusMeta("ended").label, "Ended");
  assert.equal(getAssignmentStatusMeta("cancelled").label, "Cancelled");
  assert.equal(getAssignmentStatusMeta("expired").label, "Expired");

  assert.equal(getAssignmentRoleLabel("course_instructor"), "Course Instructor");
  assert.equal(getAssignmentRoleLabel("lead"), "Lead Teacher");
  assert.equal(getAssignmentRoleLabel("co_teacher"), "Co-Teacher");
  assert.equal(getAssignmentRoleLabel("assistant"), "Assistant");
});

test("formatEffectiveWindow formats bounded, one-sided, and open-ended date windows", () => {
  assert.equal(formatEffectiveWindow("2026-09-01", "2026-12-20"), "2026-09-01 → before 2026-12-20");
  assert.equal(formatEffectiveWindow("2026-09-01", null), "From 2026-09-01");
  assert.equal(formatEffectiveWindow(null, "2026-12-20"), "Before 2026-12-20");
  assert.equal(formatEffectiveWindow(null, null), "Open-ended");
});
