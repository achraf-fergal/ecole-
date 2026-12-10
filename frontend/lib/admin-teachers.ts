import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";

export interface TeacherAssignmentCounts {
  current_course_assignments: number;
  current_cohort_assignments: number;
  assigned_courses: number;
  scheduled_assignments: number;
  historical_assignments: number;
  total_assignments: number;
}

export interface TeacherMembershipSummary {
  id: number;
  status: "active" | "suspended" | "inactive" | string;
  roles: string[];
  joined_at: string | null;
}

export interface TeacherUserIdentity {
  id: number;
  name: string;
  email: string;
  status: string;
  created_at: string | null;
}

export interface CenterAdminTeacherSummaryItem {
  user: TeacherUserIdentity | null;
  membership: TeacherMembershipSummary;
  assignment_counts: TeacherAssignmentCounts;
}

export interface TeacherAssignmentActor {
  id: number;
  name: string;
  email: string;
}

export interface TeacherAssignmentRecord {
  id: number;
  assignment_scope: "course" | "cohort" | "schedule";
  role: "course_instructor" | "lead" | "co_teacher" | "assistant" | string;
  status: "scheduled" | "active" | "ended" | "cancelled" | string;
  effective_state: "current" | "scheduled" | "ended" | "cancelled" | "expired";
  effective_from: string | null;
  effective_until: string | null;
  ended_at: string | null;
  end_reason: string | null;
  notes: string | null;
  created_at: string | null;
  course: {
    id: number;
    title: string;
    slug: string;
    status: string;
    study_format: string;
    enrollment_mode: "individual" | "cohort_based" | string;
    starts_on: string | null;
    ends_on: string | null;
  } | null;
  cohort: {
    id: number;
    name: string;
    code: string | null;
    status: string;
    starts_at: string | null;
    ends_at: string | null;
    capacity: number;
  } | null;
  assigned_by: TeacherAssignmentActor | null;
  ended_by: TeacherAssignmentActor | null;
}

export interface CenterTeacherContext {
  id: number;
  name: string;
  slug: string;
  timezone: string;
  effective_date: string;
}

export interface CenterAdminTeachersResponse {
  center: CenterTeacherContext;
  teachers: PaginatedResponse<CenterAdminTeacherSummaryItem>;
}

export interface CenterAdminTeacherDetailResponse {
  center: CenterTeacherContext;
  teacher: {
    user: TeacherUserIdentity | null;
    membership: TeacherMembershipSummary;
    summary: TeacherAssignmentCounts;
    current_course_assignments: TeacherAssignmentRecord[];
    current_cohort_assignments: TeacherAssignmentRecord[];
    scheduled_assignments: TeacherAssignmentRecord[];
    historical_assignments: TeacherAssignmentRecord[];
  };
}

async function parseErrorMessage(response: Response, fallback: string): Promise<string> {
  const payload = (await response.json().catch(() => null)) as {
    message?: string;
    errors?: Record<string, string[]>;
  } | null;
  const firstField = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
  return firstField || payload?.message || fallback;
}

export async function apiGetCenterAdminTeachers(
  centerSlug: string,
  filters: { search?: string; status?: string; page?: number; perPage?: number } = {}
): Promise<CenterAdminTeachersResponse> {
  const query = new URLSearchParams();
  if (filters.search?.trim()) query.set("search", filters.search.trim());
  if (filters.status) query.set("status", filters.status);
  if (filters.page) query.set("page", String(filters.page));
  if (filters.perPage) query.set("per_page", String(filters.perPage));
  const suffix = query.size ? `?${query.toString()}` : "";

  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/teachers${suffix}`
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load center teachers."));
  }
  return (await response.json()) as CenterAdminTeachersResponse;
}

export async function apiGetCenterAdminTeacher(
  centerSlug: string,
  teacherId: number | string
): Promise<CenterAdminTeacherDetailResponse> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/teachers/${encodeURIComponent(String(teacherId))}`
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load teacher profile."));
  }
  return (await response.json()) as CenterAdminTeacherDetailResponse;
}
