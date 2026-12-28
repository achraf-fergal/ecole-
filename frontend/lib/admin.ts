import { authFetch } from "@/lib/auth";
export type ScheduleDeliveryMode = "in_person" | "online";

export interface CohortScheduleSlot {
  id: number;
  slot_key: string;
  day_of_week: number;
  start_time: string;
  end_time: string;
  location_label: string | null;
  delivery_mode: ScheduleDeliveryMode;
}

export interface ScheduleVersion {
  id: number;
  cohort_id: number;
  version_number: number;
  status: "draft" | "published" | "withdrawn" | "discarded";
  lock_version: number;
  timezone_snapshot: string;
  effective_from_date: string | null;
  effective_until_date: string | null;
  slots: CohortScheduleSlot[];
}

export interface ScheduleTimeline {
  current: ScheduleVersion | null;
  upcoming: ScheduleVersion[];
  draft: ScheduleVersion | null;
  historical: ScheduleVersion[];
}

export interface CohortTimetableEvent {
  id: string;
  center_id: number;
  course_id: number;
  course_title: string;
  cohort_id: number;
  cohort_name: string;
  cohort_code: string | null;
  schedule_version_id: number;
  schedule_slot_id: number;
  date: string;
  day_of_week: number;
  start_time: string;
  end_time: string;
  starts_at: string;
  ends_at: string;
  timezone: string;
  location: string | null;
  delivery_mode: ScheduleDeliveryMode;
  teachers: Array<{ id: number; name: string | null; role: string }>;
}

export interface CohortTimetableWeek {
  center: { id: number; name: string; slug: string; timezone: string };
  week_start: string;
  week_end: string;
  events: CohortTimetableEvent[];
}

export interface CenterTimetableAvailability {
  version: 1;
  timezone: string;
  days: Record<
    string,
    Array<{
      start: string;
      end: string;
    }>
  >;
}
export interface CenterRole {
  id: number;
  key: string;
  name: string;
  description?: string;
}

export interface CenterMember {
  id: number;
  name: string;
  email: string;
  global_status: string;
  membership_status: string;
  joined_at?: string;
  roles: CenterRole[];
}

export interface PlatformUserCenter {
  center_id: number;
  center_name: string;
  center_slug: string;
  status: string;
  roles: { key: string; name: string }[];
}

export interface PlatformUser {
  id: number;
  name: string;
  email: string;
  status: string;
  email_verified: boolean;
  is_platform_admin: boolean;
  created_at?: string;
  centers: PlatformUserCenter[];
}

export interface PaginatedResponse<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

export interface TrainingAssignmentCohort {
  id: number;
  name: string;
  code: string | null;
  status: "draft" | "open" | "in_progress" | "completed" | "cancelled";
  capacity: number;
  starts_at: string | null;
  ends_at: string | null;
  location_label: string | null;
  schedules: { day_of_week: number; start_time: string; end_time: string; location_label: string | null; delivery_mode: "in_person" | "online" }[];
  active_enrollment_count: number;
  teacher: { id: number; name: string; email: string } | null;
}

export interface TrainingAssignmentCourse {
  id: number;
  title: string;
  slug: string;
  study_format: "online" | "in_person" | "hybrid";
  enrollment_mode: "individual" | "cohort_based";
  final_exam_policy?: "none" | "optional" | "required";
  pricing_mode: "free" | "fixed" | "from" | "upon_request";
  active_student_count: number;
  teachers: { id: number; name: string; email: string }[];
  cohorts: TrainingAssignmentCohort[];
}

export interface TrainingAssignmentMember {
  id: number;
  name: string;
  email: string;
  roles: string[];
}

export interface TrainingAssignmentData {
  center?: { id: number; name: string; slug: string; timezone: string };
  courses: TrainingAssignmentCourse[];
}

