/**
 * Pure view-model helpers for the Center Admin Operational Dashboard (SC01).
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
 * } | null | undefined} kpis
 * @param {string} periodLabel
 */
export function buildDashboardKpiCards(centerSlug, kpis, periodLabel = "Last 30 days") {
  const encodedSlug = encodeURIComponent(centerSlug || "");
  const safeKpis = kpis || {};

  return [
    {
      id: "new_leads_follow_up",
      label: "Leads Needing Follow-Up",
      value: Number(safeKpis.new_leads_follow_up ?? 0),
      hint: "New or follow-up admissions leads",
      href: `/admin/centers/${encodedSlug}/admissions?status=new`,
    },
    {
      id: "active_students",
      label: "Active Students",
      value: Number(safeKpis.active_students ?? 0),
      hint: "Active profiles & center memberships",
      href: `/admin/centers/${encodedSlug}/students?status=active`,
    },
    {
      id: "active_enrollments",
      label: "Active Enrollments",
      value: Number(safeKpis.active_enrollments ?? 0),
      hint: "Students currently enrolled",
      href: `/admin/centers/${encodedSlug}/students`,
    },
    {
      id: "published_courses",
      label: "Published Courses",
      value: Number(safeKpis.published_courses ?? 0),
      hint: "Live courses in catalog",
      href: `/admin/centers/${encodedSlug}/courses?status=published`,
    },
    {
      id: "certificates_issued_period",
      label: "Certificates Issued",
      value: Number(safeKpis.certificates_issued_period ?? 0),
      hint: `Valid certificates (${periodLabel})`,
      href: `/admin/centers/${encodedSlug}/courses`,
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

  const items = [
    {
      id: "leads_due",
      label: "Leads overdue or awaiting follow-up",
      count: Number(safe.leads_due_count ?? 0),
      href: `/admin/centers/${encodedSlug}/admissions?status=follow_up`,
      actionLabel: "Review leads",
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
      href: `/admin/centers/${encodedSlug}/students`,
      actionLabel: "View students",
    },
  ];

  return items;
}

/**
 * @param {string} centerSlug
 */
export function buildQuickActions(centerSlug) {
  const encodedSlug = encodeURIComponent(centerSlug || "");
  return [
    {
      id: "create_course",
      label: "Create Course",
      href: `/admin/centers/${encodedSlug}/courses`,
      primary: true,
    },
    {
      id: "add_student",
      label: "Add Student",
      href: `/admin/centers/${encodedSlug}/students`,
      primary: false,
    },
    {
      id: "review_leads",
      label: "Review Leads",
      href: `/admin/centers/${encodedSlug}/admissions`,
      primary: false,
    },
    {
      id: "open_courses",
      label: "Open Courses",
      href: `/admin/centers/${encodedSlug}/courses`,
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
