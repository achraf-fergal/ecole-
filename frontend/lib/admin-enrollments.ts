import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";
import type { EnrollmentBillingSummary } from "@/lib/admin-students";

export interface CenterAdminEnrollmentRecord {
  id: number;
  billing_lineage_id: number;
  billing_summary: EnrollmentBillingSummary | null;
  last_paid_at: string | null;
  status: "active" | "suspended" | "completed" | "cancelled";
  start_at: string | null;
  end_at: string | null;
  financial_confirmed_at: string | null;
  student: { id: number; student_code: string; status: string; name: string | null; email: string | null } | null;
  course: {
    id: number;
    title: string;
    slug: string;
    status: string;
    pricing_mode: string;
    enrollment_mode: "individual" | "cohort_based";
    study_format: "in_person" | "online" | "hybrid";
    price: string | null;
    monthly_billing_enabled: boolean;
    monthly_fee_amount: string | null;
    currency: string | null;
  } | null;
  cohort: { id: number; name: string; code: string | null; status: string } | null;
}

export interface CenterAdminEnrollmentsResponse {
  center: { id: number; name: string; slug: string; timezone: string };
  enrollments: PaginatedResponse<CenterAdminEnrollmentRecord>;
}
export async function apiGetCenterAdminEnrollments(
  centerSlug: string,
  filters: { search?: string; status?: string; courseId?: number; cohortId?: number; activeAt?: boolean; sort?: "expiry" | "course" | "paid_at" | "student"; page?: number; perPage?: number } = {}
): Promise<CenterAdminEnrollmentsResponse> {
  const query = new URLSearchParams();
  if (filters.search?.trim()) query.set("search", filters.search.trim());
  if (filters.status) query.set("status", filters.status);
  if (filters.courseId) query.set("course_id", String(filters.courseId));
  if (filters.cohortId) query.set("cohort_id", String(filters.cohortId));
  if (filters.activeAt) query.set("active_at", "1");
  if (filters.sort) query.set("sort", filters.sort);
  if (filters.page) query.set("page", String(filters.page));
  if (filters.perPage) query.set("per_page", String(filters.perPage));

  const suffix = query.size ? `?${query.toString()}` : "";
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/enrollments${suffix}`);
  const payload = await response.json().catch(() => null);
  if (!response.ok) throw new Error(payload?.message || "Failed to load center enrollments.");
  return payload as CenterAdminEnrollmentsResponse;
}