export interface CenterAdminCourse {
  id: number;
  title: string;
  slug: string;
  short_description: string | null;
  cover_image_url: string | null;
  source_locale: string;
  study_format: "online" | "in_person" | "hybrid";
  enrollment_mode: "individual" | "cohort_based";
  price: string | null;
  currency: string;
  pricing_mode: "free" | "fixed" | "from" | "upon_request";
  monthly_billing_enabled: boolean;
  monthly_fee_amount: string | null;
  final_exam_policy?: "none" | "optional" | "required";
  duration_hours: number | null;
  status: "draft" | "published" | "archived";
  published_at: string | null;
  updated_at: string | null;
  modules_count: number;
  enrollments_count: number;
  language: { id: number; code: string; name: string; native_name: string | null } | null;
  level: { id: number; code: string; name: string } | null;
}

export interface CenterAdminCourseOptions {
  id: number;
  code: string;
  name: string;
  native_name?: string | null;
}

export interface CenterAdminCourseListResponse {
  center: { id: number; name: string; slug: string; status: string; default_locale: string };
  language_options: CenterAdminCourseOptions[];
  level_options: CenterAdminCourseOptions[];
  courses: PaginatedResponse<CenterAdminCourse>;
}

export class CenterAdminCourseValidationError extends Error {
  field: string;

  constructor(field: string, message: string) {
    super(message);
    this.name = "CenterAdminCourseValidationError";
    this.field = field;
  }
}

export async function apiGetCenterAdminCourses(
  centerSlug: string,
  options: { search?: string; status?: string; page?: number; perPage?: number } = {}
): Promise<CenterAdminCourseListResponse> {
  const query = new URLSearchParams();
  if (options.search?.trim()) query.set("search", options.search.trim());
  if (options.status) query.set("status", options.status);
  if (options.page) query.set("page", String(options.page));
  if (options.perPage) query.set("per_page", String(options.perPage));
  const suffix = query.size ? `?${query.toString()}` : "";
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/courses${suffix}`
  );
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Failed to load courses.");
  return data as CenterAdminCourseListResponse;
}

export async function apiCreateCenterAdminCourse(
  centerSlug: string,
  payload: {
    title: string;
    slug: string;
    language_id: number;
    level_id: number;
    study_format: "online" | "in_person" | "hybrid";
    source_locale: string;
  }
): Promise<CenterAdminCourse> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/courses`,
    { method: "POST", body: JSON.stringify(payload) }
  );
  const data = await response.json().catch(() => null);
  if (!response.ok) {
    const firstValidationEntry = data?.errors && Object.entries(data.errors)[0];
    const field = firstValidationEntry?.[0];
    const firstValidationError = firstValidationEntry?.[1];
    if (field && Array.isArray(firstValidationError)) {
      throw new CenterAdminCourseValidationError(field, String(firstValidationError[0]));
    }
    throw new Error(
      data?.message || "Failed to create course."
    );
  }
  return data.data as CenterAdminCourse;
}

export async function apiGetTrainingAssignments(centerSlug: string): Promise<TrainingAssignmentData> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/training-assignments`);
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Failed to load training assignments.");
  return data as TrainingAssignmentData;
}

export async function apiGetCohortTimetableWeek(
  centerSlug: string,
  cohortId: number,
  weekDate: string,
): Promise<CohortTimetableWeek> {
  const query = new URLSearchParams({
    week_date: weekDate,
    cohort_id: String(cohortId),
  });
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/timetable?${query.toString()}`,
    { cache: "no-store" },
  );
  const data = await response.json().catch(() => null);
  if (!response.ok) {
    throw new Error(data?.message || "Could not load this week's timetable.");
  }
  if (!data?.data || !Array.isArray(data.data.events)) {
    throw new Error("The selected week's timetable response is invalid.");
  }
  return data.data as CohortTimetableWeek;
}

export interface CourseEnrollmentRow {
  id: number; status: string; start_at: string; end_at: string | null;
  student: { id: number; name: string; email: string };
  cohort: { id: number; name: string; status: string } | null;
}

