import { authFetch } from "@/lib/auth";
import type { ExerciseAttemptData, QuestionType, SaveAttemptAnswerPayload } from "@/lib/learning";
import type { ExerciseAnswerConfigPayload } from "@/lib/admin-learning";

export type PlacementSkill = "grammar" | "vocabulary" | "reading" | "listening";
export type PlacementTaskType = "selected_response" | "true_false" | "gap_fill" | "open_gap_fill" | "word_in_context" | "collocation_choice" | "read_and_select" | "listen_and_select" | "extended_reading" | "short_listening" | "extended_listening" | "short_answer" | "other";
export interface PlacementBlueprintCell { skill: PlacementSkill; cefr_code: string; task_type: PlacementTaskType; question_type: QuestionType; stimulus_policy: "none" | "reading_passage" | "listening_audio"; target_count: number }
export interface PlacementQuestion { id: number; question_type: QuestionType; assessment_skill: PlacementSkill; placement_task_type?: PlacementTaskType | null; placement_stimulus_id?: number | null; target_cefr_level_template_id?: number | null; target_cefr_level?: string | null; prompt: string; points?: number; sort_order?: number; answer_config?: ExerciseAnswerConfigPayload | null; explanation?: string | null; options: { id: number; option_text: string; sort_order?: number; is_correct?: boolean }[] }
export interface PlacementStimulus { id: number; kind: "reading_passage" | "listening_audio"; title: string; reading_content: { blocks: ({ type: "paragraph" | "heading"; text: string } | { type: "list"; items: string[] })[] } | null; transcript?: string | null; source_url?: string | null; attribution: string; content_license: string; media_asset?: { id: number; original_filename: string; mime_type: string; size_bytes: number; checksum_sha256: string; status: "active" | "retained" } | null }
export interface PlacementAttemptStimulus { id: number; kind: PlacementStimulus["kind"]; title: string; reading_content: PlacementStimulus["reading_content"]; attribution: string; content_license: string; access_route?: string }
export interface PlacementTest { id: number; title: string; status: "draft" | "published"; language_id: number; language: { id: number; code: string; name: string } | null; exercise_id: number; max_attempts: number; time_limit_minutes: number; availability_mode: "always" | "single_date" | "date_range" | "duration"; availability_date?: string | null; availability_start_date?: string | null; availability_end_date?: string | null; availability_starts_at?: string | null; availability_duration_minutes?: number | null; availability_timezone?: string; availability_status?: "scheduled" | "available" | "expired"; blueprint_version?: number; blueprint_approved?: boolean; draft_revision?: { id: number; version_number: number; status: string; approved_at: string | null; approved_by_user_id: number | null } | null; published_revision?: { id: number; version_number: number } | null; blueprint?: PlacementBlueprintSnapshot | null; instructions?: string | null; questions?: PlacementQuestion[]; scoring_rules?: { bands: { min_score: number; max_score: number; level_template_id: number }[] } }
export type PlacementAssignmentStatus = "revoked" | "scheduled" | "not_started" | "in_progress" | "time_expired" | "attempts_exhausted" | "retake_available" | "availability_closed" | "availability_expired";

export interface PlacementAssignmentPolicy {
  id: number;
  revision_id: number | null;
  revision_version: number | null;
  title: string;
  time_limit_minutes: number;
  timezone: string;
}

export interface PlacementAccessPolicy {
  max_attempts: number;
  access_starts_at: string;
  access_ends_at: string;
}

export interface PlacementAssignment {
  id: number;
  placement_test_id: number;
  student_profile_id: number;
  revision_id?: number | null;
  revision_version?: number | null;
  pilot_run_id?: number | null;
  student_name?: string | null;
  assigned_at: string;
  results_count?: number;
  attempts_used?: number;
  attempts_remaining?: number;
  max_attempts?: number;
  time_limit_minutes?: number;
  access_starts_at?: string | null;
  access_ends_at?: string | null;
  access_starts_at_local?: string | null;
  access_ends_at_local?: string | null;
  access_timezone?: string;
  access_status?: "revoked" | "scheduled" | "available" | "expired";
  revoked_at?: string | null;
  assignment_status?: PlacementAssignmentStatus;
  latest_attempt?: { id: number; attempt_number: number; status: string; started_at: string | null; submitted_at: string | null; deadline_at: string | null } | null;
  placement_test?: { id: number; title: string; status: string; language: PlacementTest["language"] };
}

