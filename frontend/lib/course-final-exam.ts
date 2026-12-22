import { authFetch } from "@/lib/auth";
import type { ExerciseAnswerConfigPayload, ExerciseResultSettingsPayload } from "@/lib/admin-learning";

export interface CourseFinalExamQuestion {
  id?: number;
  prompt: string;
  question_type: "single_choice" | "true_false" | "multiple_select" | "short_answer" | "fill_in_the_blanks";
  answer_config: ExerciseAnswerConfigPayload | null;
  explanation: string | null;
  points: number;
  sort_order: number;
  options: Array<{ id?: number; option_text: string; is_correct: boolean; sort_order: number }>;
}

export interface CourseFinalExam {
  id: number;
  status: "draft" | "published" | "archived";
  enabled: boolean;
  title: string;
  instructions: string | null;
  passing_score: number;
  max_attempts: number | null;
  total_points: number;
  result_settings: ExerciseResultSettingsPayload;
  published_at: string | null;
  draft_version: number | null;
  published_version: number | null;
  has_draft: boolean;
  course_title: string | null;
  center_name: string | null;
  center_logo_url: string | null;
  questions: CourseFinalExamQuestion[];
}

export interface CourseFinalExamWorkspaceData {
  exam: CourseFinalExam | null;
  course: {
    title: string;
    center_name: string;
    center_logo_url: string | null;
    final_exam_policy?: "none" | "optional" | "required";
  };
}

export interface CourseCertificateSettings {
  certificate_enabled: boolean;
  certificate_title: string | null;
  certificate_statement: string | null;
  certificate_signatory_name: string | null;
  certificate_signatory_title: string | null;
  final_exam_policy?: "none" | "optional" | "required";
}

export interface ManagedCourseCertificate {
  id: number;
  certificate_number: string;
  student_name: string;
  course_title: string;
  issued_at: string;
  exam_revision: number | null;
  supersedes: { id: number; certificate_number: string } | null;
  superseded_by: { id: number; certificate_number: string } | null;
  status: "issued" | "revoked";
  revoked_at: string | null;
  download_url: string | null;
}

export interface ManagedCourseCertificatesPage {
  data: ManagedCourseCertificate[];
  meta: { current_page: number; last_page: number; total: number };
}

async function unwrap<T>(response: Response, fallback: string): Promise<T> {
  const payload = await response.json().catch(() => ({})) as { data?: T; message?: string };
  if (!response.ok) throw new Error(payload.message || fallback);
  return payload.data as T;
}

function base(center: string, course: string, role: "admin" | "teacher"): string {
  const prefix = role === "admin" ? "admin" : "teacher";
  const middle = role === "admin" ? "/courses" : "/courses";
  return `/api/centers/${encodeURIComponent(center)}/${prefix}${middle}/${encodeURIComponent(course)}`;
}

export async function getCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExamWorkspaceData> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam`), "Could not load course final exam.");
}

export async function saveCourseFinalExam(center: string, course: string, role: "admin" | "teacher", payload: Pick<CourseFinalExam, "enabled" | "title" | "instructions" | "passing_score" | "max_attempts" | "result_settings" | "questions">): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam`, { method: "PUT", body: JSON.stringify(payload) }), "Could not save course final exam.");
}

export async function setCourseFinalExamAvailability(center: string, course: string, role: "admin" | "teacher", enabled: boolean): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam/availability`, { method: "PATCH", body: JSON.stringify({ enabled }) }), "Could not update exam availability.");
}

export async function getCourseCertificates(center: string, course: string, page = 1): Promise<ManagedCourseCertificatesPage> {
  const response = await authFetch(`${base(center, course, "admin")}/certificates?page=${page}`);
  const payload = await response.json().catch(() => ({})) as { data?: ManagedCourseCertificate[]; meta?: ManagedCourseCertificatesPage["meta"]; message?: string };
  if (!response.ok) throw new Error(payload.message || "Could not load course certificates.");
  return { data: payload.data ?? [], meta: payload.meta ?? { current_page: 1, last_page: 1, total: 0 } };
}

export async function revokeCourseCertificate(center: string, course: string, certificateId: number, reason: string): Promise<void> {
  await unwrap(await authFetch(`${base(center, course, "admin")}/certificates/${certificateId}/revoke`, { method: "PATCH", body: JSON.stringify({ reason }) }), "Could not revoke this certificate.");
}

export async function publishCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam/publish`, { method: "POST" }), "Could not publish course final exam.");
}

export async function unpublishCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam/unpublish`, { method: "POST" }), "Could not unpublish course final exam.");
}

export async function getCourseCertificateSettings(center: string, course: string): Promise<CourseCertificateSettings> {
  return unwrap(await authFetch(`${base(center, course, "admin")}/certificate-settings`), "Could not load certificate settings.");
}

export async function saveCourseCertificateSettings(center: string, course: string, payload: CourseCertificateSettings): Promise<CourseCertificateSettings> {
  return unwrap(await authFetch(`${base(center, course, "admin")}/certificate-settings`, { method: "PUT", body: JSON.stringify(payload) }), "Could not save certificate settings.");
}

export async function downloadCourseCertificate(url: string, filename: string): Promise<void> {
  const response = await authFetch(url, { method: "GET" });
  if (!response.ok) throw new Error("Could not download this certificate.");
  const blob = await response.blob();
  const objectUrl = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = objectUrl;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(objectUrl);
}
