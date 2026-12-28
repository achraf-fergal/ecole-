
import { authFetch } from "@/lib/auth";

/*
|--------------------------------------------------------------------------
| Learning Domain Types
|--------------------------------------------------------------------------
*/

export type LessonContentType =
  | "text"
  | "video"
  | "image"
  | "file"
  | "quiz"
  | "mixed"
  | "reading"
  | "resources"
  | "exercise"
  | "legacy_mixed";

export type LessonProgressStatus =
  | "not_started"
  | "in_progress"
  | "completed";

export type ProgressionMode = "free" | "sequential";
export type LessonStepStatus = "locked" | "not_started" | "in_progress" | "completed";

export interface LearningStepState {
  id: number;
  lesson_block_id: number;
  step_type: "text" | "media" | "exercise";
  node_index: number | null;
  sort_order: number;
  status: LessonStepStatus;
  completed_at: string | null;
}

export type LearningAccessMode =
  | "student"
  | "teacher"
  | "admin_preview";

export type LearningContentStatus =
  | "draft"
  | "published"
  | "archived";

export type LessonAssetType =
  | "file"
  | "image"
  | "video"
  | "external_link";

export type QuestionType =
  | "single_choice"
  | "true_false"
  | "multiple_select"
  | "short_answer"
  | "fill_in_the_blanks";

export interface ShortAnswerNormalization {
  case_sensitive: boolean;
  trim_whitespace: boolean;
  collapse_internal_whitespace: boolean;
  punctuation_sensitive: boolean;
  diacritic_sensitive: boolean;
}

export interface ShortAnswerConfig {
  accepted_answers: string[];
  normalization: ShortAnswerNormalization;
}

/*
|--------------------------------------------------------------------------
| Shared API Types
|--------------------------------------------------------------------------
*/

export interface ApiResource<T> {
  data: T;
}

export interface LearningRouteParams {
  centerSlug: string;
  courseSlug: string;
  lessonId: number | string;
}

export interface LearningCourseSummary {
  id: number;
  title: string;
  slug: string;
  short_description: string | null;
  duration_hours: number | string | null;
  cover_image_url: string | null;
  language: string | null;
  level: string | null;
  study_format: string;
  status: LearningContentStatus;
  published_at: string | null;
  progression_mode: ProgressionMode;
}

export interface LearningLessonCourse {
  id: number;
  title: string;
  slug: string;
  status: LearningContentStatus;
  published_at: string | null;
  progression_mode: ProgressionMode;
}

export interface LearningModuleSummary {
  id: number;
  title: string;
  description: string | null;
  sort_order: number;
  status: LearningContentStatus;
  published_at: string | null;
}

/*
|--------------------------------------------------------------------------
| Progress Types
|--------------------------------------------------------------------------
*/

export interface LessonProgress {
  status: LessonProgressStatus;
  last_position_seconds: number;
  started_at: string | null;
  completed_at: string | null;
  last_accessed_at: string | null;
}

export interface LearningProgressSummary {
  total_lessons: number;
  completed_lessons: number;
  in_progress_lessons: number;
  not_started_lessons: number;
  completion_percentage: number;
}

/*
|--------------------------------------------------------------------------
| Learning Overview
|--------------------------------------------------------------------------
*/

export interface LearningOverviewLesson {
  id: number;
  title: string;
  description: string | null;
  content_type: LessonContentType;
  duration_minutes: number | null;
  sort_order: number;
  status: LearningContentStatus;
  published_at: string | null;
  progress: LessonProgress | null;
  progression: { status: "locked" | "not_started" | "in_progress" | "completed"; completed_steps: number; total_steps: number } | null;
}

export interface LearningOverviewModule {
  id: number;
  title: string;
  description: string | null;
  sort_order: number;
  status: LearningContentStatus;
  published_at: string | null;
  lessons: LearningOverviewLesson[];
  assessment: LearningModuleAssessmentSummary | null;
}

export interface LearningModuleAssessmentSummary {
  status: "locked" | "available" | "in_progress" | "passed" | "failed";
  title: string;
  revision_id: number;
  attempts_remaining: number | null;
}

export interface LearningFinalExamSummary {
  status: "unavailable" | "locked" | "available" | "in_progress" | "passed" | "attempts_exhausted";
  reason_code?: "not_configured" | "disabled" | "unpublished" | null;
  title: string;
  revision_id: number | null;
  attempts_remaining: number | null;
  reasons: string[];
}

export interface LearningOverview {
  access_mode: LearningAccessMode;
  progress_available: boolean;
  continue_target: { type: "lesson"; lesson_id: number } | { type: "assessment"; module_id: number } | { type: "final_exam" } | { type: "final_exam_locked"; reasons: string[] } | { type: "completed" } | null;
  final_exam?: LearningFinalExamSummary | null;
  course: LearningCourseSummary;
  progress_summary: LearningProgressSummary;
  modules: LearningOverviewModule[];
}