export interface PlacementAssignmentManagement {
  assignments: PlacementAssignment[];
  policy: PlacementAssignmentPolicy;
  centerTimezone: string;
  createdCount?: number;
  alreadyAssignedCount?: number;
}
export interface PlacementSkillScore { score: number; max_score: number; percentage: number | null; weight_percentage?: number }
export interface PlacementStudentSkillPerformance { points_earned: number; points_available: number; percentage: number | null }
export interface PlacementStudentPerformanceSummary {
  overall_percentage: number | null;
  skills: Record<PlacementSkill, PlacementStudentSkillPerformance | null>;
}
export interface PlacementStudentResultSummary {
  review_status: string;
  submitted_at: string | null;
  confirmed_level: PlacementResult["confirmed_level"] | null;
  confirmed_center_level: PlacementResult["confirmed_center_level"] | null;
  performance_summary: PlacementStudentPerformanceSummary | null;
}
export interface PlacementBlueprintSnapshot { version?: 1 | 2; skills: Record<string, { required: boolean; min_questions: number }>; cells?: PlacementBlueprintCell[] }
export interface PlacementResult { id: number; student_profile_id: number; student_name: string; total_score: number; overall_percentage: number | null; skill_score_spread_percentage_points?: number | null; skill_scores: Record<string, PlacementSkillScore>; blueprint_snapshot?: PlacementBlueprintSnapshot; recommended_level: { id: number; code: string; name: string } | null; confirmed_level: { id: number; code: string; name: string } | null; recommended_center_level?: { id: number; code: string; name: string } | null; confirmed_center_level?: { id: number; code: string; name: string } | null; review_status: string; manual_review_required: boolean; reviewed_at: string | null; review_note: string | null; exercise_attempt?: ExerciseAttemptData; }
export interface PlacementPilotRun { id: number; placement_test_id: number; revision_id: number; name: string; purpose: string; target_population_notes: string | null; status: "draft" | "open" | "closed"; assignment_count: number; started_at: string | null; closed_at: string | null }
export interface PlacementPilotItem { identity: { center_id: number; revision_id: number; question_id: number }; prompt: string; skill: PlacementSkill | string; task_type?: PlacementTaskType | null; target_cefr_code: string | null; stimulus: { id: number; title: string } | null; usage: { bank_import_count: number; source_bank_revision_id: number | null }; candidate_exposure: { attempt_exposure_count: number; distinct_candidate_count: number; incomplete_attempt_exposure_count: number }; n: number; facility: { value: number; ci95: { method: string; lower: number; upper: number } | null; ci_reason: string | null } | null; answered_facility?: { value: number | null; ci95: { method: string; lower: number; upper: number } | null; ci_reason: string | null } | null; corrected_item_rest: { value: number | null; n: number; reason: string | null; ci95: { method: string; lower: number; upper: number } | null; ci_reason: string | null }; unanswered_count: number; omission_proportion: number | null; options: { option_id: number; text: string; is_correct: boolean; selected_count: number; n: number; proportion_of_completed: number | null }[]; reviews: PlacementItemReview[] }
export interface PlacementItemReview { id: number; reviewer_user_id: number; stage: "pre_pilot" | "post_pilot"; round: number; checklist: Record<string, string>; decision: string; note: string | null; reviewed_at: string }
export interface PlacementPilotReport { pilot_run: PlacementPilotRun & { language_id: number; language: PlacementTest["language"] }; population: { assigned_students: number; completed_attempts: number; first_attempt_students: number; first_attempt_mean_percentage: number | null; retake_attempts: number; retake_mean_percentage: number | null; incomplete_attempts: number; completion_rate: number | null }; selection_rule: string; warnings: string[]; breakdowns: { language: PlacementTest["language"]; revision_id: number; skill: Record<string, PlacementPilotGroupSummary>; target_cefr: Record<string, PlacementPilotGroupSummary & { target_cefr_code: string | null; skill: string; task_type?: PlacementTaskType | null }>; shared_stimulus: (PlacementPilotGroupSummary & { stimulus: { id: number; title: string }; target_cefr_code: string | null; skill: string; task_type: PlacementTaskType | null })[]; task_type: Record<string, PlacementPilotGroupSummary & { task_type: PlacementTaskType | null; skill: string }> }; items: PlacementPilotItem[] }
export interface PlacementPilotGroupSummary { question_count: number; student_n_per_item: number; student_item_observations: number; mean_item_facility: number | null; mean_answered_item_facility?: number | null }
export interface PlacementPilotCoverage { cefr_codes: string[]; skills: PlacementSkill[]; rows: { language_id: number; revision_id: number; revision_status: string; cefr_code: string; skill: PlacementSkill; task_type?: PlacementTaskType | "unclassified"; question_count: number; draft_count: number; reviewed_count: number; piloted: boolean; has_completed_pilot_data?: boolean; completed_student_count?: number; evidence_status?: "no_completed_attempts" | "descriptive_only"; retained_count: number }[] }
async function request<T>(path: string, init?: RequestInit): Promise<T> { const response = await authFetch(path, init); const body = await response.json().catch(() => ({})); if (!response.ok) { const validation = Object.values(body.errors ?? {}).flat().filter((message): message is string => typeof message === "string"); throw new Error(validation.length ? validation.join("\n") : body.message ?? "Placement request failed."); } return (body.data ?? body) as T; }
const base = (center: string) => `/api/centers/${encodeURIComponent(center)}/admin/placement-tests`;
const json = (method: string, data: unknown) => ({ method, body: JSON.stringify(data) });
export const listPlacementTests = (center: string) => request<PlacementTest[]>(base(center));
export const getPlacementTest = (center: string, id: number) => request<PlacementTest>(`${base(center)}/${id}`);
export const createPlacementTest = (center: string, data: unknown) => request<PlacementTest>(base(center), json("POST", data));
export const updatePlacementTest = (center: string, id: number, data: unknown) => request<PlacementTest>(`${base(center)}/${id}`, json("PUT", data));
export const publishPlacementTest = (center: string, id: number) => request<PlacementTest>(`${base(center)}/${id}/publish`, json("POST", {}));
export const getPlacementResults = (center: string, id: number) => request<PlacementResult[]>(`${base(center)}/${id}/results`);
export const reviewPlacementResult = (center: string, testId: number, resultId: number, data: { confirmed_cefr_level_template_id: number; confirmed_center_level_id?: number | null; review_note?: string }) => request<PlacementResult>(`${base(center)}/${testId}/results/${resultId}/review`, json("POST", data));
export const getPlacementLevelTemplates = (center: string) => request<{ id: number; code: string; name: string }[]>(`${base(center)}/level-templates`);
export const approvePlacementRevision = (center: string, testId: number, revisionId: number) => request<{ id: number; version_number: number; approved_at: string; approved_by_user_id: number }>(`${base(center)}/${testId}/revisions/${revisionId}/approve`, json("POST", {}));
export const listPlacementPilotRuns = (center: string, testId: number) => request<PlacementPilotRun[]>(`${base(center)}/${testId}/pilot-runs`);
export const createPlacementPilotRun = (center: string, testId: number, data: { revision_id: number; name: string; purpose: string; target_population_notes?: string }) => request<PlacementPilotRun>(`${base(center)}/${testId}/pilot-runs`, json("POST", data));
export const updatePlacementPilotRun = (center: string, runId: number, status: "open" | "closed") => request<PlacementPilotRun>(`/api/centers/${encodeURIComponent(center)}/admin/placement-pilots/${runId}`, json("PATCH", { status }));
export const linkPlacementPilotAssignments = (center: string, runId: number, assignment_ids: number[]) => request<{ linked_count: number }>(`/api/centers/${encodeURIComponent(center)}/admin/placement-pilots/${runId}/assignments`, json("POST", { assignment_ids }));
export const getPlacementPilotReport = (center: string, runId: number) => request<PlacementPilotReport>(`/api/centers/${encodeURIComponent(center)}/admin/placement-pilots/${runId}`);
export const getPlacementPilotCoverage = (center: string) => request<PlacementPilotCoverage>(`/api/centers/${encodeURIComponent(center)}/admin/placement-pilot-coverage`);
export const createPlacementItemReview = (center: string, testId: number, revisionId: number, data: { question_id: number; stage: "pre_pilot" | "post_pilot"; round: number; decision: string; note: string; checklist: Record<string, string> }) => request<PlacementItemReview>(`${base(center)}/${testId}/revisions/${revisionId}/item-reviews`, json("POST", data));
export const listPlacementStimuli = (center: string, testId: number) => request<PlacementStimulus[]>(`${base(center)}/${testId}/stimuli`);
export const createPlacementStimulus = (center: string, testId: number, data: Omit<PlacementStimulus, "id" | "media_asset">) => request<PlacementStimulus>(`${base(center)}/${testId}/stimuli`, json("POST", data));
export const updatePlacementStimulus = (center: string, testId: number, stimulusId: number, data: Omit<PlacementStimulus, "id" | "media_asset">) => request<PlacementStimulus>(`${base(center)}/${testId}/stimuli/${stimulusId}`, json("PUT", data));
export async function uploadPlacementAudio(center: string, testId: number, stimulusId: number, file: File): Promise<PlacementStimulus> {
  const form = new FormData(); form.append("file", file);
  const response = await authFetch(`${base(center)}/${testId}/stimuli/${stimulusId}/audio`, { method: "POST", body: form });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(Object.values(body.errors ?? {}).flat().filter((message): message is string => typeof message === "string").join("\n") || body.message || "Audio upload failed.");
  return body.data as PlacementStimulus;
}
export const getPlacementAudioPreview = (center: string, testId: number, stimulusId: number) => request<{ url: string; expires_at: string }>(`${base(center)}/${testId}/stimuli/${stimulusId}/preview`);
export const assignPlacementTest = (center: string, testId: number, student_profile_id: number, policy: PlacementAccessPolicy) =>
  request<PlacementAssignment>(`${base(center)}/${testId}/assignments`, json("POST", { student_profile_id, ...policy }));
