export function hasCenterRole(center, roleKey) {
  if (!center || !Array.isArray(center.roles)) {
    return false;
  }

  return center.roles.some((role) => role.key === roleKey);
}
export function resolveActiveCenter(user, activeCenterSlug) {
  const centers = Array.isArray(user?.centers)
    ? user.centers
    : [];

  if (centers.length === 0) {
    return null;
  }

  if (activeCenterSlug) {
    return (
      centers.find((center) => center.slug === activeCenterSlug) ??
      null
    );
  }

  return centers[0];
}

export function resolveInitialAdminCenterSlug(user) {
  const centers = Array.isArray(user?.centers) ? user.centers : [];
  const adminCenter = centers.find((center) => hasCenterRole(center, "center_admin"));
  if (adminCenter) {
    return adminCenter.slug;
  }

  if (user?.is_platform_admin) {
    return centers[0]?.slug ?? "";
  }

  return "";
}

export function resolveDashboardNavModel(user, activeCenterSlug, options = {}) {
  const singleCenterMode = options.singleCenterMode === true;
  const activeCenter = resolveActiveCenter(user, activeCenterSlug);
  const showMyLearning = hasCenterRole(activeCenter, "student");
  const showTeachingCourses = hasCenterRole(activeCenter, "teacher");
  const showCenterAdminTools = hasCenterRole(activeCenter, "center_admin");
  const showDashboard = showCenterAdminTools && Boolean(activeCenter);
  const showManageCourses = showCenterAdminTools && Boolean(activeCenter);
  const rawPlatformAdminNav = user?.is_platform_admin === true;
  const showPlatformAdminNav = singleCenterMode
    ? rawPlatformAdminNav && !showCenterAdminTools
    : rawPlatformAdminNav;

  return {
    activeCenter,
    singleCenterMode,
    showCenterSwitcher: !singleCenterMode && (user?.centers?.length ?? 0) > 0,
    showMyLearning,
    showTeachingCourses,
    teachingCoursesHref:
      showTeachingCourses && activeCenter
        ? `/teacher/centers/${encodeURIComponent(activeCenter.slug)}/courses`
        : null,
    showCenterAdminTools,
    showDashboard,
    dashboardHref: showDashboard
      ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/dashboard`
      : null,
    showAdmissions: showCenterAdminTools && Boolean(activeCenter),
    admissionsHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/admissions`
        : null,
    showStudents: showCenterAdminTools && Boolean(activeCenter),
    studentsHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/students`
        : null,
    showTeachers: showCenterAdminTools && Boolean(activeCenter),
    teachersHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/teachers`
        : null,
    showEnrollments: showCenterAdminTools && Boolean(activeCenter),
    enrollmentsHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/enrollments`
        : null,
    showPayments: showCenterAdminTools || rawPlatformAdminNav,
    showCertificates: showCenterAdminTools && Boolean(activeCenter),
    certificatesHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/certificates`
        : null,
    timetableHref:`/admin/timetable?center=${encodeURIComponent(activeCenter?.slug ?? "")}`,
    trainingAssignmentsHref:
      showCenterAdminTools && activeCenter
        ? `/admin/training-assignments?center=${encodeURIComponent(activeCenter.slug)}`
        : "/admin/training-assignments",
    showManageCourses,
    manageCoursesHref: showManageCourses
      ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/courses`
      : null,
    showAssistant: showCenterAdminTools && Boolean(activeCenter),
    assistantHref:
      showCenterAdminTools && activeCenter
        ? `/admin/centers/${encodeURIComponent(activeCenter.slug)}/assistant`
        : null,
    showPlatformAdminNav,
    platformAdminLabel: "Platform: Learning Centers",
    platformAdminHref: "/admin/learning",
  };
}
