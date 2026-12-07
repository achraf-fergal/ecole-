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
