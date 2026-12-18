import test from "node:test";
import assert from "node:assert/strict";

import {
  buildAdmissionsQuery,
  formatCasablancaDateTime,
  fromCasablancaDateTimeLocal,
  getLeadActivityMeta,
  getLeadSourceLabel,
  getLeadStatusMeta,
  getRecommendedLeadAction,
  isFollowUpDue,
  isLeadEligibleForInvitation,
  mergeLeadActivities,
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


test("converts admissions follow-up dates using Africa/Casablanca and rejects invalid values", () => {
  // Under current IANA tzdata rules, Africa/Casablanca is UTC+1 in December 2026.
  assert.equal(
    toCasablancaDateTimeLocal("2026-12-04T09:30:00.000Z"),
    "2026-12-04T10:30"
  );

  assert.equal(
    fromCasablancaDateTimeLocal("2026-12-04T10:30"),
    "2026-12-04T09:30:00.000Z"
  );

  // Summer 2026 is also UTC+1 in Africa/Casablanca.
  assert.equal(
    toCasablancaDateTimeLocal("2026-07-04T09:30:00.000Z"),
    "2026-07-04T10:30"
  );

  assert.equal(
    fromCasablancaDateTimeLocal("2026-07-04T10:30"),
    "2026-07-04T09:30:00.000Z"
  );

  // September 2026 is also UTC+1 in Africa/Casablanca.
  assert.equal(
    toCasablancaDateTimeLocal("2026-09-21T09:30:00.000Z"),
    "2026-09-21T10:30"
  );

  assert.equal(
    fromCasablancaDateTimeLocal("2026-09-21T10:30"),
    "2026-09-21T09:30:00.000Z"
  );

  // Reject impossible calendar dates and malformed strings.
  assert.equal(fromCasablancaDateTimeLocal("2026-02-31T10:30"), null);
  assert.equal(fromCasablancaDateTimeLocal("2026-13-01T10:00"), null);
  assert.equal(fromCasablancaDateTimeLocal("not-a-date"), null);
  assert.equal(fromCasablancaDateTimeLocal(""), null);

  assert.equal(formatCasablancaDateTime(null), "—");
  assert.equal(formatCasablancaDateTime("invalid"), "—");
});


test("mergeLeadActivities prevents duplicates and maintains descending chronological order", () => {
  const merged = mergeLeadActivities(
    [
      { id: 10, type: "note", body: "Latest", created_at: "2026-12-05T12:00:00Z" },
      { id: 9, type: "note", body: "Middle", created_at: "2026-12-05T11:00:00Z" },
    ],
    [
      { id: 9, type: "note", body: "Duplicate middle", created_at: "2026-12-05T11:00:00Z" },
      { id: 8, type: "status_changed", body: "Oldest", created_at: "2026-12-05T10:00:00Z" },
    ]
  );

  assert.deepEqual(
    merged.map((a) => a.id),
    [10, 9, 8]
  );
  assert.equal(merged[1].body, "Middle");
});

test("getLeadActivityMeta formats status transitions, follow-ups, and invitation events", () => {
  const statusMeta = getLeadActivityMeta({
    id: 1,
    type: "status_changed",
    body: "raw",
    metadata: { from: "new", to: "lost", lost_reason: "Schedule conflict" },
  });
  assert.equal(statusMeta.label, "Status changed");
  assert.equal(statusMeta.detailText, "New -> Lost (Reason: Schedule conflict)");

  const followUpMeta = getLeadActivityMeta({
    id: 2,
    type: "follow_up_scheduled",
    body: "Scheduled follow-up.",
    metadata: { to: "2026-12-04T09:30:00.000Z" },
  });
  assert.equal(followUpMeta.label, "Follow-up scheduled");
  assert.match(followUpMeta.detailText, /Africa\/Casablanca/);

  const invitedMeta = getLeadActivityMeta({
    id: 3,
    type: "student_invited",
    body: "Invited student@example.com",
    metadata: null,
  });
  assert.equal(invitedMeta.label, "Student invited");
});

test("invitation eligibility and recommended next action match lead lifecycle", () => {
  assert.equal(isLeadEligibleForInvitation("new"), true);
  assert.equal(isLeadEligibleForInvitation("awaiting_payment"), true);
  assert.equal(isLeadEligibleForInvitation("converted"), false);
  assert.equal(isLeadEligibleForInvitation("lost"), false);

  assert.equal(
    getRecommendedLeadAction({
      status: "new",
      phone: "+212600000000",
      email: "a@example.com",
      next_follow_up_at: null,
    })?.key,
    "first_contact"
  );

  assert.equal(
    getRecommendedLeadAction({
      status: "converted",
      enrollment_handoff: { state: "ready_to_enroll" },
    })?.key,
    "enroll_student"
  );
});
