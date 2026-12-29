import test from "node:test";
import assert from "node:assert/strict";

import {
  resolveDashboardNavModel,
  resolveInitialAdminCenterSlug,
} from "../components/dashboard/dashboard-navigation.mjs";

function makeCenter(slug, roleKeys) {
  return {
    id: slug === "center-a" ? 1 : 2,
    name: slug,
    slug,
    status: "active",
    roles: roleKeys.map((key) => ({ key, name: key })),
  };
}

test("center admin in center A and student in center B scopes navigation to active center", () => {
  const user = {
    id: 10,
    name: "Multi Center User",
    email: "multi@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: false,
    centers: [
      makeCenter("center-b", ["student"]),
      makeCenter("center-a", ["center_admin"]),
    ],
  };

  // Initial admin center must skip student-only center-b and select center-a.
  assert.equal(resolveInitialAdminCenterSlug(user), "center-a");

  // When center-a is active: Center Admin tools are visible, My Learning and Platform Admin are hidden.
  const navA = resolveDashboardNavModel(user, "center-a");
  assert.equal(navA.activeCenter?.slug, "center-a");
  assert.equal(navA.showCenterAdminTools, true);
  assert.equal(navA.showAdmissions, true);
  assert.equal(navA.admissionsHref, "/admin/centers/center-a/admissions");
  assert.equal(navA.showStudents, true);
  assert.equal(navA.studentsHref, "/admin/centers/center-a/students");
  assert.equal(navA.showTeachers, true);
  assert.equal(navA.teachersHref, "/admin/centers/center-a/teachers");
  assert.equal(navA.showEnrollments, true);
  assert.equal(navA.enrollmentsHref, "/admin/centers/center-a/enrollments");
  assert.equal(navA.showCertificates, true);
  assert.equal(navA.certificatesHref, "/admin/centers/center-a/certificates");
  assert.equal(navA.trainingAssignmentsHref, "/admin/training-assignments?center=center-a");
  assert.equal(navA.showManageCourses, true);
  assert.equal(navA.manageCoursesHref, "/admin/centers/center-a/courses");
  assert.equal(navA.showAssistant, true);
  assert.equal(navA.assistantHref, "/admin/centers/center-a/assistant");
  assert.equal(navA.showMyLearning, false);
  assert.equal(navA.showTeachingCourses, false);
  assert.equal(navA.showPlatformAdminNav, false);

  // Switching to center-b: My Learning is visible, Center Admin tools are hidden.
  const navB = resolveDashboardNavModel(user, "center-b");
  assert.equal(navB.activeCenter?.slug, "center-b");
  assert.equal(navB.showCenterAdminTools, false);
  assert.equal(navB.showAdmissions, false);
  assert.equal(navB.admissionsHref, null);
  assert.equal(navB.showStudents, false);
  assert.equal(navB.studentsHref, null);
  assert.equal(navB.showManageCourses, false);
  assert.equal(navB.manageCoursesHref, null);
  assert.equal(navB.showAssistant, false);
  assert.equal(navB.assistantHref, null);
  assert.equal(navB.showMyLearning, true);
  assert.equal(navB.showTeachingCourses, false);
  assert.equal(navB.showPlatformAdminNav, false);
});

test("teacher without center_admin role sees Teaching Courses only", () => {
  const user = {
    id: 11,
    name: "Teacher Only",
    email: "teacher@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: false,
    centers: [makeCenter("center-a", ["teacher"])],
  };

  assert.equal(resolveInitialAdminCenterSlug(user), "");

  const nav = resolveDashboardNavModel(user, "center-a");
  assert.equal(nav.showTeachingCourses, true);
  assert.equal(nav.teachingCoursesHref, "/teacher/centers/center-a/courses");
  assert.equal(nav.showCenterAdminTools, false);
  assert.equal(nav.showAdmissions, false);
  assert.equal(nav.admissionsHref, null);
  assert.equal(nav.showStudents, false);
  assert.equal(nav.studentsHref, null);
  assert.equal(nav.showManageCourses, false);
  assert.equal(nav.showMyLearning, false);
  assert.equal(nav.showPlatformAdminNav, false);
});

