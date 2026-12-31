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

export type LeadActivityType =
  | "note"
  | "status_changed"
  | "assigned"
  | "follow_up_scheduled"
  | "follow_up_cancelled"
  | "email_updated"
  | "student_invited"
  | "invitation_cancelled"
  | "student_converted"
  | "enrollment_activated";

export interface LeadActivityItem {
  id: number;
  type: LeadActivityType;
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

export interface LeadStudentInvitationSummary {
  id: number;
  email: string;
  status: "pending" | "accepted" | "expired" | "cancelled";
  delivery_status?: "sent" | "failed" | "pending";
  email_sent_at?: string | null;
  email_error?: string | null;
  expires_at: string;
  accepted_at: string | null;
  cancelled_at: string | null;
  created_at: string;
}

export interface CenterAdminLeadDetail extends CenterAdminLeadSummary {
  message: string | null;
  lost_reason: string | null;
  converted_at: string | null;
  converted_student?: {
    id: number;
    student_code: string;
    status: string;
    user: { id: number; name: string; email: string } | null;
  } | null;
  enrollment_handoff?: {
    state:
      | "active_enrollment"
      | "pending_financial_confirmation"
      | "ready_to_enroll"
      | "course_unpublished"
      | "no_course_requested";
    learning_access_active: boolean;
    active_enrollment: {
      id: number;
      status: string;
      start_at: string | null;
      cohort: { id: number; name: string; status: string } | null;
    } | null;
  } | null;
  allowed_transitions: LeadStatus[];
  latest_invitation: LeadStudentInvitationSummary | null;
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
    needsFollowUp?: boolean;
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

export async function apiCreateLeadStudentInvitation(
  centerSlug: string,
  leadId: string | number,
  email?: string
): Promise<{
  invitation: LeadStudentInvitationSummary;
  email: string;
  delivery_status: "sent" | "failed";
  delivery_error: string | null;
}> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}/student-invitations`,
    {
      method: "POST",
      body: JSON.stringify(email ? { email } : {}),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to send student invitation."));
  }
  return (await response.json()) as {
    invitation: LeadStudentInvitationSummary;
    email: string;
    delivery_status: "sent" | "failed";
    delivery_error: string | null;
  };
}

export async function apiResendLeadStudentInvitation(
  centerSlug: string,
  leadId: string | number,
  email?: string
): Promise<{
  invitation: LeadStudentInvitationSummary;
  email: string;
  delivery_status: "sent" | "failed";
  delivery_error: string | null;
}> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}/student-invitations/resend`,
    {
      method: "POST",
      body: JSON.stringify(email ? { email } : {}),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to resend student invitation."));
  }
  return (await response.json()) as {
    invitation: LeadStudentInvitationSummary;
    email: string;
    delivery_status: "sent" | "failed";
    delivery_error: string | null;
  };
}

export interface OlderLeadActivitiesResponse {
  data: LeadActivityItem[];
  has_more: boolean;
}

export async function apiGetOlderLeadActivities(
  centerSlug: string,
  leadId: string | number,
  before: {
    id: number;
    created_at: string;
  }
): Promise<OlderLeadActivitiesResponse> {
  const query = new URLSearchParams({
    before_created_at: before.created_at,
    before_id: String(before.id),
  });

  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}/activities/older?${query.toString()}`
  );

  if (!response.ok) {
    throw new Error(
      await parseErrorMessage(
        response,
        "Failed to load older lead activities."
      )
    );
  }

  return (await response.json()) as OlderLeadActivitiesResponse;
}

export async function apiCancelLeadStudentInvitation(
  centerSlug: string,
  leadId: string | number
): Promise<{ invitation: LeadStudentInvitationSummary }> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/leads/${encodeURIComponent(String(leadId))}/student-invitations/cancel`,
    {
      method: "POST",
      body: JSON.stringify({}),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to cancel student invitation."));
  }
  return (await response.json()) as { invitation: LeadStudentInvitationSummary };
}