export interface MyLearningCourse {
  center: { id: number; name: string; slug: string };
  course: {
    id: number;
    title: string;
    slug: string;
    short_description: string | null;
    cover_image_url: string | null;
    language: string | null;
    level: string | null;
    study_format: string;
    progression_mode: ProgressionMode;
  };
  progress: {
    percentage: number;
    completed_lessons: number;
    total_lessons: number;
    last_accessed_at: string | null;
    completed_assessments: number;
    total_assessments: number;
  };
}

export interface TeacherCourse {
  id: number;
  title: string;
  slug: string;
  short_description: string | null;
  cover_image_url: string | null;
  study_format: string;
  enrollment_mode: string;
  status: string;
  language: string | null;
  level: string | null;
  assigned_cohort_count: number;
}

export interface WeeklyTimetableEvent {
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
  delivery_mode: "in_person" | "online";
  teachers: { id: number; name: string | null; role: string }[];
}

export interface WeeklyTimetableCenter {
  center: { id: number; name: string; slug: string; timezone: string };
  week_start: string;
  week_end: string;
  events: WeeklyTimetableEvent[];
}

export async function getMyLearning(): Promise<MyLearningCourse[]> {
  return requestLearningData<MyLearningCourse[]>('/api/my-learning', { method: 'GET' });
}

export async function getMyTimetable(weekDate: string): Promise<WeeklyTimetableCenter[]> {
  const query = new URLSearchParams({ week_date: weekDate });
  return requestLearningData<WeeklyTimetableCenter[]>(`/api/my-timetable?${query.toString()}`, { method: 'GET' });
}

export async function getTeacherCourses(centerSlug: string): Promise<TeacherCourse[]> {
  const center = encodeRouteSegment(centerSlug, 'center slug');
  return requestLearningData<TeacherCourse[]>(`/api/centers/${center}/teacher/courses`, { method: 'GET' });
}

export interface TeacherCourseWorkspace {
  course: TeacherCourse & { description: string | null; progression_mode: ProgressionMode };
  cohorts: TeacherCohort[];
}

export interface TeacherCohort {
  id: number;
  name: string;
  code: string | null;
  status: string;
  starts_at: string | null;
  ends_at: string | null;
  active_student_count: number;
  course: { id: number; title: string; slug: string };
}

export async function getTeacherCourseWorkspace(centerSlug: string, courseSlug: string): Promise<TeacherCourseWorkspace> {
  const center = encodeRouteSegment(centerSlug, 'center slug');
  const course = encodeRouteSegment(courseSlug, 'course slug');
  return requestLearningData<TeacherCourseWorkspace>(`/api/centers/${center}/teacher/courses/${course}`, { method: 'GET' });
}

export async function getTeacherCohorts(centerSlug: string): Promise<TeacherCohort[]> {
  const center = encodeRouteSegment(centerSlug, 'center slug');
  return requestLearningData<TeacherCohort[]>(`/api/centers/${center}/teacher/cohorts`, { method: 'GET' });
}

export async function getTeacherTimetable(centerSlug: string, weekDate: string): Promise<WeeklyTimetableCenter> {
  const center = encodeRouteSegment(centerSlug, 'center slug');
  const query = new URLSearchParams({ week_date: weekDate });
  return requestLearningData<WeeklyTimetableCenter>(`/api/centers/${center}/teacher/timetable?${query.toString()}`, { method: 'GET' });
}

export interface ModuleAssessmentQuestion {
  id: number;
  question_type: QuestionType;
  prompt: string;
  points: number | string;
  options: Array<{ id: number; option_text: string }>;
  blank_ids?: string[];
}

export interface ModuleAssessmentAttempt {
  id: number;
  attempt_number: number;
  status: "in_progress" | "graded";
  questions: Array<ModuleAssessmentQuestion & {
    selected_option_id: number | null;
    selected_option_ids: number[] | null;
    text_answer: string | null;
    blank_answers?: Record<string, string> | null;
  }>;
  result?: { score: string | null; max_score: string | null; percentage: string | null; passed: boolean | null; attempts_remaining: number | null };
}

export interface ModuleAssessmentData {
  id: number;
  status: "published";
  revision: { id: number; version_number: number; title: string; instructions: string | null; total_points: number; passing_score: number; max_attempts: number | null; questions: ModuleAssessmentQuestion[] };
}

export interface ModuleAssessmentCurrent {
  active_attempt: ModuleAssessmentAttempt | null;
  attempts_remaining: number | null;
}

