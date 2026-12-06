import test from "node:test";
import assert from "node:assert/strict";

import {
  buildAdmissionsQuery,
  fromCasablancaDateTimeLocal,
  getLeadSourceLabel,
  getLeadStatusMeta,
  isFollowUpDue,
  toCasablancaDateTimeLocal,
} from "../components/admin/admissions/admissions-helpers.mjs";

test("lead status metadata handles all pipeline statuses and unknown fallback", () => {
  const statuses = {
    new: "New",
    contacted: "Contacted",
    interested: "Interested",
    follow_up: "Follow-up",
    offer_sent: "Offer sent",
    awaiting_payment: "Awaiting payment",
    converted: "Converted",
    lost: "Lost",
    invalid: "Invalid",
    duplicate: "Duplicate",
  };

  for (const [status, label] of Object.entries(statuses)) {
    assert.equal(getLeadStatusMeta(status).label, label);
  }
  assert.equal(getLeadStatusMeta("custom_unknown").label, "custom_unknown");
});

test("lead source labels map known sources cleanly", () => {
  assert.equal(getLeadSourceLabel("website"), "Website");
  assert.equal(getLeadSourceLabel("social_campaign"), "Social campaign");
  assert.equal(getLeadSourceLabel("manual"), "Manual");
});

test("isFollowUpDue detects overdue open leads and ignores future or closed leads", () => {
  const now = new Date("2026-12-04T12:00:00Z");

  assert.equal(isFollowUpDue("2026-12-04T11:00:00Z", "follow_up", now), true);
  assert.equal(isFollowUpDue("2026-12-04T13:00:00Z", "follow_up", now), false);
  assert.equal(isFollowUpDue("2026-12-04T10:00:00Z", "lost", now), false);
  assert.equal(isFollowUpDue("2026-12-04T10:00:00Z", "converted", now), false);
  assert.equal(isFollowUpDue(null, "new", now), false);
});

test("buildAdmissionsQuery serializes search, filters, follow-up due and pagination", () => {
  const query = buildAdmissionsQuery({
    search: "  karim  ",
    status: "follow_up",
    source: "website",
    courseId: "12",
    assignedToUserId: "5",
    followUpDue: true,
    page: 2,
    perPage: 15,
  });

  assert.equal(query.get("search"), "karim");
  assert.equal(query.get("status"), "follow_up");
  assert.equal(query.get("source"), "website");
  assert.equal(query.get("course_id"), "12");
  assert.equal(query.get("assigned_to_user_id"), "5");
  assert.equal(query.get("follow_up_due"), "1");
  assert.equal(query.get("page"), "2");
  assert.equal(query.get("per_page"), "15");
});

test("converts admissions follow-up dates using Africa/Casablanca", () => {
  assert.equal(toCasablancaDateTimeLocal("2026-12-04T09:30:00.000Z"), "2026-12-04T10:30");
  assert.equal(fromCasablancaDateTimeLocal("2026-12-04T09:30"), "2026-12-04T08:30:00.000Z");
  assert.equal(fromCasablancaDateTimeLocal("2026-12-04T10:30"), "2026-12-04T09:30:00.000Z");
  assert.equal(toCasablancaDateTimeLocal("2026-07-04T09:30:00.000Z"), "2026-07-04T10:30");
  assert.equal(fromCasablancaDateTimeLocal("2026-07-04T10:30"), "2026-07-04T09:30:00.000Z");
});