export async function apiGetCourseEnrollments(centerSlug: string, courseSlug: string, search = ""): Promise<CourseEnrollmentRow[]> {
  const query = search.trim() ? `?search=${encodeURIComponent(search.trim())}` : "";
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/enrollments${query}`);
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Could not load course students.");
  return (data?.data ?? []) as CourseEnrollmentRow[];
}

export async function apiAddCourseEnrollment(centerSlug: string, courseSlug: string, userId: number, cohortId?: number, financialAuthorization?: { confirmed: boolean; note: string }): Promise<{ message: string; already_enrolled?: boolean; enrollment?: { id: number; status: string } }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/enrollments`, {
    method: "POST", body: JSON.stringify({ user_id: userId, ...(cohortId ? { cohort_id: cohortId } : {}), ...(financialAuthorization ? { financial_confirmed: financialAuthorization.confirmed, financial_authorization_note: financialAuthorization.note } : {}) }),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.user_id?.[0] || data?.errors?.cohort_id?.[0] || data?.message || "Could not enroll student.");
  return data as { message: string };
}

export async function apiUpdateEnrollmentStatus(centerSlug: string, enrollmentId: number, status: string, cohortId?: number): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/enrollments/${enrollmentId}`, { method: "PATCH", body: JSON.stringify({ status, ...(cohortId ? { cohort_id: cohortId } : {}) }) });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.status?.[0] || data?.message || "Could not update enrollment.");
  return data as { message: string };
}

export async function apiGetCourseTeachers(centerSlug: string, courseSlug: string): Promise<{ id: number; name: string; email: string }[]> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/teachers`);
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Could not load instructors.");
  return data.teachers as { id: number; name: string; email: string }[];
}

export async function apiAssignCourseTeacher(centerSlug: string, courseSlug: string, teacherUserId: number): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/teachers`, {
    method: "POST", body: JSON.stringify({ teacher_user_id: teacherUserId }),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.teacher_user_id?.[0] || data?.message || "Could not assign instructor.");
  return data as { message: string };
}

export async function apiRemoveCourseTeacher(centerSlug: string, courseSlug: string, teacherUserId: number): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/teachers/${teacherUserId}`, { method: "DELETE" });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Could not remove instructor.");
  return data as { message: string };
}

export async function apiCreateCourseCohort(centerSlug: string, courseSlug: string, payload: { name: string; code?: string; capacity: number; location_label?: string }): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/cohorts`, { method: "POST", body: JSON.stringify(payload) });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Could not create class group.");
  return { message: "Class group created as a draft." };
}

export async function apiUpdateCohort(centerSlug: string, cohortId: number, payload: { status?: string; teacher_user_id?: number | null; name?: string; code?: string | null; capacity?: number; location_label?: string | null; starts_at?: string | null; ends_at?: string | null }): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/cohorts/${cohortId}`, { method: "PATCH", body: JSON.stringify(payload) });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.message || "Could not update class group.");
  return { message: "Class group updated." };
}

export async function apiSaveCohortSchedules(centerSlug: string, cohortId: number, schedules: TrainingAssignmentCohort["schedules"]): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/cohorts/${cohortId}/schedules`, { method: "PUT", body: JSON.stringify({ schedules }) });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.schedules?.[0] || data?.message || "Could not save class schedule.");
  return { message: "Weekly schedule saved." };
}

export async function apiEnrollStudentInCohort(centerSlug: string, cohortId: number, userId: number, financialAuthorization?: { confirmed: boolean; note: string }): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/cohorts/${cohortId}/students`, {
    method: "POST", body: JSON.stringify({ user_id: userId, ...(financialAuthorization ? { financial_confirmed: financialAuthorization.confirmed, financial_authorization_note: financialAuthorization.note } : {}) }),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.user_id?.[0] || data?.errors?.cohort_id?.[0] || data?.message || "Could not link student to the training group.");
  return data as { message: string };
}