export interface ModuleAssessmentAnswerPayload {
  question_id: number;
  selected_option_id?: number | null;
  selected_option_ids?: number[];
  text_answer?: string | null;
  blank_answers?: Record<string, string>;
}

export interface CourseFinalExamStatus {
  availability: { enabled: boolean; published: boolean; published_revision_number: number | null };
  exam: {
    id: number; revision_id: number; version_number: number; title: string; instructions: string | null; total_points: number; passing_score: number;
    max_attempts: number | null;
    questions: Array<{
      id: number; question_type: QuestionType; prompt: string; points: number;
      options: Array<{ id: number; option_text: string; sort_order: number }>;
    }>;
  } | null;
  status: "unavailable" | "locked" | "available" | "in_progress" | "passed" | "attempts_exhausted";
  reason_code?: "not_configured" | "disabled" | "unpublished" | null;
  eligible: boolean;
  reasons: string[];
  attempts_remaining: number | null;
  published_revision_id: number | null;
  active_attempt: ExerciseAttemptData | null;
  latest_attempt: ExerciseAttemptData | null;
  certificate: { status: "issued" | "revoked"; certificate_number: string; issued_at: string; verification_url: string; download_url: string } | null;
}

export interface CourseFinalExamSubmission {
  attempt: ExerciseAttemptData;
  certificate: CourseFinalExamStatus["certificate"];
}

export type CourseFinalExamHistoryItem = ExerciseAttemptData;
/*
|--------------------------------------------------------------------------
| Lesson Content
|--------------------------------------------------------------------------
*/

export interface LearningLesson {
  id: number;
  title: string;
  description: string | null;
  content_type: LessonContentType;
  body: string | null;
  content_locale: string | null;
  duration_minutes: number | null;
  sort_order: number;
  status: LearningContentStatus;
  published_at: string | null;
}

export interface LearningLessonModule {
  id: number;
  title: string;
  description: string | null;
  status: LearningContentStatus;
  published_at: string | null;
}

export interface LearningNavigationLesson {
  id: number;
  title: string;
}

export interface LearningLessonNavigation {
  previous_lesson: LearningNavigationLesson | null;
  next_lesson: LearningNavigationLesson | null;
}

/*
|--------------------------------------------------------------------------
| Lesson Assets
|--------------------------------------------------------------------------
*/

export interface LearningLessonAsset {
  id: number;
  title: string | null;
  asset_type: LessonAssetType;
  original_filename: string | null;
  mime_type: string | null;
  size_bytes: number | null;
  duration_seconds: number | null;
  video_thumbnail_url?: string | null;
  alt_text: string | null;
  caption: string | null;
  is_downloadable: boolean;
  sort_order: number;
  status: "processing" | "active" | "failed" | "archived";
}

/*
|--------------------------------------------------------------------------
| Exercise Types
|--------------------------------------------------------------------------
*/

export interface LearningExerciseOption {
  id: number;
  option_text: string;
  sort_order: number;
  is_correct?: boolean;
}

export interface LearningQuestion {
  id: number;
  question_type: QuestionType;
  prompt: string;
  explanation?: string | null;
  points: number | string | null;
  sort_order: number;
  options: LearningExerciseOption[];
  answer_config?: ShortAnswerConfig | null;
}

export interface LearningExercise {
  id: number;
  title: string;
  instructions: string | null;
  total_points: number | string | null;
  max_attempts: number | null;
  passing_score: number | string | null;
  sort_order: number;
  status: LearningContentStatus;
  published_at: string | null;
  questions: LearningQuestion[];
}

/*
|--------------------------------------------------------------------------
| Revision & Block Content Types
|--------------------------------------------------------------------------
*/

export interface LessonRevisionSummary {
  id: number;
  version_number: number;
  status: "draft" | "published" | "superseded";
  title: string;
  description: string | null;
  content_locale: string;
  duration_minutes: number | null;
  created_at: string | null;
  published_at: string | null;
}

export interface TipTapMark {
  type: string;
  attrs?: Record<string, unknown>;
}

export interface TipTapNode {
  type: string;
  attrs?: Record<string, unknown>;
  content?: TipTapNode[];
  marks?: TipTapMark[];
  text?: string;
}

export interface TipTapDocument {
  type: "doc";
  content?: TipTapNode[];
}

export type LessonBlockType = "text" | "media" | "exercise";

export interface LessonBlock {
  id: number;
  block_type: LessonBlockType;
  sort_order: number;
  content_json: TipTapDocument | null;
  settings?: Record<string, unknown> | null;
  asset: LearningLessonAsset | null;
  exercise: LearningExercise | null;
  steps?: LearningStepState[];
}

