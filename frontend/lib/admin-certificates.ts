import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";

export type CertificateStatus = "all" | "issued" | "revoked";
export type CertificatePeriod = "7d" | "30d" | "90d" | "all";

export interface CenterAdminCertificateRecord {
  id: number;
  certificate_number: string;
  status: "issued" | "revoked";
  issued_at: string | null;
  revoked_at: string | null;
  revocation_reason: string | null;
  student: { id: number | null; student_code: string | null; name: string | null; email: string | null };
  course: { id: number; title: string | null; slug: string | null };
}

export interface CenterAdminCertificatesResponse {
  center: { id: number; name: string; slug: string; timezone: string | null };
  reporting_period: { key: CertificatePeriod; starts_at: string | null; ends_at: string };
  certificates: PaginatedResponse<CenterAdminCertificateRecord>;
  filter_options: { courses: Array<{ id: number; title: string; slug: string; status: string }> };
}

export async function apiGetCenterAdminCertificates(
  centerSlug: string,
  filters: { search?: string; status?: CertificateStatus; period?: CertificatePeriod; courseId?: number; page?: number; perPage?: number } = {}
): Promise<CenterAdminCertificatesResponse> {
  const params = new URLSearchParams();
  if (filters.search?.trim()) params.set("search", filters.search.trim());
  if (filters.status && filters.status !== "all") params.set("status", filters.status);
  if (filters.period) params.set("period", filters.period);
  if (filters.courseId) params.set("course_id", String(filters.courseId));
  if (filters.page) params.set("page", String(filters.page));
  if (filters.perPage) params.set("per_page", String(filters.perPage));
  const suffix = params.size ? `?${params.toString()}` : "";
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/certificates${suffix}`, {
    method: "GET",
    headers: { Accept: "application/json" },
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok) throw new Error(payload?.message || "Unable to load center certificates.");
  return payload as CenterAdminCertificatesResponse;
}
