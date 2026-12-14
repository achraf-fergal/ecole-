/**
 * Pure view-model helpers for the Center Admin Operational Dashboard (SC01 / PR Next).
 */

export const REPORTING_PERIODS = [
  { key: "7d", label: "Last 7 days" },
  { key: "30d", label: "Last 30 days" },
  { key: "90d", label: "Last 90 days" },
];

/**
 * @param {string} centerSlug
 * @param {{
 *   new_leads_follow_up?: number,
 *   active_students?: number,
 *   active_enrollments?: number,
 *   published_courses?: number,
 *   certificates_issued_period?: number,
 *   certificates_total_valid?: number,
 * } | null | undefined} kpis
 * @param {string} periodLabel
 * @param {Array<{ id: number, slug: string }>} [learningOverview]
 */
export function buildDashboardKpiCards(
  centerSlug,
  kpis,
  periodLabel = "Last 30 days",
  learningOverview = []
) {
  const encodedSlug = encodeURIComponent(centerSlug || "");
  const safeKpis = kpis || {};
  const primaryCourseSlug = learningOverview?.[0]?.slug;
  const certificatesHref = primaryCourseSlug
    ? `/admin/centers/${encodedSlug}/courses/${encodeURIComponent(primaryCourseSlug)}?section=certificates`
    : `/admin/centers/${encodedSlug}/courses?status=published`;

  return [
    {
      id: "new_leads_follow_up",
      label: "Leads Needing Follow-Up",
      value: Number(safeKpis.new_leads_follow_up ?? 0),
      scope: "snapshot",
      scopeLabel: "Current snapshot",
      hint: "New or follow-up admissions leads",
      href: `/admin/centers/${encodedSlug}/admissions?status=new`,
    },
    {
      id: "active_students",
      label: "Active Students",
      value: Number(safeKpis.active_students ?? 0),
      scope: "snapshot",
      scopeLabel: "Current snapshot",
      hint: "Active profiles & center memberships",
      href: `/admin/centers/${encodedSlug}/students?status=active`,
    },
    {
      id: "active_enrollments",
      label: "Active Enrollments",
      value: Number(safeKpis.active_enrollments ?? 0),
      scope: "snapshot",
      scopeLabel: "Current snapshot",
      hint: "Valid active course enrollments",
      href: `/admin/centers/${encodedSlug}/students?inactive_days=14`,    },
    {
      id: "published_courses",
      label: "Published Courses",
      value: Number(safeKpis.published_courses ?? 0),
      scope: "snapshot",
      scopeLabel: "Current snapshot",
      hint: "Live courses in catalog",
      href: `/admin/centers/${encodedSlug}/courses?status=published`,
    },
    {
      id: "certificates_issued_period",
      label: "Certificates Issued",
      value: Number(safeKpis.certificates_issued_period ?? 0),
      scope: "period",
      scopeLabel: periodLabel,
      hint:
        safeKpis.certificates_total_valid !== undefined
          ? `${Number(safeKpis.certificates_total_valid)} valid total`
          : `Valid certificates (${periodLabel})`,
      href: certificatesHref,
    },
  ];
}

/**
 * @param {string} centerSlug
 * @param {{
 *   leads_due_count?: number,
 *   draft_courses_count?: number,
 *   inactive_students_count?: number,
 * } | null | undefined} needsAttention
 * @param {number} inactiveDays
 */
export function buildNeedsAttentionItems(
  centerSlug,
  needsAttention,
  inactiveDays = 14
) {
  const encodedSlug = encodeURIComponent(centerSlug || "");
  const safe = needsAttention || {};

  return [
    {
      id: "leads_due",
      label: "Leads overdue or awaiting follow-up",
      count: Number(safe.leads_due_count ?? 0),
      href: `/admin/centers/${encodedSlug}/admissions?follow_up_due=1`,
      actionLabel: "Review due leads",
    },
    {
      id: "draft_courses",
      label: "Draft courses not yet published",
      count: Number(safe.draft_courses_count ?? 0),
      href: `/admin/centers/${encodedSlug}/courses?status=draft`,
      actionLabel: "Open drafts",
    },
    {
      id: "inactive_students",
      label: `Enrolled students inactive for ${inactiveDays}+ days`,
      count: Number(safe.inactive_students_count ?? 0),
      href: `/admin/centers/${encodedSlug}/students?status=active`,
      actionLabel: "View students",
    },
  ];
}

/**
 * @param {string} centerSlug
 * @param {Array<{ id: number, slug: string }>} [learningOverview]
 */
export function buildQuickActions(centerSlug, learningOverview = []) {
  const encodedSlug = encodeURIComponent(centerSlug || "");
  const primaryCourseSlug = learningOverview?.[0]?.slug;
  const encodedCourseSlug = primaryCourseSlug
    ? encodeURIComponent(primaryCourseSlug)
    : null;

  return [
    {
      id: "create_course",
      label: "Create Course",
      href: `/admin/centers/${encodedSlug}/courses/new`,
      primary: true,
    },
    {
      id: "course_management",
      label: "Course Management",
      href: `/admin/centers/${encodedSlug}/courses`,
      primary: false,
    },
    {
      id: "learning_progress",
      label: "Learning Progress",
      href: `/admin/centers/${encodedSlug}/students`,
      primary: false,
    },
    {
      id: "assessment_management",
      label: "Assessments",
      href: encodedCourseSlug
        ? `/admin/centers/${encodedSlug}/courses/${encodedCourseSlug}?section=assessments`
        : `/admin/centers/${encodedSlug}/courses`,
      primary: false,
    },
    {
      id: "certificate_records",
      label: "Certificates",
      href: encodedCourseSlug
        ? `/admin/centers/${encodedSlug}/courses/${encodedCourseSlug}?section=certificates`
        : `/admin/centers/${encodedSlug}/courses`,
      primary: false,
    },
    {
      id: "review_leads",
      label: "Admissions Inbox",
      href: `/admin/centers/${encodedSlug}/admissions`,
      primary: false,
    },
  ];
}

/**
 * @param {{
 *   kpis?: Record<string, number>,
 *   learning_overview?: Array<unknown>,
 *   recent_activity?: Array<unknown>,
 * } | null | undefined} data
 */
export function isCenterDashboardEmpty(data) {
  if (!data) return true;
  const kpis = data.kpis || {};
  const totalKpis =
    Number(kpis.new_leads_follow_up ?? 0) +
    Number(kpis.active_students ?? 0) +
    Number(kpis.active_enrollments ?? 0) +
    Number(kpis.published_courses ?? 0) +
    Number(kpis.certificates_issued_period ?? 0);

  return (
    totalKpis === 0 &&
    (!data.learning_overview || data.learning_overview.length === 0) &&
    (!data.recent_activity || data.recent_activity.length === 0)
  );
}