/*
|--------------------------------------------------------------------------
| Complete Lesson Response
|--------------------------------------------------------------------------
*/

export interface LearningLessonData {
  access_mode: LearningAccessMode;
  progress_available: boolean;
  course: LearningLessonCourse;
  module: LearningLessonModule;
  lesson: LearningLesson;
  revision?: LessonRevisionSummary | null;
  blocks?: LessonBlock[];
  progress: LessonProgress | null;
  assets: LearningLessonAsset[];
  exercises: LearningExercise[];
  navigation: LearningLessonNavigation;
  progression: { mode: ProgressionMode; lesson_status: string; steps: LearningStepState[] } | null;
}

/*
|--------------------------------------------------------------------------
| Progress Update
|--------------------------------------------------------------------------
*/

export interface UpdateLessonProgressPayload {
  last_position_seconds?: number;
}

export interface LessonProgressResponse {
  lesson_id: number;
  status: Exclude<LessonProgressStatus, "not_started">;
  last_position_seconds: number;
  started_at: string | null;
  completed_at: string | null;
  last_accessed_at: string | null;
}

/*
|--------------------------------------------------------------------------
| Media Access Types
|--------------------------------------------------------------------------
*/

export interface StoredAssetAccess {
  type: "stored_asset";
  asset_id: number;
  asset_type: "file" | "image";
  url: string;
  expires_at: string;
  mime_type: string | null;
  can_download: boolean;
  alt_text: string | null;
  caption: string | null;
}

export interface ExternalAssetAccess {
  type: "external_link";
  asset_id: number;
  url: string;
  expires_at: null;
  can_download: false;
  title: string | null;
}

export interface CloudflareVideoAccess {
  type?: "cloudflare_stream";
  provider: "cloudflare_stream";
  player_url: string;
  hls_url: string;
  dash_url: string;
  expires_at: string;
  tracking_token?: string;
}

export interface ExternalVideoAccess {
  type: "external_video";
  provider: "youtube" | "google_drive";
  embed_url: string;
  open_url: string;
  expires_at: null;
  tracking_token?: string;
}

export type LessonAssetAccess =
  | StoredAssetAccess
  | ExternalAssetAccess
  | CloudflareVideoAccess
  | ExternalVideoAccess;

/*
|--------------------------------------------------------------------------
| API Error Handling
|--------------------------------------------------------------------------
*/

export type LearningValidationErrors = Record<string, string[]>;

export class LearningApiError extends Error {
  readonly status: number;
  readonly errors?: LearningValidationErrors;

  constructor(
    message: string,
    status: number,
    errors?: LearningValidationErrors
  ) {
    super(message);

    this.name = "LearningApiError";
    this.status = status;
    this.errors = errors;
  }
}

/**
 * Safely read an API response as JSON.
 */
async function readResponseBody(
  response: Response
): Promise<unknown> {
  const text = await response.text();

  if (!text) {
    return null;
  }

  try {
    return JSON.parse(text) as unknown;
  } catch {
    return null;
  }
}

function isRecord(
  value: unknown
): value is Record<string, unknown> {
  return (
    typeof value === "object" &&
    value !== null &&
    !Array.isArray(value)
  );
}

function getApiErrorMessage(
  body: unknown,
  fallback: string
): string {
  if (!isRecord(body)) {
    return fallback;
  }

  if (
    typeof body.message === "string" &&
    body.message.trim()
  ) {
    return body.message;
  }

  return fallback;
}

function getValidationErrors(
  body: unknown
): LearningValidationErrors | undefined {
  if (!isRecord(body) || !isRecord(body.errors)) {
    return undefined;
  }

  const errors: LearningValidationErrors = {};

  for (const [key, value] of Object.entries(body.errors)) {
    if (
      Array.isArray(value) &&
      value.every((item) => typeof item === "string")
    ) {
      errors[key] = value;
    }
  }

  return Object.keys(errors).length > 0
    ? errors
    : undefined;
}

/*
|--------------------------------------------------------------------------
| Route Validation
|--------------------------------------------------------------------------
*/

/**
 * Encode route segments safely.
 * Path traversal and empty values are rejected.
 */
function encodeRouteSegment(
  value: string | number,
  name: string
): string {
  const normalized = String(value).trim();

  if (
    !normalized ||
    normalized.length > 180 ||
    normalized.includes("/") ||
    normalized.includes("\\") ||
    normalized === "." ||
    normalized === ".." ||
    normalized.includes("\0")
  ) {
    throw new Error(`Invalid ${name}.`);
  }

  return encodeURIComponent(normalized);
}

