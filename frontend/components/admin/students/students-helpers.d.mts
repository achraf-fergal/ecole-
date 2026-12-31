export function requiresFinancialAuthorization(pricingMode: string | null | undefined): boolean;
export function getPricingModeLabel(
  pricingMode: string | null | undefined,
  price?: number | string | null,
  currency?: string | null
): string;
export function getHandoffStateMeta(state: string): { label: string; badgeClass: string };
export function getCohortRemainingSeats(cohort: { capacity: number; active_enrollment_count: number }): number;
export function isCohortSelectable(cohort: { status: string; capacity: number; active_enrollment_count: number } | null | undefined): boolean;
export function getCohortAvailabilityState(
  cohorts?: Array<{ status: string; capacity: number; active_enrollment_count: number }>
): {
  status: "available" | "no_cohorts" | "all_closed" | "all_full";
  hasEligible: boolean;
  message: string;
  actionLabel: string;
};
export function resolveCenterTimeZone(timeZone: string | null | undefined): string;
export function toCenterDateTimeLocal(value: string | null | undefined, timeZone?: string): string;
export function fromCenterDateTimeLocal(value: string | null | undefined, timeZone?: string): string | null;
export function formatCenterDateTime(value: string | null | undefined, timeZone?: string): string;
export function getStudentStatusMeta(status: string | null | undefined): {
  label: string;
  badgeClass: string;
};
export function getEnrollmentStatusMeta(status: string | null | undefined): {
  label: string;
  badgeClass: string;
};
export function summarizeStudentRecord(student: {
  enrollments?: Array<{ status: string; learning_access_active?: boolean }>;
  requested_courses?: Array<{ handoff_state: string }>;
} | null | undefined): {
  totalEnrollmentsCount: number;
  activeEnrollmentsCount: number;
  activeLearningCount: number;
  requestedCoursesCount: number;
  pendingHandoffsCount: number;
};
export function buildStudentHistoryEvents(student: {
  id: number;
  student_code?: string;
  created_at?: string | null;
  requested_courses?: Array<{
    lead_id: number;
    converted_at: string | null;
    course: { title: string } | null;
  }>;
  enrollments?: Array<{
    id: number;
    status: string;
    start_at: string | null;
    end_at: string | null;
    financial_confirmed_at: string | null;
    financial_authorization_note: string | null;
    course: { title: string } | null;
    cohort: { name: string } | null;
  }>;
} | null | undefined): Array<{
  id: string;
  type: "profile_created" | "lead_converted" | "enrollment_started" | "financial_confirmed" | "enrollment_ended";
  title: string;
  detail: string;
  timestamp: string;
  leadId?: number;
}>;
