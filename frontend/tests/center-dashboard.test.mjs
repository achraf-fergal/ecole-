import test from "node:test";
import assert from "node:assert/strict";

import {
  buildDashboardKpiCards,
  buildNeedsAttentionItems,
  buildQuickActions,
  isCenterDashboardEmpty,
} from "../components/admin/dashboard/center-dashboard-helpers.mjs";
import { buildAdmissionsQuery } from "../components/admin/admissions/admissions-helpers.mjs";
import {
  COURSE_WORKSPACE_SECTIONS,
  getFinalExamPolicyMeta,
  resolveCourseWorkspaceSection,
} from "../components/admin/course-details/course-workspace-sections.mjs";

test("buildDashboardKpiCards produces 5 clickable KPI drilldowns with explicit snapshot vs period scope", () => {
  const cards = buildDashboardKpiCards(
    "atlas-center",
    {
      new_leads_follow_up: 4,
      active_students: 19,
      active_enrollments: 23,
      active_enrolled_students: 17,
      published_courses: 5,
      certificates_issued_period: 3,
      certificates_total_valid: 11,
    },
    "Last 7 days",
    "7d"
  );

  assert.equal(cards.length, 5);
  assert.deepEqual(
    cards.map((c) => [c.id, c.value, c.scope, c.href]),
    [
      ["new_leads_follow_up", 4, "snapshot", "/admin/centers/atlas-center/admissions?needs_follow_up=1"],
      ["active_students", 19, "snapshot", "/admin/centers/atlas-center/students?status=active"],
      ["active_enrolled_students", 17, "snapshot", "/admin/centers/atlas-center/students?status=active&enrolled=1"],
      ["published_courses", 5, "snapshot", "/admin/centers/atlas-center/courses?status=published"],
      ["certificates_issued_period", 3, "period", "/admin/centers/atlas-center/certificates?period=7d&status=issued"],
    ]
  );
  assert.match(cards[4].hint, /11 valid total/);
});

test("buildNeedsAttentionItems links to due admissions, draft courses, and inactive enrolled students", () => {
  const items = buildNeedsAttentionItems(
    "atlas-center",
    {
      leads_due_count: 2,
      draft_courses_count: 1,
      inactive_students_count: 3,
    },
    14
  );

  assert.equal(items.length, 3);
  assert.equal(items[0].count, 2);
  assert.equal(items[0].href, "/admin/centers/atlas-center/admissions?follow_up_due=1");
  assert.equal(items[1].count, 1);
  assert.equal(items[1].href, "/admin/centers/atlas-center/courses?status=draft");
  assert.equal(items[2].count, 3);
  assert.match(items[2].label, /14\+ days/);
  assert.equal(items[2].href, "/admin/centers/atlas-center/students?status=active&enrolled=1&inactive_days=14");
});
test("certificate KPI opens issued-only center certificate directory", () => {
  const cards = buildDashboardKpiCards(
    "atlas-center",
    {
      certificates_issued_period: 4,
      certificates_total_valid: 20,
    },
    "Last 30 days",
    "30d"
  );

  const certificateCard = cards.find(
    (card) => card.id === "certificates_issued_period"
  );

  assert.equal(
    certificateCard.href,
    "/admin/centers/atlas-center/certificates?period=30d&status=issued"
  );
});
test("buildQuickActions returns center-scoped entry points including create, assessments, and certificates", () => {
  const actions = buildQuickActions("atlas-center", [{ id: 10, slug: "english-b2" }]);
  assert.equal(actions.length, 6);
  assert.equal(actions[0].href, "/admin/centers/atlas-center/courses/new");
  assert.equal(actions[1].href, "/admin/centers/atlas-center/courses");
  assert.equal(actions[2].href, "/admin/centers/atlas-center/students");
  assert.equal(actions[3].href, "/admin/centers/atlas-center/courses/english-b2?section=assessments");
  assert.equal(actions[4].href, "/admin/centers/atlas-center/certificates");
  assert.equal(actions[5].href, "/admin/centers/atlas-center/admissions");
});

test("dashboard cards use center-wide drilldowns", () => {
  const cards = buildDashboardKpiCards(
    "atlas-center",
    {
      new_leads_follow_up: 4,
      active_students: 20,
      active_enrollments: 24,
      active_enrolled_students: 18,
      published_courses: 12,
      certificates_issued_period: 5,
      certificates_total_valid: 33,
    },
    "Last 30 days",
    "30d"
  );
  assert.equal(cards.find((card) => card.id === "new_leads_follow_up").href, "/admin/centers/atlas-center/admissions?needs_follow_up=1");
  assert.equal(cards.find((card) => card.id === "active_enrolled_students").href, "/admin/centers/atlas-center/students?status=active&enrolled=1");
  assert.equal(cards.find((card) => card.id === "certificates_issued_period").href, "/admin/centers/atlas-center/certificates?period=30d&status=issued");
});

test("certificates quick action opens center-wide directory", () => {
  const actions = buildQuickActions("atlas-center", [{ id: 10, slug: "english-b2" }]);
  assert.equal(actions.find((action) => action.id === "certificate_records").href, "/admin/centers/atlas-center/certificates");
});

test("isCenterDashboardEmpty detects empty vs populated center data", () => {
  assert.equal(isCenterDashboardEmpty(null), true);
  assert.equal(
    isCenterDashboardEmpty({
      kpis: {
        new_leads_follow_up: 0,
        active_students: 0,
        active_enrollments: 0,
        published_courses: 0,
        certificates_issued_period: 0,
      },
      learning_overview: [],
      recent_activity: [],
    }),
    true
  );
  assert.equal(
    isCenterDashboardEmpty({
      kpis: {
        new_leads_follow_up: 1,
        active_students: 0,
        active_enrollments: 0,
        published_courses: 0,
        certificates_issued_period: 0,
      },
      learning_overview: [],
      recent_activity: [],
    }),
    false
  );
});

test("course workspace sections and final exam policy metadata resolve safely", () => {
  assert.deepEqual(
    COURSE_WORKSPACE_SECTIONS.map((s) => s.id),
    ["overview", "curriculum", "assessments", "final-exam", "learners", "certificates", "settings"]
  );
  assert.equal(resolveCourseWorkspaceSection("certificates"), "certificates");
  assert.equal(resolveCourseWorkspaceSection("invalid-section"), "overview");
  assert.equal(getFinalExamPolicyMeta("required").key, "required");
  assert.equal(getFinalExamPolicyMeta("optional").key, "optional");
  assert.equal(getFinalExamPolicyMeta(null).key, "none");
});

test("admissions follow-up drilldown filters the combined new and follow-up worklist", () => {
  assert.equal(buildAdmissionsQuery({ needsFollowUp: true }).toString(), "needs_follow_up=1");
});