function buildLearningBasePath(
  centerSlug: string,
  courseSlug: string,
  accessMode: LearningAccessMode = "student"
): string {
  const center = encodeRouteSegment(
    centerSlug,
    "center slug"
  );

  const course = encodeRouteSegment(
    courseSlug,
    "course slug"
  );

  return accessMode === "teacher"
    ? `/api/centers/${center}/teacher/courses/${course}`
    : `/api/centers/${center}/courses/${course}/learn`;
}

function buildLessonPath(
  params: LearningRouteParams,
  accessMode: LearningAccessMode = "student"
): string {
  const basePath = buildLearningBasePath(
    params.centerSlug,
    params.courseSlug,
    accessMode
  );

  const lessonId = String(params.lessonId);

  if (!/^\d+$/.test(lessonId)) {
    throw new Error("Invalid lesson ID.");
  }

  return `${basePath}/lessons/${lessonId}`;
}

/*
|--------------------------------------------------------------------------
| Shared Authenticated Request
|--------------------------------------------------------------------------
*/

/**
 * Perform an authenticated learning API request.
 *
 * All learning data is fetched without public caching.
 * HttpOnly cookies and CSRF are handled by authFetch.
 */
async function requestLearningData<T>(
  endpoint: string,
  init: RequestInit = {}
): Promise<T> {
  if (typeof window === "undefined") {
    throw new Error(
      "Learning API requests must run in the browser."
    );
  }

  let response: Response;

  try {
    response = await authFetch(endpoint, {
      ...init,
      cache: "no-store",
    });
  } catch {
    throw new LearningApiError(
      "Unable to connect to the learning service.",
      0
    );
  }

  const body = await readResponseBody(response);

  if (!response.ok) {
    throw new LearningApiError(
      getApiErrorMessage(
        body,
        "Learning request failed."
      ),
      response.status,
      getValidationErrors(body)
    );
  }

  if (!isRecord(body) || !("data" in body)) {
    throw new LearningApiError(
      "Invalid learning API response.",
      response.status
    );
  }

  return body.data as T;
}

/**
 * Perform an authenticated request against the learning API expecting paginated data.
 */
async function requestLearningPaginatedData<T>(
  endpoint: string,
  init: RequestInit = {}
): Promise<{ data: T[]; meta: PaginationMeta }> {
  if (typeof window === "undefined") {
    throw new Error(
      "Learning API requests must run in the browser."
    );
  }

  let response: Response;

  try {
    response = await authFetch(endpoint, {
      ...init,
      cache: "no-store",
    });
  } catch {
    throw new LearningApiError(
      "Unable to connect to the learning service.",
      0
    );
  }

  const body = await readResponseBody(response);

  if (!response.ok) {
    throw new LearningApiError(
      getApiErrorMessage(
        body,
        "Learning request failed."
      ),
      response.status,
      getValidationErrors(body)
    );
  }

  if (!isRecord(body) || !("data" in body) || !("meta" in body)) {
    throw new LearningApiError(
      "Invalid learning API paginated response.",
      response.status
    );
  }

  return {
    data: body.data as T[],
    meta: body.meta as PaginationMeta,
  };
}

/*
|--------------------------------------------------------------------------
| Learning Overview API
|--------------------------------------------------------------------------
*/

/**
 * Retrieve the complete published course curriculum
 * and the current student's progress.
 */
export async function getLearningOverview(
  centerSlug: string,
  courseSlug: string,
  signal?: AbortSignal,
  accessMode: LearningAccessMode = "student"
): Promise<LearningOverview> {
  const endpoint = buildLearningBasePath(
    centerSlug,
    courseSlug,
    accessMode
  );

  const overviewEndpoint = accessMode === "teacher" ? `${endpoint}/overview` : endpoint;

  return requestLearningData<LearningOverview>(
    overviewEndpoint,
    {
      method: "GET",
      signal,
    }
  );
}

/*
|--------------------------------------------------------------------------
| Lesson Details API
|--------------------------------------------------------------------------
*/

/**
 * Retrieve one published lesson and its resources.
 */
export async function getLearningLesson(
  params: LearningRouteParams,
  signal?: AbortSignal,
  accessMode: LearningAccessMode = "student"
): Promise<LearningLessonData> {
  const endpoint = buildLessonPath(params, accessMode);

  return requestLearningData<LearningLessonData>(
    endpoint,
    {
      method: "GET",
      signal,
    }
  );
}

/*
|--------------------------------------------------------------------------
| Lesson Progress API
|--------------------------------------------------------------------------
*/

/**
 * Save video playback position.
 */
