import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";

export interface StudentEnrollmentRecord {
  id: number;
  status: "active" | "suspended" | "completed" | "cancelled";
  start_at: string | null;
  end_at: string | null;
  financial_confirmed_at: string | null;
  financial_authorization_note: string | null;
  learning_access_active: boolean;
  course: {
    id: number;
    title: string;
    slug: string;
    status: string;
    pricing_mode: string;
    enrollment_mode: "individual" | "cohort_based";
  } | null;
  cohort: {
    id: number;
    name: string;
    status: string;
  } | null;
}

export interface StudentRequestedCourse {
  lead_id: number;
  converted_at: string | null;
  handoff_state:
    | "active_enrollment"
    | "pending_financial_confirmation"
    | "ready_to_enroll"
    | "course_unpublished"
    | "no_course_requested";
  course: {
    id: number;
    title: string;
    slug: string;
    status: string;
    pricing_mode: string;
    enrollment_mode: "individual" | "cohort_based";
  } | null;
}

export interface StudentCourseProgress {
  course_id: number;
  course_title: string;
  course_slug: string | null;
  total_required_steps: number;
  completed_required_steps: number;
  percentage: number | null;
}

export interface StudentExamAttempt {
  id: number;
  exercise_id: number;
  exercise_title: string;
  exercise_kind: string | null;
  course_id: number | null;
  course_title: string | null;
  course_slug: string | null;
  attempt_number: number;
  status: string;
  score: number | null;
  max_score: number | null;
  percentage: number | null;
  passed: boolean | null;
  submitted_at: string | null;
  graded_at: string | null;
}

export interface StudentCertificateSummary {
  id: number;
  certificate_number: string;
  course_id: number | null;
  course_title: string;
  course_slug: string | null;
  status: "issued" | "revoked";
  issued_at: string | null;
  revoked_at: string | null;
}

export interface CenterAdminStudentRecord {
  id: number;
  student_code: string;
  phone: string | null;
  status: "active" | "suspended" | "archived";
  created_at: string;
  user: {
    id: number;
    name: string;
    email: string;
    status: string;
  } | null;
  membership: {
    status: string;
    roles: string[];
  } | null;
  requested_courses: StudentRequestedCourse[];
  enrollments: StudentEnrollmentRecord[];
  course_progress?: StudentCourseProgress[];
  exam_attempts?: StudentExamAttempt[];
  certificates?: StudentCertificateSummary[];
}

export interface CenterAdminCourseOption {
  id: number;
  title: string;
  slug: string;
  status: string;
  study_format: string;
  enrollment_mode: "individual" | "cohort_based";
  pricing_mode: "free" | "fixed" | "from" | "upon_request";
  price: string | number | null;
  currency: string | null;
  teachers: { id: number; name: string; email: string }[];
  cohorts: {
    id: number;
    name: string;
    code: string | null;
    status: string;
    capacity: number;
    active_enrollment_count: number;
    starts_at: string | null;
    ends_at: string | null;
    teacher: { id: number; name: string; email: string } | null;
  }[];
}

export interface CenterAdminStudentsResponse {
  center: { id: number; name: string; slug: string; status: string };
  students: PaginatedResponse<CenterAdminStudentRecord>;
  course_options: CenterAdminCourseOption[];
}

export interface CenterAdminStudentDetailResponse {
  student: CenterAdminStudentRecord;
  course_options: CenterAdminCourseOption[];
}

async function parseErrorMessage(response: Response, fallback: string): Promise<string> {
  const payload = (await response.json().catch(() => null)) as {
    message?: string;
    errors?: Record<string, string[]>;
  } | null;
  const firstField = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
  return firstField || payload?.message || fallback;
}

export async function apiGetCenterAdminStudents(
  centerSlug: string,
  filters: { search?: string; status?: string; enrolled?: boolean; eligible?: boolean; inactiveDays?: number; page?: number; perPage?: number } = {}
): Promise<CenterAdminStudentsResponse> {
  const query = new URLSearchParams();
  if (filters.search?.trim()) query.set("search", filters.search.trim());
  if (filters.status) query.set("status", filters.status);
  if (filters.enrolled) query.set("enrolled", "1");
  if (filters.eligible) query.set("eligible", "1");
  if (filters.inactiveDays) query.set("inactive_days", String(filters.inactiveDays));
  if (filters.page) query.set("page", String(filters.page));
  if (filters.perPage) query.set("per_page", String(filters.perPage));
  const suffix = query.size ? `?${query.toString()}` : "";

  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/students${suffix}`);
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load center students."));
  }
  return (await response.json()) as CenterAdminStudentsResponse;
}

export async function apiGetCenterAdminStudent(
  centerSlug: string,
  studentProfileId: number | string
): Promise<CenterAdminStudentDetailResponse> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/students/${encodeURIComponent(String(studentProfileId))}`
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to load student profile."));
  }
  return (await response.json()) as CenterAdminStudentDetailResponse;
}

export async function apiEnrollCenterAdminStudent(
  centerSlug: string,
  studentProfileId: number,
  payload: {
    course_id: number;
    cohort_id?: number | null;
    financial_confirmed?: boolean;
    financial_authorization_note?: string | null;
    lead_id?: number | null;
  }
): Promise<{ already_enrolled: boolean; enrollment: StudentEnrollmentRecord }> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/students/${studentProfileId}/enrollments`,
    {
      method: "POST",
      body: JSON.stringify(payload),
    }
  );
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response, "Failed to enroll student."));
  }
  return (await response.json()) as { already_enrolled: boolean; enrollment: StudentEnrollmentRecord };
}
