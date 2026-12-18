export function calculateMonthlyPaymentAmount(monthlyFeeAmount: string | number | null | undefined, monthsCovered: string | number): string | null;

export interface BillingEnrollmentForOwnership {
  id: number;
  billing_lineage_id?: number | null;
  status: string;
  start_at: string | null;
}

export function chooseBillingHistoryOwners(enrollments: BillingEnrollmentForOwnership[]): Map<number, number>;
export function localDateInTimezone(timezone: string, instant?: Date): string;
export function calculateCoveragePeriod(anchorDate: string | null | undefined, monthsPaid: number, monthsCovered: number): { from: string; until: string } | null;
export function applyBillingMutation(
  current: import("@/lib/admin-students").EnrollmentBillingResponse | null,
  mutation: import("@/lib/admin-students").EnrollmentBillingMutationResponse
): import("@/lib/admin-students").EnrollmentBillingResponse | null;