export async function updateLessonProgress(
  params: LearningRouteParams,
  payload: UpdateLessonProgressPayload
): Promise<LessonProgressResponse> {
  if (
    payload.last_position_seconds !== undefined &&
    (
      !Number.isInteger(payload.last_position_seconds) ||
      payload.last_position_seconds < 0
    )
  ) {
    throw new Error("Invalid lesson playback position.");
  }

  if (payload.last_position_seconds === undefined) {
    throw new Error("No lesson progress data provided.");
  }

  const endpoint = `${buildLessonPath(params)}/progress`;

  return requestLearningData<LessonProgressResponse>(
    endpoint,
    {
      method: "PATCH",
      body: JSON.stringify(payload),
    }
  );
}

export type LearningStepViewEvent = "text_viewed" | "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | "video_self_attested";

export async function completeLearningStep(
  params: LearningRouteParams,
  stepId: number,
  event: LearningStepViewEvent,
  trackingToken?: string
): Promise<{ step_id: number; status: "completed" }> {
  if (!Number.isSafeInteger(stepId) || stepId <= 0) throw new Error("Invalid learning step ID.");
  return requestLearningData<{ step_id: number; status: "completed" }>(`${buildLessonPath(params)}/steps/${stepId}/complete`, {
    method: "POST",
    body: JSON.stringify({ event, ...(trackingToken ? { tracking_token: trackingToken } : {}) }),
  });
}

export interface VideoPlaybackHeartbeatResult {
  accumulated_watched_seconds: number;
  required_watch_seconds: number;
  eligible: boolean;
}

export async function recordVideoPlaybackHeartbeat(
  params: LearningRouteParams,
  stepId: number,
  trackingToken: string,
  currentTimeSeconds: number,
  isPlaying: boolean
): Promise<VideoPlaybackHeartbeatResult> {
  if (!Number.isSafeInteger(stepId) || stepId <= 0) throw new Error("Invalid learning step ID.");
  if (!trackingToken.trim()) throw new Error("A video playback session is required.");
  if (!Number.isFinite(currentTimeSeconds) || currentTimeSeconds < 0) throw new Error("Invalid video playback position.");

  return requestLearningData<VideoPlaybackHeartbeatResult>(`${buildLessonPath(params)}/steps/${stepId}/video-heartbeats`, {
    method: "POST",
    body: JSON.stringify({
      tracking_token: trackingToken,
      current_time_seconds: currentTimeSeconds,
      is_playing: isPlaying,
    }),
  });
}

/*
|--------------------------------------------------------------------------
| Lesson Asset Access API
|--------------------------------------------------------------------------
*/

/**
 * Request short-lived access to a protected lesson asset.
 */
export async function getLessonAssetAccess(
  params: LearningRouteParams,
  assetId: number,
  accessMode: LearningAccessMode = "student",
  stepId?: number
): Promise<LessonAssetAccess> {
  if (!Number.isSafeInteger(assetId) || assetId <= 0) {
    throw new Error("Invalid asset ID.");
  }
  if (stepId !== undefined && (!Number.isSafeInteger(stepId) || stepId <= 0)) {
    throw new Error("Invalid learning step ID.");
  }

  const stepQuery = stepId === undefined ? "" : `?step_id=${encodeURIComponent(String(stepId))}`;
  const endpoint =
    `${buildLessonPath(params, accessMode)}/assets/${assetId}/access${stepQuery}`;

  return requestLearningData<LessonAssetAccess>(
    endpoint,
    {
      method: "GET",
    }
  );
}

/**
 * Download an authorized asset through the authenticated API.
 *
 * The filename is extracted from Content-Disposition when available.
 */
export async function downloadLessonAsset(
  params: LearningRouteParams,
  assetId: number,
  accessMode: LearningAccessMode = "student"
): Promise<{
  blob: Blob;
  filename: string;
}> {
  if (!Number.isSafeInteger(assetId) || assetId <= 0) {
    throw new Error("Invalid asset ID.");
  }

  const endpoint =
    `${buildLessonPath(params, accessMode)}/assets/${assetId}/download`;

  let response: Response;

  try {
    response = await authFetch(endpoint, {
      method: "GET",
      cache: "no-store",
    });
  } catch {
    throw new LearningApiError(
      "Unable to download the learning resource.",
      0
    );
  }

  if (!response.ok) {
    const body = await readResponseBody(response);

    throw new LearningApiError(
      getApiErrorMessage(
        body,
        "Unable to download the learning resource."
      ),
      response.status,
      getValidationErrors(body)
    );
  }

  const disposition = response.headers.get(
    "Content-Disposition"
  );

  const filenameMatch = disposition?.match(
    /filename\*?=(?:UTF-8'')?["']?([^;"']+)["']?/i
  );

  const filename = filenameMatch?.[1]
    ? decodeURIComponent(filenameMatch[1].trim())
    : `learning-resource-${assetId}`;

  return {
    blob: await response.blob(),
    filename,
  };
}

