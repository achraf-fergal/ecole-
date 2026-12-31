import test from "node:test";
import assert from "node:assert/strict";

import { getAdminCourseRoutes } from "../lib/admin-course-routes.mjs";

test("Center Admin course workflow stays within the center course route", () => {
  const routes = getAdminCourseRoutes(
    "center-a",
    "course-one",
    "/admin/centers/center-a/courses"
  );

  assert.equal(routes.courseHref, "/admin/centers/center-a/courses/course-one");
  assert.equal(routes.lessonEditorHref(42, "fr"), "/admin/centers/center-a/courses/course-one/lessons/42?locale=fr");
  assert.equal(routes.lessonPreviewHref(42, "en"), "/admin/centers/center-a/courses/course-one/lessons/42/preview?locale=en");
  assert.equal(routes.moduleAssessmentHref(7, "fr"), "/admin/centers/center-a/courses/course-one/modules/7/assessment?locale=fr");
  assert.equal(routes.finalExamHref("fr"), "/admin/centers/center-a/courses/course-one/final-exam?locale=fr");
  assert.equal(routes.courseHrefWithLocale("fr"), routes.courseHref + "?locale=fr");
});

test("renaming a course keeps the editor destination under the Center Admin route", () => {
  const routesAfterSlugChange = getAdminCourseRoutes(
    "center-a",
    "renamed-course",
    "/admin/centers/center-a/courses"
  );

  assert.equal(routesAfterSlugChange.courseHref, "/admin/centers/center-a/courses/renamed-course");
  assert.equal(routesAfterSlugChange.lessonEditorHref(42), "/admin/centers/center-a/courses/renamed-course/lessons/42");
});

test("routes without a supplied Center Admin base preserve Platform Admin paths", () => {
  const routes = getAdminCourseRoutes("center-a", "course-one");

  assert.equal(routes.collectionHref, "/admin/learning/centers/center-a/courses");
  assert.equal(routes.courseHref, "/admin/learning/centers/center-a/courses/course-one");
  assert.equal(routes.finalExamHref(), "/admin/learning/centers/center-a/courses/course-one/final-exam");
});