export const listPlacementAssignments = (center: string, testId: number) => request<PlacementAssignment[]>(`${base(center)}/${testId}/assignments`);

export async function getPlacementAssignmentManagement(center: string, testId: number): Promise<PlacementAssignmentManagement> {
  const response = await authFetch(`${base(center)}/${testId}/assignments`, { cache: "no-store" });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) {
    const validation = Object.values(body.errors ?? {}).flat().filter((message): message is string => typeof message === "string");
    throw new Error(validation.length ? validation.join("\\n") : body.message ?? "Could not load student access records.");
  }
  if (!Array.isArray(body.data) || !body.meta?.test_policy) {
    throw new Error("The student access response is missing its assignment policy.");
  }
  return {
    assignments: body.data as PlacementAssignment[],
    policy: body.meta.test_policy as PlacementAssignmentPolicy,
    centerTimezone: String(body.meta.center_timezone ?? body.meta.test_policy.timezone ?? "UTC"),
  };
}

export async function assignPlacementTestToStudents(
  center: string,
  testId: number,
  studentProfileIds: number[],
  policy: PlacementAccessPolicy,
) {
  return request<{ assignments: PlacementAssignment[]; created_count: number; already_assigned_count: number }>(
    `${base(center)}/${testId}/assignments/bulk`,
    json("POST", { student_profile_ids: studentProfileIds, ...policy }),
  );
}