export async function apiAssignTeacherToCohort(centerSlug: string, cohortId: number, teacherUserId: number): Promise<{ message: string }> {
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/cohorts/${cohortId}/teacher`, {
    method: "PUT", body: JSON.stringify({ teacher_user_id: teacherUserId }),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok) throw new Error(data?.errors?.teacher_user_id?.[0] || data?.message || "Could not assign teacher to the training group.");
  return data as { message: string };
}

/**
 * Fetch all users belonging to a center.
 */
export async function apiGetCenterUsers(
  centerSlug: string,
  params: { search?: string; role?: string; page?: number; activeOnly?: boolean } = {}
): Promise<PaginatedResponse<CenterMember>> {
  const query = new URLSearchParams();
  if (params.search) query.set("search", params.search);
  if (params.role) query.set("role", params.role);
  if (params.page) query.set("page", params.page.toString());
  if (params.activeOnly) query.set("active_only", "1");

  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/users?${query.toString()}`
  );

  if (!response.ok) {
    const errorData = await response.json().catch(() => null);
    throw new Error(errorData?.message || "Failed to load center members.");
  }

  return response.json();
}

/**
 * Fetch assignable roles in a center.
 */
export async function apiGetAvailableRoles(
  centerSlug: string
): Promise<CenterRole[]> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/roles`
  );

  if (!response.ok) {
    const errorData = await response.json().catch(() => null);
    throw new Error(
      errorData?.message ||
        `Failed to load available roles (HTTP ${response.status}).`
    );
  }

  const data = await response.json();
  return data.roles || [];
}

/**
 * Update a user's roles within a center.
 */
export async function apiUpdateUserRoles(
  centerSlug: string,
  userId: number,
  roles: string[]
): Promise<{ message: string; user: { roles: CenterRole[] } }> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/users/${userId}/roles`,
    {
      method: "PUT",
      body: JSON.stringify({ roles }),
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    const errorMsg =
      data?.errors?.roles?.[0] || data?.message || "Failed to update roles.";
    throw new Error(errorMsg);
  }

  return data;
}

/**
 * Update a user's membership status (active/suspended).
 */
export async function apiUpdateUserMembershipStatus(
  centerSlug: string,
  userId: number,
  status: "active" | "suspended"
): Promise<{ message: string; status: string }> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/users/${userId}/status`,
    {
      method: "PUT",
      body: JSON.stringify({ status }),
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(data?.message || "Failed to update membership status.");
  }

  return data;
}

/**
 * Add a new or existing user to a center with assigned roles.
 */
export async function apiAddUserToCenter(
  centerSlug: string,
  payload: { email: string; name?: string; roles: string[] }
): Promise<CenterMember> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/users`,
    {
      method: "POST",
      body: JSON.stringify(payload),
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    const errorMsg =
      data?.errors?.email?.[0] ||
      data?.errors?.roles?.[0] ||
      data?.message ||
      "Failed to add user to center.";
    throw new Error(errorMsg);
  }

  return data.user;
}

/**
 * Remove a user from a center.
 */
