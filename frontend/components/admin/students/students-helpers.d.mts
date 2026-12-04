export function requiresFinancialAuthorization(pricingMode: string | null | undefined): boolean;
export function getPricingModeLabel(
  pricingMode: string | null | undefined,
  price?: number | string | null,
  currency?: string | null
): string;
export function getHandoffStateMeta(state: string): { label: string; badgeClass: string };
export function getCohortRemainingSeats(cohort: { capacity: number; active_enrollment_count: number }): number;
export function isCohortSelectable(cohort: { status: string; capacity: number; active_enrollment_count: number } | null | undefined): boolean;
