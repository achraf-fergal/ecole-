import { authFetch } from "@/lib/auth";
import type { QuestionType } from "@/lib/learning";

export type BankSkill = "grammar" | "vocabulary" | "reading" | "listening";
export type BankTaskType =
  | "selected_response" | "true_false" | "gap_fill" | "open_gap_fill"
  | "word_in_context" | "collocation_choice" | "read_and_select" | "listen_and_select"
  | "extended_reading" | "short_listening" | "extended_listening"
  | "short_answer" | "other";

export interface PlacementItemBankReview {
  id: number;
  reviewer_user_id: number;
  reviewer_name: string | null;
  round: number;
  checklist: Record<string, "satisfied" | "needs_attention" | "not_applicable">;
  decision: "approve" | "needs_revision" | "reject";
  note: string;
  reviewed_at: string;
}

export interface PlacementItemBankRevision {
  id: number;
  version_number: number;
  status: "draft" | "approved" | "superseded" | "retired";
  assessment_skill: BankSkill;
  target_cefr_level_template_id: number;
  target_cefr_level: { id: number; code: string; name: string } | null;
  question_type: QuestionType;
  task_type: BankTaskType;
  learning_objective: string;
  cefr_descriptor: string;
  content: {
    title: string;
    prompt: string;
    explanation: string | null;
    answer_config: Record<string, unknown> | null;
    points: number;
    options: { option_text: string; is_correct: boolean; sort_order: number }[];
    source_title: string;
    source_url: string | null;
    attribution: string;
    content_license: string;
    accessibility_notes: string | null;
    stimulus: {
      kind: "reading_passage" | "listening_audio";
      title: string;
      reading_content: { blocks: ({ type: "paragraph" | "heading"; text: string } | { type: "list"; items: string[] })[] } | null;
      transcript: string | null;
      source_url: string | null;
      attribution: string;
      content_license: string;
      audio_asset: { available: boolean; original_filename: string; mime_type: string | null; size_bytes: number | null } | null;
    } | null;
  };
  created_by_user_id: number;
  approved_at: string | null;
  usage_count: number;
  reviews: PlacementItemBankReview[];
}

export interface PlacementItemBankPage {
  items: PlacementItemBankEntry[];
  meta: { current_page: number; last_page: number; per_page: number; total: number; from: number | null; to: number | null };
}

export interface PlacementItemBankEntry {
  id: number;
  title: string;
  status: "active" | "retired";
  language_id: number;
  language: { id: number; code: string; name: string } | null;
  created_by_user_id: number;
  latest_revision: PlacementItemBankRevision | null;
  latest_approved_revision: PlacementItemBankRevision | null;
  revisions?: PlacementItemBankRevision[];
}

export interface PlacementItemBankPayload {
  title: string;
  language_id: number;
  assessment_skill: BankSkill;
  target_cefr_level_template_id: number;
  question_type: QuestionType;
  task_type: BankTaskType;
  learning_objective: string;
  cefr_descriptor: string;
  prompt: string;
  explanation?: string | null;
  answer_config?: Record<string, unknown> | null;
  points: number;
  options?: { option_text: string; is_correct: boolean; sort_order: number }[];
  stimulus?: {
    kind: "reading_passage" | "listening_audio";
    title: string;
    reading_content?: { blocks: ({ type: "paragraph" | "heading"; text: string } | { type: "list"; items: string[] })[] } | null;
    transcript?: string | null;
    source_url?: string | null;
    attribution: string;
    content_license: string;
  } | null;
  source_title: string;
  source_url?: string | null;
  attribution: string;
  content_license: string;
  accessibility_notes?: string | null;
}

function base(center: string): string {
  return "/api/centers/" + encodeURIComponent(center) + "/admin/placement-item-bank";
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await authFetch(path, init);
  const body = await response.json().catch(() => ({}));
  if (!response.ok) {
    const errors = Object.values(body.errors ?? {}).flat().filter((item): item is string => typeof item === "string");
    throw new Error(errors.length ? errors.join("\n") : body.message ?? "Placement item bank request failed.");
  }
  return (body.data ?? body) as T;
}

const json = (method: string, data: unknown): RequestInit => ({
  method,
  body: JSON.stringify(data),
});

export function listPlacementItemBank(
  center: string,
  filters: { q?: string; language_id?: number; skill?: BankSkill | ""; cefr_code?: string; question_type?: QuestionType | ""; task_type?: BankTaskType | ""; status?: "active" | "retired" | "all"; page?: number; per_page?: number } = {}
): Promise<PlacementItemBankPage> {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== undefined && value !== "") params.set(key, String(value));
  });
  const query = params.toString();
  return request<PlacementItemBankPage>(base(center) + (query ? "?" + query : ""));
}

export function getPlacementItemBankEntry(center: string, entryId: number): Promise<PlacementItemBankEntry> {
  return request<PlacementItemBankEntry>(base(center) + "/" + entryId);
}

export function createPlacementItemBankEntry(center: string, data: PlacementItemBankPayload): Promise<PlacementItemBankEntry> {
  return request<PlacementItemBankEntry>(base(center), json("POST", data));
}

export function createPlacementItemBankRevision(center: string, entryId: number, data: PlacementItemBankPayload): Promise<PlacementItemBankEntry> {
  return request<PlacementItemBankEntry>(base(center) + "/" + entryId, json("PUT", data));
}

export function reviewPlacementItemBankRevision(
  center: string,
  entryId: number,
  revisionId: number,
  data: { decision: "approve" | "needs_revision" | "reject"; note: string; checklist: Record<string, string> }
): Promise<PlacementItemBankReview> {
  return request<PlacementItemBankReview>(base(center) + "/" + entryId + "/revisions/" + revisionId + "/reviews", json("POST", data));
}

export function publishPlacementItemBankRevision(center: string, entryId: number, revisionId: number): Promise<PlacementItemBankRevision> {
  return request<PlacementItemBankRevision>(base(center) + "/" + entryId + "/revisions/" + revisionId + "/publish", json("POST", {}));
}

export function retirePlacementItemBankEntry(center: string, entryId: number): Promise<PlacementItemBankEntry> {
  return request<PlacementItemBankEntry>(base(center) + "/" + entryId + "/retire", json("POST", {}));
}

export async function uploadPlacementItemBankAudio(center: string, entryId: number, revisionId: number, file: File): Promise<PlacementItemBankRevision> {
  const form = new FormData();
  form.append("audio", file);
  return request<PlacementItemBankRevision>(base(center) + "/" + entryId + "/revisions/" + revisionId + "/audio", { method: "POST", body: form });
}

export function getPlacementItemBankAudioPreview(center: string, entryId: number, revisionId: number): Promise<{ url: string; expires_at: string; mime_type: string }> {
  return request<{ url: string; expires_at: string; mime_type: string }>(base(center) + "/" + entryId + "/revisions/" + revisionId + "/audio-preview");
}

export function importPlacementItemBankRevisions(
  center: string,
  placementTestId: number,
  revisionIds: number[]
): Promise<{ imported_count: number; question_ids: number[]; draft_revision_id: number }> {
  return request<{ imported_count: number; question_ids: number[]; draft_revision_id: number }>("/api/centers/" + encodeURIComponent(center) + "/admin/placement-tests/" + placementTestId + "/item-bank-imports", json("POST", { revision_ids: revisionIds }));
}