export async function apiRemoveUserFromCenter(
  centerSlug: string,
  userId: number
): Promise<void> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/users/${userId}`,
    {
      method: "DELETE",
    }
  );

  if (!response.ok) {
    const data = await response.json().catch(() => null);
    throw new Error(data?.message || "Failed to remove user from center.");
  }
}

/**
 * Toggle platform super admin status (Platform Admin only).
 */
export async function apiToggleSuperAdmin(
  userId: number,
  isSuperAdmin: boolean
): Promise<{ message: string; is_platform_admin: boolean }> {
  const response = await authFetch(
    `/api/platform-admin/users/${userId}/super-admin`,
    {
      method: "PUT",
      body: JSON.stringify({ is_super_admin: isSuperAdmin }),
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(data?.message || "Failed to update Super Admin status.");
  }

  return data;
}

/**
 * Update global account status (active, disabled, suspended).
 */
export async function apiUpdateGlobalUserStatus(
  userId: number,
  status: "active" | "disabled" | "suspended"
): Promise<{ message: string; status: string }> {
  const response = await authFetch(
    `/api/platform-admin/users/${userId}/status`,
    {
      method: "PUT",
      body: JSON.stringify({ status }),
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(data?.message || "Failed to update user status.");
  }

  return data;
}


/*
|--------------------------------------------------------------------------
| Platform Learning Center Selection
|--------------------------------------------------------------------------
*/

export interface PlatformCenter {
  id: number;
  name: string;
  slug: string;
  status: string;
  logo_url: string | null;
  default_locale: string;
  courses_count: number;
  members_count: number;
}

export interface PlatformLearningCourse {
  id: number;
  title: string;
  slug: string;
  short_description: string | null;
  cover_image_url: string | null;
  duration_hours: number | null;
  status: "draft" | "published" | "archived";
  published_at: string | null;
  modules_count: number;
}

export interface AdminLearningLesson {
  id: number;
  title: string;
  description: string | null;
  content_type: string;
  duration_minutes: number | null;
  sort_order: number;
  status: "draft" | "published" | "archived";
  published_at: string | null;
}

export interface AdminLearningModule {
  id: number;
  title: string;
  description: string | null;
  sort_order: number;
  status: "draft" | "published" | "archived";
  published_at: string | null;
  lessons: AdminLearningLesson[];
}

export interface AdminLearningOverview {
  access_mode: "admin_preview";
  course: {
    id: number;
    title: string;
    slug: string;
    status: "draft" | "published" | "archived";
    published_at: string | null;
  };
  progress_summary: {
    total_lessons: number;
    completed_lessons: number;
    in_progress_lessons: number;
    not_started_lessons: number;
    completion_percentage: number;
  };
  modules: AdminLearningModule[];
}

export type PlatformCourseStatus = "draft" | "published" | "archived";

export interface PlatformCourseLanguage {
  id: number;
  code: string;
  name: string;
  native_name: string | null;
}

export interface PlatformCourseLevel {
  id: number;
  code: string;
  name: string;
}

export interface PlatformCourseMetadata {
  id: number;
  title: string;
  slug: string;
  short_description: string | null;
  description: string | null;
  description_content_json?: import("@/lib/learning").TipTapDocument | null;
  source_locale: string;
  study_format: "online" | "in_person" | "hybrid";
  enrollment_mode: "individual" | "cohort_based";
  final_exam_policy?: "none" | "optional" | "required";
  duration_hours: number | null;
  cover_image_url: string | null;
  cover_image_alt: string | null;
  status: PlatformCourseStatus;
  published_at: string | null;
  updated_at: string | null;
  language: PlatformCourseLanguage | null;
  level: PlatformCourseLevel | null;
}

export interface PlatformCourseDetails {
  center: { id: number; name: string; slug: string };
  course: PlatformCourseMetadata;
  statistics: {
    modules: number;
    lessons: number;
    published_lessons: number;
    draft_lessons: number;
    archived_lessons: number;
    exercises: number;
    assets: number;
  };
  modules: Array<{
    id: number;
    title: string;
    description: string | null;
    sort_order: number;
    status: PlatformCourseStatus;
    published_at: string | null;
    lesson_count: number;
    published_lesson_count: number;
    lessons: Array<AdminLearningLesson & {
      updated_at: string | null;
      assets_count: number;
      exercises_count: number;
    }>;
  }>;
  language_options: PlatformCourseLanguage[];
  level_options: PlatformCourseLevel[];
}

export interface PlatformCourseUpdatePayload {
  title?: string;
  slug?: string;
  short_description?: string | null;
  description?: string | null;
  description_content_json?: import("@/lib/learning").TipTapDocument | null;
  language_id?: number;
  level_id?: number;
  source_locale?: string;
  study_format?: PlatformCourseMetadata["study_format"];
  duration_hours?: number | null;
  cover_image_url?: string | null;
  cover_image_alt?: string | null;
  status?: PlatformCourseStatus;
}

export class PlatformCourseApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly errors?: Record<string, string[]>
  ) {
    super(message);
    this.name = "PlatformCourseApiError";
  }
}

/**
 * Fetch all platform centers independently of user memberships.
 */
export async function apiGetPlatformCenters(
  params: {
    search?: string;
    status?: string;
    page?: number;
    per_page?: number;
  } = {}
): Promise<PaginatedResponse<PlatformCenter>> {
  const query = new URLSearchParams();

  if (params.search?.trim()) {
    query.set("search", params.search.trim());
  }

  if (params.status && params.status !== "all") {
    query.set("status", params.status);
  }

  if (params.page) {
    query.set("page", String(params.page));
  }

  if (params.per_page) {
    query.set("per_page", String(params.per_page));
  }

  const suffix = query.toString();

  const response = await authFetch(
    `/api/platform-admin/centers${suffix ? `?${suffix}` : ""}`
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(
      data?.message || "Unable to retrieve platform centers."
    );
  }

  return data as PaginatedResponse<PlatformCenter>;
}

/**
 * Fetch all course states for one selected platform center.
 */
export async function apiGetPlatformCenterCourses(
  centerSlug: string,
  params: {
    search?: string;
    status?: string;
    page?: number;
    per_page?: number;
  } = {}
): Promise<{
  center: Omit<PlatformCenter, "courses_count" | "members_count">;
  courses: PaginatedResponse<PlatformLearningCourse>;
}> {
  const query = new URLSearchParams();

  if (params.search?.trim()) {
    query.set("search", params.search.trim());
  }

  if (params.status && params.status !== "all") {
    query.set("status", params.status);
  }

  if (params.page) {
    query.set("page", String(params.page));
  }

  if (params.per_page) {
    query.set("per_page", String(params.per_page));
  }

  const suffix = query.toString();

  const response = await authFetch(
    `/api/platform-admin/centers/${encodeURIComponent(centerSlug)}/courses${suffix ? `?${suffix}` : ""}`
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(
      data?.message || "Unable to retrieve center courses."
    );
  }

  return data;
}

/** Retrieve one center-scoped course and its lightweight curriculum summary. */
export async function apiGetPlatformCourseDetails(
  centerSlug: string,
  courseSlug: string
): Promise<PlatformCourseDetails> {
  const response = await authFetch(
    `/api/platform-admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`,
    { method: "GET", cache: "no-store" }
  );
  const body = await response.json().catch(() => null);

  if (!response.ok) {
    throw new PlatformCourseApiError(
      body?.message || "Unable to load course details.",
      response.status,
      body?.errors && typeof body.errors === "object" ? body.errors : undefined
    );
  }

  const details = body?.data as PlatformCourseDetails | undefined;
  if (!details?.course || !Array.isArray(details.modules)) {
    throw new PlatformCourseApiError("The course details response is invalid.", response.status);
  }

  return details;
}

/** Update course metadata or change its publication state. */
export async function apiUpdatePlatformCourse(
  centerSlug: string,
  courseSlug: string,
  payload: PlatformCourseUpdatePayload
): Promise<PlatformCourseMetadata> {
  const response = await authFetch(
    `/api/platform-admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`,
    {
      method: "PUT",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload),
    }
  );
  const body = await response.json().catch(() => null);

  if (!response.ok) {
    throw new PlatformCourseApiError(
      body?.message || "Unable to save course changes.",
      response.status,
      body?.errors && typeof body.errors === "object" ? body.errors : undefined
    );
  }

  const course = body?.data as PlatformCourseMetadata | undefined;
  if (!course?.id) {
    throw new PlatformCourseApiError("The updated course response is invalid.", response.status);
  }

  return course;
}

/**
 * Retrieve the administrative learning overview for one course.
 *
 * Laravel determines admin preview permissions from the authenticated user.
 */
export async function apiGetPlatformLearningOverview(
  centerSlug: string,
  courseSlug: string
): Promise<AdminLearningOverview> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/learn`,
    {
      method: "GET",
      cache: "no-store",
    }
  );

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    throw new Error(
      data?.message || "Unable to retrieve the course curriculum."
    );
  }

  const overview = data?.data as AdminLearningOverview | undefined;

  if (!overview || overview.access_mode !== "admin_preview") {
    throw new Error(
      "The server did not authorize administrative preview."
    );
  }

  return overview;
}