test("student without center_admin role sees My Learning only", () => {
  const user = {
    id: 12,
    name: "Student Only",
    email: "student@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: false,
    centers: [makeCenter("center-a", ["student"])],
  };

  assert.equal(resolveInitialAdminCenterSlug(user), "");

  const nav = resolveDashboardNavModel(user, "center-a");
  assert.equal(nav.showMyLearning, true);
  assert.equal(nav.showTeachingCourses, false);
  assert.equal(nav.showCenterAdminTools, false);
  assert.equal(nav.showAdmissions, false);
  assert.equal(nav.admissionsHref, null);
  assert.equal(nav.showStudents, false);
  assert.equal(nav.studentsHref, null);
  assert.equal(nav.showManageCourses, false);
  assert.equal(nav.showPlatformAdminNav, false);
});

test("platform super admin without any center membership sees platform navigation only", () => {
  const user = {
    id: 1,
    name: "Super Admin",
    email: "super@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: true,
    centers: [],
  };

  assert.equal(resolveInitialAdminCenterSlug(user), "");

  const nav = resolveDashboardNavModel(user);
  assert.equal(nav.activeCenter, null);
  assert.equal(nav.showPlatformAdminNav, true);
  assert.equal(nav.platformAdminHref, "/admin/learning");
  assert.equal(nav.platformAdminLabel, "Platform: Learning Centers");
  assert.equal(nav.showCenterAdminTools, false);
  assert.equal(nav.showMyLearning, false);
  assert.equal(nav.showTeachingCourses, false);
});

test("user with multiple valid roles in selected center preserves access to all matching tools", () => {
  const user = {
    id: 13,
    name: "Hybrid Lead",
    email: "hybrid@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: false,
    centers: [makeCenter("center-a", ["center_admin", "teacher", "student"])],
  };

  assert.equal(resolveInitialAdminCenterSlug(user), "center-a");

  const nav = resolveDashboardNavModel(user, "center-a");
  assert.equal(nav.showCenterAdminTools, true);
  assert.equal(nav.showManageCourses, true);
  assert.equal(nav.showTeachingCourses, true);
  assert.equal(nav.showMyLearning, true);
  assert.equal(nav.showPlatformAdminNav, false);
});

test("PR03 unknown active center does not fall back or expose center-specific tools", () => {
  const user = {
    id: 14,
    name: "Multi Center User",
    email: "multi@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: false,
    centers: [
      makeCenter("center-a", ["center_admin", "teacher"]),
      makeCenter("center-b", ["student"]),
    ],
  };

  const nav = resolveDashboardNavModel(user, "unknown-center");

  assert.equal(nav.activeCenter, null);
  assert.equal(nav.showMyLearning, false);
  assert.equal(nav.showTeachingCourses, false);
  assert.equal(nav.teachingCoursesHref, null);
  assert.equal(nav.showCenterAdminTools, false);
  assert.equal(nav.showAdmissions, false);
  assert.equal(nav.admissionsHref, null);
  assert.equal(nav.showStudents, false);
  assert.equal(nav.studentsHref, null);
  assert.equal(nav.showManageCourses, false);
  assert.equal(nav.showPlatformAdminNav, false);
});

test("SC01 singleCenterMode hides center switcher and platform admin nav for center admin and resolves dashboard href", () => {
  const user = {
    id: 15,
    name: "Single Center Admin",
    email: "admin@atlas.example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: true,
    centers: [
      makeCenter("atlas-center", ["center_admin"]),
      makeCenter("other-center", ["center_admin"]),
    ],
  };

  const nav = resolveDashboardNavModel(user, "atlas-center", { singleCenterMode: true });

  assert.equal(nav.singleCenterMode, true);
  assert.equal(nav.showCenterSwitcher, false);
  assert.equal(nav.showDashboard, true);
  assert.equal(nav.dashboardHref, "/admin/centers/atlas-center/dashboard");
  assert.equal(nav.showCenterAdminTools, true);
  assert.equal(nav.showPlatformAdminNav, false);
});

test("SC01 singleCenterMode still shows Platform Admin nav when user has no center admin tools", () => {
  const user = {
    id: 16,
    name: "Platform Only",
    email: "platform@example.com",
    status: "active",
    email_verified: true,
    is_platform_admin: true,
    centers: [],
  };

  const nav = resolveDashboardNavModel(user, "", { singleCenterMode: true });

  assert.equal(nav.showCenterAdminTools, false);
  assert.equal(nav.showDashboard, false);
  assert.equal(nav.dashboardHref, null);
  assert.equal(nav.showPlatformAdminNav, true);
});