/*
|--------------------------------------------------------------------------
| Exercise Assessment API
|--------------------------------------------------------------------------
*/

export interface AttemptQuestionOption {
  id: number;
  option_text: string;
  sort_order: number;
  is_correct?: boolean;
}

export interface AttemptBlankFeedback {
  id: string;
  is_correct: boolean;
  student_answer?: string;
  accepted_answers?: string[];
  points_awarded?: number;
  points_possible?: number;
}

export interface ResultVisibilityPolicy {
  results_released: boolean;
  release_timing: "immediately" | "after_final_attempt";
  show_score: boolean;
  show_percentage: boolean;
  show_pass_fail: boolean;
  show_question_results: boolean;
  show_student_answers: boolean;
  show_correct_answers: boolean;
  show_explanations: boolean;
  show_points_per_question: boolean;
}

export interface AttemptQuestion {
  id: number;
  question_type: QuestionType;
  assessment_skill?: string | null;
  placement_stimulus_id?: number | null;
  prompt: string;
  points_possible: number | null;
  selected_option_id: number | null;
  selected_option_ids?: number[] | null;
  text_answer?: string | null;
  blank_answers?: Record<string, string> | null;
  blanks?: AttemptBlankFeedback[];
  options: AttemptQuestionOption[];
  is_correct?: boolean;
  result_status?: "correct" | "incorrect" | "unanswered";
  points_awarded?: number;
  correct_option_id?: number;
  correct_option_ids?: number[];
  accepted_answers?: string[];
  explanation?: string | null;
}

export interface ExerciseAttemptData {
  id: number;
  exercise_id: number;
  course_final_exam_revision_id?: number | null;
  max_attempts_snapshot?: number | null;
  exam_revision?: { version_number: number; title: string; instructions: string | null } | null;
  attempt_number: number;
  status: "in_progress" | "submitted" | "graded";
  passing_score: number | null;
  max_score: number | null;
  score: number | null;
  percentage: number | null;
  passed: boolean | null;
  correct_count?: number | null;
  incorrect_count?: number | null;
  unanswered_count?: number | null;
  started_at: string;
  time_limit_minutes_snapshot?: number | null;
  deadline_at?: string | null;
  submitted_at: string | null;
  graded_at: string | null;
  show_correct_answers: boolean;
  result_visibility?: ResultVisibilityPolicy;
  stimuli?: { id: number; kind: "reading_passage" | "listening_audio"; title: string; reading_content: { blocks: ({ type: "paragraph" | "heading"; text: string } | { type: "list"; items: string[] })[] } | null; attribution: string; content_license: string; access_route?: string }[];
  questions: AttemptQuestion[];
}

