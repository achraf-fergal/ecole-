import test from "node:test";
import assert from "node:assert/strict";

import {
  buildDashboardKpiCards,
  buildNeedsAttentionItems,
  buildQuickActions,
  isCenterDashboardEmpty,
} from "../components/admin/dashboard/center-dashboard-helpers.mjs";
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
      published_courses: 5,
      certificates_issued_period: 3,
      certificates_total_valid: 11,
    },
    "Last 7 days",
    [{ id: 10, slug: "english-b2" }]
  );

  assert.equal(cards.length, 5);
  assert.deepEqual(
    cards.map((c) => [c.id, c.value, c.scope, c.href]),
    [
      ["new_leads_follow_up", 4, "snapshot", "/admin/centers/atlas-center/admissions?status=new"],
      ["active_students", 19, "snapshot", "/admin/centers/atlas-center/students?status=active"],
      ["active_enrollments", 23, "snapshot", "/admin/centers/atlas-center/students?status=active"],
      ["published_courses", 5, "snapshot", "/admin/centers/atlas-center/courses?status=published"],
      ["certificates_issued_period", 3, "period", "/admin/centers/atlas-center/courses/english-b2?section=certificates"],
    ]
  );
  assert.match(cards[4].hint, /11 valid total/);
});

test("buildNeedsAttentionItems links to due admissions, draft courses, and active students", () => {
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
});

test("buildQuickActions returns center-scoped entry points including create, assessments, and certificates", () => {
  const actions = buildQuickActions("atlas-center", [{ id: 10, slug: "english-b2" }]);
  assert.equal(actions.length, 6);
  assert.equal(actions[0].href, "/admin/centers/atlas-center/courses/new");
  assert.equal(actions[1].href, "/admin/centers/atlas-center/courses");
  assert.equal(actions[2].href, "/admin/centers/atlas-center/students");
  assert.equal(actions[3].href, "/admin/centers/atlas-center/courses/english-b2?section=assessments");
  assert.equal(actions[4].href, "/admin/centers/atlas-center/courses/english-b2?section=certificates");
  assert.equal(actions[5].href, "/admin/centers/atlas-center/admissions");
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