export const updatePlacementAssignmentAccess = (
  center: string,
  testId: number,
  assignmentId: number,
  policy: PlacementAccessPolicy,
) => request<PlacementAssignment>(
  `${base(center)}/${testId}/assignments/${assignmentId}`,
  json("PATCH", policy),
);

export const revokePlacementAssignmentAccess = (center: string, testId: number, assignmentId: number) =>
  request<PlacementAssignment>(
    `${base(center)}/${testId}/assignments/${assignmentId}/revoke`,
    json("POST", {}),
  );
export const listStudentPlacementAssignments = (center: string) => request<PlacementAssignment[]>(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments`);
export async function getStudentPlacementAssignment(center: string, assignment: number) {
  const response = await authFetch(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments/${assignment}`);
  const body = await response.json();
  if (!response.ok) throw new Error(body.message ?? "Could not load placement test.");
  return body as {
    data: PlacementAssignment;
    test: PlacementTest;
    active_attempt: { id: number; started_at: string; deadline_at: string | null } | null;
    latest_result: PlacementStudentResultSummary | null;
  };
}
export const startPlacementAttempt = (center: string, assignment: number) => request<ExerciseAttemptData>(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments/${assignment}/attempts`, json("POST", {}));
export const getPlacementAttempt = (center: string, assignment: number, attempt: number) => request<ExerciseAttemptData>(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments/${assignment}/attempts/${attempt}`);
export const getPlacementAudioAccess = (route: string) => request<{ url: string; mime_type: string; expires_at: string }>(route);
export const savePlacementAnswers = (center: string, assignment: number, attempt: number, answers: SaveAttemptAnswerPayload[]) => request<ExerciseAttemptData>(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments/${assignment}/attempts/${attempt}`, { ...json("PATCH", { answers }) });
export async function submitPlacementAttempt(center: string, assignment: number, attempt: number, answers: SaveAttemptAnswerPayload[]) { const response = await authFetch(`/api/centers/${encodeURIComponent(center)}/placement-tests/assignments/${assignment}/attempts/${attempt}/submit`, json("POST", { answers })); const body = await response.json(); if (!response.ok) throw new Error(body.message ?? "Could not submit placement test."); return body as { data: { review_status: string; submitted_at: string | null; confirmed_level: PlacementResult["confirmed_level"] }; attempt: ExerciseAttemptData }; }