export interface ExerciseCurrentAttemptState {
  exercise: {
    id: number;
    title: string;
    instructions: string | null;
    total_points: number | string;
    passing_score: number;
    max_attempts: number | null;
    attempts_count: number;
    attempts_remaining: number | null;
    can_start_new_attempt: boolean;
    has_active_attempt: boolean;
  };
  active_attempt: ExerciseAttemptData | null;
  latest_completed_attempt: ExerciseAttemptData | null;
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PaginatedExerciseAttempts {
  data: ExerciseAttemptData[];
  meta: PaginationMeta;
}

export interface SaveAttemptAnswerPayload {
  question_id: number;
  selected_option_id?: number | null;
  selected_option_ids?: number[];
  text_answer?: string | null;
  blank_answers?: Record<string, string>;
}

/**
 * Retrieve the current attempt state and attempt counts for an exercise.
 */
export async function getExerciseCurrentAttempt(
  params: LearningRouteParams,
  exerciseId: number
): Promise<ExerciseCurrentAttemptState> {
  const endpoint = `${buildLessonPath(params)}/exercises/${exerciseId}/attempts/current`;

  return requestLearningData<ExerciseCurrentAttemptState>(endpoint, {
    method: "GET",
  });
}

/**
 * Start a new attempt or resume an active one.
 */
export async function startExerciseAttempt(
  params: LearningRouteParams,
  exerciseId: number
): Promise<ExerciseAttemptData> {
  const endpoint = `${buildLessonPath(params)}/exercises/${exerciseId}/attempts`;

  return requestLearningData<ExerciseAttemptData>(endpoint, {
    method: "POST",
  });
}

/**
 * Save draft answer selections for an in-progress attempt.
 */
export async function saveExerciseAttemptAnswers(
  params: LearningRouteParams,
  exerciseId: number,
  answers: SaveAttemptAnswerPayload[]
): Promise<ExerciseAttemptData> {
  const endpoint = `${buildLessonPath(params)}/exercises/${exerciseId}/attempts/current`;

  return requestLearningData<ExerciseAttemptData>(endpoint, {
    method: "PATCH",
    body: JSON.stringify({ answers }),
  });
}

/**
 * Submit an in-progress attempt for server-side grading.
 */
export async function submitExerciseAttempt(
  params: LearningRouteParams,
  exerciseId: number,
  attemptId: number,
  answers?: SaveAttemptAnswerPayload[]
): Promise<ExerciseAttemptData> {
  const endpoint = `${buildLessonPath(params)}/exercises/${exerciseId}/attempts/${attemptId}/submit`;

  return requestLearningData<ExerciseAttemptData>(endpoint, {
    method: "POST",
    body: JSON.stringify(answers ? { answers } : {}),
  });
}

/**
 * Retrieve completed attempt history with pagination metadata.
 */
export async function getExerciseAttemptHistory(
  params: LearningRouteParams,
  exerciseId: number,
  page: number = 1
): Promise<PaginatedExerciseAttempts> {
  const endpoint = `${buildLessonPath(params)}/exercises/${exerciseId}/attempts/history?page=${page}`;

  return requestLearningPaginatedData<ExerciseAttemptData>(endpoint, {
    method: "GET",
  });
}

function moduleAssessmentPath(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number): string {
  if (!Number.isSafeInteger(moduleId) || moduleId <= 0) throw new Error("Invalid module ID.");
  return `${buildLearningBasePath(params.centerSlug, params.courseSlug)}/modules/${moduleId}/assessment`;
}

function courseFinalExamPath(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">): string {
  return `${buildLearningBasePath(params.centerSlug, params.courseSlug)}/final-exam`;
}

export async function getCourseFinalExamStatus(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">): Promise<CourseFinalExamStatus> {
  return requestLearningData(courseFinalExamPath(params), { method: "GET" });
}

export async function startCourseFinalExam(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">): Promise<ExerciseAttemptData> {
  return requestLearningData(`${courseFinalExamPath(params)}/attempts`, { method: "POST" });
}

export async function getCourseFinalExamAttemptStatus(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, attemptId: number): Promise<ExerciseAttemptData> {
  return requestLearningData(`${courseFinalExamPath(params)}/attempts/${attemptId}/status`, { method: "GET" });
}

export async function saveCourseFinalExamAnswers(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, attemptId: number, answers: SaveAttemptAnswerPayload[]): Promise<ExerciseAttemptData> {
  return requestLearningData(`${courseFinalExamPath(params)}/attempts/current`, { method: "PATCH", body: JSON.stringify({ attempt_id: attemptId, answers }) });
}

export async function submitCourseFinalExam(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, attemptId: number, answers: SaveAttemptAnswerPayload[]): Promise<CourseFinalExamSubmission> {
  return requestLearningData(`${courseFinalExamPath(params)}/attempts/current/submit`, { method: "POST", body: JSON.stringify({ attempt_id: attemptId, answers }) });
}

export async function getCourseFinalExamHistory(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">): Promise<CourseFinalExamHistoryItem[]> {
  return requestLearningData(`${courseFinalExamPath(params)}/attempts/history`, { method: "GET" });
}

export async function getModuleAssessment(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number): Promise<{ assessment: ModuleAssessmentData; progression: { status: string } }> {
  return requestLearningData(moduleAssessmentPath(params, moduleId), { method: "GET" });
}

export async function getModuleAssessmentCurrent(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number): Promise<ModuleAssessmentCurrent> {
  return requestLearningData(`${moduleAssessmentPath(params, moduleId)}/attempts/current`, { method: "GET" });
}

export async function startModuleAssessment(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number): Promise<ModuleAssessmentAttempt> {
  return requestLearningData(`${moduleAssessmentPath(params, moduleId)}/attempts`, { method: "POST" });
}

export async function saveModuleAssessmentAnswers(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number, answers: ModuleAssessmentAnswerPayload[]): Promise<ModuleAssessmentAttempt> {
  return requestLearningData(`${moduleAssessmentPath(params, moduleId)}/attempts/current`, { method: "PATCH", body: JSON.stringify({ answers }) });
}

export async function submitModuleAssessment(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number, answers: ModuleAssessmentAnswerPayload[]): Promise<ModuleAssessmentAttempt> {
  return requestLearningData(`${moduleAssessmentPath(params, moduleId)}/attempts/current/submit`, { method: "POST", body: JSON.stringify({ answers }) });
}

export async function getModuleAssessmentHistory(params: Pick<LearningRouteParams, "centerSlug" | "courseSlug">, moduleId: number): Promise<ModuleAssessmentAttempt[]> {
  return requestLearningData(`${moduleAssessmentPath(params, moduleId)}/attempts/history`, { method: "GET" });
}

