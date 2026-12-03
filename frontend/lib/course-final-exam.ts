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
  questions: CourseFinalExamQuestion[];
}

export interface CourseCertificateSettings {
  certificate_enabled: boolean;
  certificate_title: string | null;
  certificate_statement: string | null;
  certificate_signatory_name: string | null;
  certificate_signatory_title: string | null;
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

export async function getCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExam | null> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam`), "Could not load course final exam.");
}

export async function saveCourseFinalExam(center: string, course: string, role: "admin" | "teacher", payload: Pick<CourseFinalExam, "enabled" | "title" | "instructions" | "passing_score" | "max_attempts" | "result_settings" | "questions">): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam`, { method: "PUT", body: JSON.stringify(payload) }), "Could not save course final exam.");
}

export async function publishCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam/publish`, { method: "POST" }), "Could not publish course final exam.");
}

export async function unpublishCourseFinalExam(center: string, course: string, role: "admin" | "teacher"): Promise<CourseFinalExam> {
  return unwrap(await authFetch(`${base(center, course, role)}/final-exam/unpublish`, { method: "POST" }), "Could not unpublish course final exam.");
}

export async function getCourseCertificateSettings(center: string, course: string, role: "admin" | "teacher"): Promise<CourseCertificateSettings> {
  return unwrap(await authFetch(`${base(center, course, role)}/certificate-settings`), "Could not load certificate settings.");
}

export async function saveCourseCertificateSettings(center: string, course: string, role: "admin" | "teacher", payload: CourseCertificateSettings): Promise<CourseCertificateSettings> {
  return unwrap(await authFetch(`${base(center, course, role)}/certificate-settings`, { method: "PUT", body: JSON.stringify(payload) }), "Could not save certificate settings.");
}
