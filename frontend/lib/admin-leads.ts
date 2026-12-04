import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";
import { buildAdmissionsQuery } from "@/components/admin/admissions/admissions-helpers.mjs";

export type LeadStatus =
  | "new"
  | "contacted"
  | "interested"
  | "follow_up"
  | "offer_sent"
  | "awaiting_payment"
  | "converted"
  | "lost"
  | "invalid"
  | "duplicate";

export type LeadSource = "website" | "existing_site_link" | "manual" | "social_campaign";

export interface LeadStaffMember {
  id: number;
  name: string;
  email: string;
}

export interface LeadCourseSummary {
  id: number;
  title: string;
  slug: string;
  status: string;
}

export interface LeadActivityItem {
  id: number;
  type: "note" | "status_changed" | "assigned" | "follow_up_scheduled" | "follow_up_cancelled";
  body: string | null;
  metadata: Record<string, unknown> | null;
  created_at: string;
  actor: LeadStaffMember | null;
}

export interface CenterAdminLeadSummary {
  id: number;
  name: string;
  phone: string | null;
  email: string | null;
  preferred_contact_method: string | null;
  source: LeadSource;
  source_detail: string | null;
  status: LeadStatus;
  next_follow_up_at: string | null;
  created_at: string;
  updated_at: string;
  activities_count: number;
  course: LeadCourseSummary | null;
  assigned_to: LeadStaffMember | null;
}

export interface CenterAdminLeadDetail extends CenterAdminLeadSummary {
  message: string | null;
  lost_reason: string | null;
  allowed_transitions: LeadStatus[];
  activities: LeadActivityItem[];
  activities_has_more: boolean;
}

export interface CenterAdminLeadListResponse {
  center: { id: number; name: string; slug: string; status: string };
  leads: PaginatedResponse<CenterAdminLeadSummary>;
  counts: {
    total: number;
    follow_up_due: number;
    by_status: Record<string, number>;
    by_source: Record<string, number>;
  };
  filter_options: {
    courses: { id: number; title: string; status: string }[];
    staff: LeadStaffMember[];
  };
}

export interface CenterAdminLeadDetailResponse {
  lead: CenterAdminLeadDetail;
  staff_options: LeadStaffMember[];
}

async function parseErrorMessage(response: Response, fallback: string): Promise<string> {
  const payload = (await response.json().catch(() => null)) as {
    message?: string;
    errors?: Record<string, string[]>;
  } | null;

  const firstFieldError = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
  return firstFieldError || payload?.message || fallback;
}

export async function apiGetCenterAdminLeads(
  centerSlug: string,
  filters: {
    search?: string;
    status?: string;
    source?: string;
    courseId?: string;
    assignedToUserId?: string;
    followUpDue?: boolean;
    page?: number;
    perPage?: number;
  } = {}
): Promise<CenterAdminLeadListResponse> {
  const query = buildAdmissionsQuery(filters);
  const suffix = query.size ? `?${query.toString()}` : "";
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/leads${suffix}`);
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load admissions leads."));
  }
  return (await response.json()) as CenterAdminLeadListResponse;
}

export async function apiGetCenterAdminLead(
  centerSlug: string,
  leadId: string | number
): Promise<CenterAdminLeadDetailResponse> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}`
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load lead details."));
  }
  return (await response.json()) as CenterAdminLeadDetailResponse;
}

export async function apiUpdateCenterAdminLead(
  centerSlug: string,
  leadId: string | number,
  payload: {
    status?: LeadStatus;
    assigned_to_user_id?: number | null;
    next_follow_up_at?: string | null;
    lost_reason?: string | null;
  }
): Promise<CenterAdminLeadDetailResponse> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}`,
    {
      method: "PATCH",
      body: JSON.stringify(payload),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to update lead."));
  }
  return (await response.json()) as CenterAdminLeadDetailResponse;
}

export async function apiCreateLeadActivity(
  centerSlug: string,
  leadId: string | number,
  body: string
): Promise<{ activity: LeadActivityItem }> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}/activities`,
    {
      method: "POST",
      body: JSON.stringify({ type: "note", body }),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to add internal note."));
  }
  return (await response.json()) as { activity: LeadActivityItem };
}
