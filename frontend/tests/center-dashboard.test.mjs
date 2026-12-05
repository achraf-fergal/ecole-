import test from "node:test";
import assert from "node:assert/strict";

import {
  buildDashboardKpiCards,
  buildNeedsAttentionItems,
  buildQuickActions,
  isCenterDashboardEmpty,
} from "../components/admin/dashboard/center-dashboard-helpers.mjs";

test("buildDashboardKpiCards produces 5 clickable KPI drilldowns for the center", () => {
  const cards = buildDashboardKpiCards(
    "atlas-center",
    {
      new_leads_follow_up: 4,
      active_students: 19,
      active_enrollments: 23,
      published_courses: 5,
      certificates_issued_period: 3,
    },
    "Last 7 days"
  );

  assert.equal(cards.length, 5);
  assert.deepEqual(
    cards.map((c) => [c.id, c.value, c.href]),
    [
      ["new_leads_follow_up", 4, "/admin/centers/atlas-center/admissions?status=new"],
      ["active_students", 19, "/admin/centers/atlas-center/students?status=active"],
      ["active_enrollments", 23, "/admin/centers/atlas-center/students"],
      ["published_courses", 5, "/admin/centers/atlas-center/courses?status=published"],
      ["certificates_issued_period", 3, "/admin/centers/atlas-center/courses"],
    ]
  );
  assert.match(cards[4].hint, /Last 7 days/);
});

test("buildNeedsAttentionItems links to admissions, draft courses, and students", () => {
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
  assert.equal(items[0].href, "/admin/centers/atlas-center/admissions?status=follow_up");
  assert.equal(items[1].count, 1);
  assert.equal(items[1].href, "/admin/centers/atlas-center/courses?status=draft");
  assert.equal(items[2].count, 3);
  assert.match(items[2].label, /14\+ days/);
});

test("buildQuickActions returns center-scoped quick action links", () => {
  const actions = buildQuickActions("atlas-center");
  assert.equal(actions.length, 4);
  assert.equal(actions[0].label, "Create Course");
  assert.equal(actions[0].href, "/admin/centers/atlas-center/courses");
  assert.equal(actions[1].href, "/admin/centers/atlas-center/students");
  assert.equal(actions[2].href, "/admin/centers/atlas-center/admissions");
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
