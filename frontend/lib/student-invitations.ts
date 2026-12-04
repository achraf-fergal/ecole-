import { authFetch } from "@/lib/auth";

export interface StudentInvitationPreview {
  status: "pending" | "accepted" | "expired" | "cancelled";
  email: string;
  expires_at: string;
  accepted_at: string | null;
  cancelled_at: string | null;
  center: { name: string; slug: string } | null;
  lead_name: string | null;
  requested_course: { title: string } | null;
}

export interface AcceptStudentInvitationResponse {
  already_accepted: boolean;
  invitation: {
    status: "accepted";
    accepted_at: string | null;
    center: { name: string; slug: string } | null;
  };
  student_profile: {
    id: number;
    student_code: string;
    status: string;
  };
}

async function parseError(response: Response, fallback: string): Promise<string> {
  const payload = (await response.json().catch(() => null)) as {
    message?: string;
    errors?: Record<string, string[]>;
  } | null;
  const firstField = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
  return firstField || payload?.message || fallback;
}

export async function apiGetStudentInvitation(token: string): Promise<StudentInvitationPreview> {
  const response = await fetch(`/api/student-invitations/${encodeURIComponent(token)}`, {
    method: "GET",
    headers: { Accept: "application/json" },
    cache: "no-store",
  });
  if (!response.ok) {
    throw new Error(await parseError(response, "This invitation link is invalid or no longer available."));
  }
  const payload = (await response.json()) as { invitation: StudentInvitationPreview };
  return payload.invitation;
}

export async function apiAcceptStudentInvitation(token: string): Promise<AcceptStudentInvitationResponse> {
  const response = await authFetch(`/api/student-invitations/${encodeURIComponent(token)}/accept`, {
    method: "POST",
    body: JSON.stringify({}),
  });
  if (!response.ok) {
    throw new Error(await parseError(response, "Unable to accept this student invitation."));
  }
  return (await response.json()) as AcceptStudentInvitationResponse;
}
