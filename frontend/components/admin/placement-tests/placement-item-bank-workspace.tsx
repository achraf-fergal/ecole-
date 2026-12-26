"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetCenterAdminCourses } from "@/lib/admin";
import { getPlacementLevelTemplates, listPlacementTests, type PlacementTest } from "@/lib/placement-tests";
import type { QuestionType } from "@/lib/learning";
import { placementResponsesForTask, placementTasksForSkill, placementTaskMetadata } from "@/lib/placement-assessment-taxonomy";
import {
  createPlacementItemBankEntry,
  createPlacementItemBankRevision,
  getPlacementItemBankAudioPreview,
  getPlacementItemBankEntry,
  importPlacementItemBankRevisions,
  listPlacementItemBank,
  publishPlacementItemBankRevision,
  retirePlacementItemBankEntry,
  reviewPlacementItemBankRevision,
  uploadPlacementItemBankAudio,
  type BankSkill,
  type BankTaskType,
  type PlacementItemBankEntry,
  type PlacementItemBankPayload,
  type PlacementItemBankRevision,
} from "@/lib/placement-item-bank";
import {
  buildPlacementItemBankAnswerConfig,
  getPlacementItemBankBlankIds,
  hasPlacementItemBankResponseData,
  hasPlacementItemBankStimulusData,
  getPlacementItemBankBlankPoints,
  readPlacementItemBankAnswerDraft,
} from "@/lib/placement-item-bank-answer-authoring.mjs";
import {
  buildPlacementItemBankReadingContent,
  createPlacementItemBankReadingBlock,
  readPlacementItemBankReadingBlocks,
} from "@/lib/placement-item-bank-reading-authoring.mjs";

const skills: BankSkill[] = ["grammar", "vocabulary", "reading", "listening"];
const skillLabels: Record<BankSkill, string> = { grammar: "Grammar", vocabulary: "Vocabulary", reading: "Reading", listening: "Listening" };
const questionTypes: { value: QuestionType; label: string }[] = [
  { value: "single_choice", label: "Single choice" },
  { value: "true_false", label: "True / False" },
  { value: "multiple_select", label: "Multiple select" },
  { value: "short_answer", label: "Short answer" },
  { value: "fill_in_the_blanks", label: "Fill in the blanks" },
];
const taskTypes: { value: BankTaskType; label: string }[] = (Object.keys(placementTaskMetadata) as BankTaskType[]).map(value => ({
  value,
  label: placementTaskMetadata[value].label,
}));
const checklistLabels: [string, string][] = [
  ["content_accuracy", "Content accuracy"],
  ["cefr_alignment", "CEFR alignment"],
  ["task_validity", "Task validity"],
  ["answer_key", "Answer key"],
  ["distractors", "Distractors"],
  ["language_quality", "Language quality"],
  ["fairness_accessibility", "Fairness and accessibility"],
  ["source_rights", "Source rights and licensing"],
];

type BankReadingBlockDraft =
  | { client_id: string; type: "heading" | "paragraph"; text: string }
  | { client_id: string; type: "list"; items_text: string };

type BankForm = {
  title: string;
  language_id: string;
  assessment_skill: BankSkill;
  stimulus_skill: BankSkill | null;
  target_cefr_level_template_id: string;
  question_type: QuestionType;
  task_type: BankTaskType;
  learning_objective: string;
  cefr_descriptor: string;
  prompt: string;
  explanation: string;
  points: string;
  options_text: string;
  correct_indexes: string;
  short_answer_answers_text: string;
  short_answer_normalization: { case_sensitive: boolean; trim_whitespace: boolean; collapse_internal_whitespace: boolean; punctuation_sensitive: boolean; diacritic_sensitive: boolean };
  blank_answers_by_id: Record<string, string>;
  blank_points_by_id: Record<string, string>;
  blank_normalization_by_id: Record<string, { case_sensitive: boolean; trim_whitespace: boolean; collapse_internal_whitespace: boolean; punctuation_sensitive: boolean; diacritic_sensitive: boolean }>;
  stimulus_title: string;
  reading_blocks: BankReadingBlockDraft[];
  listening_transcript: string;
  source_title: string;
  source_url: string;
  attribution: string;
  content_license: string;
  accessibility_notes: string;
};

const emptyForm = (languageId = "", levelId = ""): BankForm => ({
  title: "", language_id: languageId, assessment_skill: "grammar", stimulus_skill: null,
  target_cefr_level_template_id: levelId, question_type: "single_choice",
  task_type: "selected_response", learning_objective: "", cefr_descriptor: "",
  prompt: "", explanation: "", points: "1",
  options_text: "Option A\nOption B", correct_indexes: "0",
  short_answer_answers_text: "",
  short_answer_normalization: { case_sensitive: false, trim_whitespace: true, collapse_internal_whitespace: true, punctuation_sensitive: true, diacritic_sensitive: true },
  blank_answers_by_id: {}, blank_points_by_id: {}, blank_normalization_by_id: {},
  stimulus_title: "", reading_blocks: [], listening_transcript: "",
  source_title: "", source_url: "",
  attribution: "",
  content_license: "",
  accessibility_notes: "",
});

function lines(value: string): string[] {
  return value.split(/\r?\n/).map(item => item.trim()).filter(Boolean);
}

function toPayload(form: BankForm): PlacementItemBankPayload {
  const options = form.question_type === "true_false"
    ? ["True", "False"].map((option_text, sort_order) => ({ option_text, sort_order, is_correct: form.correct_indexes.split(",").map(v => Number(v.trim())).includes(sort_order) }))
    : form.question_type === "short_answer" || form.question_type === "fill_in_the_blanks"
      ? []
      : lines(form.options_text).map((option_text, sort_order) => ({
          option_text, sort_order,
          is_correct: form.correct_indexes.split(",").map(v => Number(v.trim())).includes(sort_order),
        }));
  const answerConfig = buildPlacementItemBankAnswerConfig(form.question_type, form.prompt, form);
  const points = form.question_type === "fill_in_the_blanks"
    ? getPlacementItemBankBlankPoints(form.prompt, form)
    : Number(form.points);
  let stimulus: PlacementItemBankPayload["stimulus"] = null;
  if (form.assessment_skill === "reading") {
    stimulus = {
      kind: "reading_passage",
      title: form.stimulus_title,
      reading_content: buildPlacementItemBankReadingContent(form.reading_blocks),
      attribution: form.attribution,
      content_license: form.content_license,
      source_url: form.source_url || null,
    };
  } else if (form.assessment_skill === "listening") {
    stimulus = {
      kind: "listening_audio",
      title: form.stimulus_title,
      transcript: form.listening_transcript || null,
      attribution: form.attribution,
      content_license: form.content_license,
      source_url: form.source_url || null,
    };
  }

  return {
    title: form.title.trim(),
    language_id: Number(form.language_id),
    assessment_skill: form.assessment_skill,
    target_cefr_level_template_id: Number(form.target_cefr_level_template_id),
    question_type: form.question_type,
    task_type: form.task_type,
    learning_objective: form.learning_objective.trim(),
    cefr_descriptor: form.cefr_descriptor.trim(),
    prompt: form.prompt.trim(),
    explanation: form.explanation.trim() || null,
    answer_config: answerConfig,
    points,
    options,
    stimulus,
    source_title: form.source_title.trim(),
    source_url: form.source_url.trim() || null,
    attribution: form.attribution.trim(),
    content_license: form.content_license.trim(),
    accessibility_notes: form.accessibility_notes.trim() || null,
  };
}

function formFromEntry(entry: PlacementItemBankEntry): BankForm {
  const revision = entry.latest_revision;
  const content = revision?.content;
  const stimulus = content?.stimulus;
  const options = content?.options ?? [];
  return {
    ...emptyForm(String(entry.language_id), String(revision?.target_cefr_level_template_id ?? "")),
    title: entry.title,
    assessment_skill: revision?.assessment_skill ?? "grammar",
    stimulus_skill: stimulus ? (revision?.assessment_skill ?? null) : null,
    question_type: revision?.question_type ?? "single_choice",
    task_type: revision?.task_type ?? "selected_response",
    learning_objective: revision?.learning_objective ?? "",
    cefr_descriptor: revision?.cefr_descriptor ?? "",
    prompt: content?.prompt ?? "",
    explanation: content?.explanation ?? "",
    points: String(content?.points ?? 1),
    options_text: options.map(option => option.option_text).join("\n"),
    correct_indexes: options.map((option, index) => option.is_correct ? String(index) : "").filter(Boolean).join(","),
    ...readPlacementItemBankAnswerDraft(revision?.question_type ?? "single_choice", content?.answer_config ?? null),
    stimulus_title: stimulus?.title ?? "",
    reading_blocks: readPlacementItemBankReadingBlocks(stimulus?.reading_content),
    listening_transcript: stimulus?.transcript ?? "",
    source_title: content?.source_title ?? "",
    source_url: content?.source_url ?? stimulus?.source_url ?? "",
    attribution: content?.attribution ?? stimulus?.attribution ?? "",
    content_license: content?.content_license ?? stimulus?.content_license ?? "",
    accessibility_notes: content?.accessibility_notes ?? "",
  };
}


type AnswerNormalization = BankForm["short_answer_normalization"];
const normalizationOptions: { key: keyof AnswerNormalization; label: string; description: string }[] = [
  { key: "case_sensitive", label: "Case sensitive", description: "Uppercase and lowercase letters must match." },
  { key: "trim_whitespace", label: "Trim outer spaces", description: "Ignore spaces at the beginning and end." },
  { key: "collapse_internal_whitespace", label: "Collapse repeated spaces", description: "Treat repeated spaces and tabs as one." },
  { key: "punctuation_sensitive", label: "Punctuation matters", description: "Require punctuation to match." },
  { key: "diacritic_sensitive", label: "Accents matter", description: "Require accented characters to match." },
];

function AnswerNormalizationEditor({ value, onChange }: {
  value: AnswerNormalization;
  onChange: (key: keyof AnswerNormalization, next: boolean) => void;
}) {
  return <fieldset className="space-y-2 border-t border-slate-200 pt-3">
    <legend className="text-xs font-bold text-slate-700">Answer matching rules</legend>
    <div className="grid gap-2 sm:grid-cols-2">
      {normalizationOptions.map(option => <label key={option.key} className="flex items-start gap-2 rounded-lg border border-slate-200 bg-white p-2 text-[11px] text-slate-700">
        <input type="checkbox" checked={value[option.key]} onChange={event => onChange(option.key, event.target.checked)} className="mt-0.5" />
        <span><span className="block font-semibold text-slate-800">{option.label}</span><span className="block text-[10px] text-slate-500">{option.description}</span></span>
      </label>)}
    </div>
  </fieldset>;
}

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : "The request failed.";
}

export default function PlacementItemBankWorkspace({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [items, setItems] = useState<PlacementItemBankEntry[]>([]);
  const [bankPage, setBankPage] = useState(1);
  const [bankMeta, setBankMeta] = useState<{ current_page: number; last_page: number; per_page: number; total: number; from: number | null; to: number | null }>({ current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null });
  const [selected, setSelected] = useState<PlacementItemBankEntry | null>(null);
  const [tests, setTests] = useState<PlacementTest[]>([]);
  const [languages, setLanguages] = useState<{ id: number; name: string; code: string }[]>([]);
  const [levels, setLevels] = useState<{ id: number; name: string; code: string }[]>([]);
  const [form, setForm] = useState<BankForm>(() => emptyForm());
  const [audioFile, setAudioFile] = useState<File | null>(null);
  const [editingEntryId, setEditingEntryId] = useState<number | null>(null);
  const [selectedImports, setSelectedImports] = useState<number[]>([]);
  const [targetTestId, setTargetTestId] = useState("");
  const [filterQuery, setFilterQuery] = useState("");
  const [debouncedFilterQuery, setDebouncedFilterQuery] = useState("");
  const [filterLanguage, setFilterLanguage] = useState("");
  const [filterSkill, setFilterSkill] = useState<BankSkill | "">("");
  const [filterCefr, setFilterCefr] = useState("");
  const [filterQuestionType, setFilterQuestionType] = useState<QuestionType | "">("");
  const [filterTaskType, setFilterTaskType] = useState<BankTaskType | "">("");
  const [filterStatus, setFilterStatus] = useState<"active" | "retired" | "all">("active");
  const [reviewDecision, setReviewDecision] = useState<"approve" | "needs_revision" | "reject">("approve");
  const [reviewNote, setReviewNote] = useState("");
  const [reviewChecklist, setReviewChecklist] = useState<Record<string, string>>(() => Object.fromEntries(checklistLabels.map(([key]) => [key, "needs_attention"])));
  const [audioPreviewUrl, setAudioPreviewUrl] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  useEffect(() => {
    const timeout = window.setTimeout(() => setDebouncedFilterQuery(filterQuery.trim()), 350);
    return () => window.clearTimeout(timeout);
  }, [filterQuery]);

  const center = user ? resolveActiveCenter(user, centerSlug) : null;
  const allowed = Boolean(user && center && hasCenterRole(center, "center_admin"));
  const canReview = Boolean(user && center && hasCenterRole(center, "assessment_reviewer"));

  const loadItems = useCallback(async () => {
    const list = await listPlacementItemBank(centerSlug, {
      q: debouncedFilterQuery, language_id: filterLanguage ? Number(filterLanguage) : undefined, skill: filterSkill, cefr_code: filterCefr, question_type: filterQuestionType, task_type: filterTaskType, status: filterStatus, page: bankPage, per_page: 25,
    });
    setItems(list.items);
    setBankMeta(list.meta);
    // Reloading a filtered/paginated list must not replace the detail currently being authored.
    // Keep selection independent from list filters; explicit select/save/review actions own detail state.
  }, [centerSlug, debouncedFilterQuery, filterLanguage, filterSkill, filterCefr, filterQuestionType, filterTaskType, filterStatus, bankPage]);

  useEffect(() => {
    apiGetMe().then(setUser).catch(error => setError(errorMessage(error)));
  }, []);

  useEffect(() => {
    if (!user || !allowed) return;
    let active = true;
    Promise.all([
      apiGetCenterAdminCourses(centerSlug, { perPage: 100 }),
      getPlacementLevelTemplates(centerSlug),
      listPlacementTests(centerSlug),
      listPlacementItemBank(centerSlug, { status: filterStatus, q: debouncedFilterQuery, language_id: filterLanguage ? Number(filterLanguage) : undefined, skill: filterSkill, cefr_code: filterCefr, question_type: filterQuestionType, task_type: filterTaskType, page: bankPage, per_page: 25 }),
    ]).then(([options, templates, testList, bankItems]) => {
      if (!active) return;
      setLanguages(options.language_options);
      setLevels(templates);
      setTests(testList);
      setItems(bankItems.items);
      setBankMeta(bankItems.meta);
      setForm(current => current.language_id ? current : emptyForm(String(options.language_options[0]?.id ?? ""), String(templates[0]?.id ?? "")));
    }).catch(error => { if (active) setError(errorMessage(error)); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [user, allowed, centerSlug, filterStatus, debouncedFilterQuery, filterLanguage, filterSkill, filterCefr, filterQuestionType, filterTaskType, bankPage]);

  const selectedRevision: PlacementItemBankRevision | null = selected?.latest_revision ?? null;
  const approvals = useMemo(() => {
    const reviews = selectedRevision?.reviews ?? [];
    const latestByReviewer = new Map<number, typeof reviews[number]>();
    for (const review of reviews) {
      const current = latestByReviewer.get(review.reviewer_user_id);
      if (!current || review.round > current.round) latestByReviewer.set(review.reviewer_user_id, review);
    }
    return [...latestByReviewer.values()];
  }, [selectedRevision]);
  const reviewerCanAct = Boolean(canReview && user && selectedRevision
    && selectedRevision.status === "draft" && selectedRevision.created_by_user_id !== user.id);
  const canPreviewAudio = Boolean(allowed && user && selectedRevision
    && (selectedRevision.created_by_user_id === user.id || canReview));
  const canPublish = Boolean(selected && selectedRevision?.status === "draft"
    && approvals.filter(review => review.decision === "approve").length >= 2
    && approvals.every(review => review.decision === "approve"));

  function confirmResponseFormatChange(nextType: QuestionType): boolean {
    if (!hasPlacementItemBankResponseData(form.question_type, form.prompt, form, nextType)) return true;
    const currentLabel = questionTypes.find(type => type.value === form.question_type)?.label ?? form.question_type;
    const nextLabel = questionTypes.find(type => type.value === nextType)?.label ?? nextType;
    const reducesMultipleAnswers = form.question_type === "multiple_select" && nextType === "single_choice"
      && selectedCorrectOptionIndexes(form.correct_indexes).length > 1;
    const additionalNote = reducesMultipleAnswers
      ? " Only the first selected correct option will remain selected in Single choice."
      : "";
    return window.confirm(
      `Change response format from ${currentLabel} to ${nextLabel}? The next saved revision stores only the selected response format. The current answers and settings will not be available after you save and reopen this revision.${additionalNote} Continue?`
    );
  }

  function confirmSkillChange(nextSkill: BankSkill, nextTask: BankTaskType, nextType: QuestionType): boolean {
    const losesResponseData = hasPlacementItemBankResponseData(form.question_type, form.prompt, form, nextType);
    const losesStimulusData = hasPlacementItemBankStimulusData(form.assessment_skill, nextSkill, {
      ...form,
      has_local_audio_file: Boolean(audioFile),
      has_stored_audio: Boolean(selectedRevision?.content.stimulus?.audio_asset?.available),
    });
    if (!losesResponseData && !losesStimulusData) return true;

    const details: string[] = [];
    if (losesResponseData) {
      details.push(`The current ${questionTypes.find(type => type.value === form.question_type)?.label ?? form.question_type} answers/settings will not be included in the next saved revision because it uses ${questionTypes.find(type => type.value === nextType)?.label ?? nextType}.`);
    }
    if (losesStimulusData) {
      const stimulusLabel = form.stimulus_skill === "listening" || form.assessment_skill === "listening" ? "Listening audio/transcript" : "Reading passage";
      details.push(`The current ${stimulusLabel} will not be attached to the next ${skillLabels[nextSkill]} revision. It stays in this editor until you save or clear it, but it will not be available after saving and reopening the new revision.`);
    }
    const currentLabel = skillLabels[form.assessment_skill];
    return window.confirm(`Change skill from ${currentLabel} to ${skillLabels[nextSkill]}? ${details.join(" ")} Continue?`);
  }

  function updateForm<K extends keyof BankForm>(key: K, value: BankForm[K]) {
    setForm(current => ({
      ...current,
      [key]: value,
      ...((key === "stimulus_title" || key === "listening_transcript") && String(value ?? "").trim() && !current.stimulus_skill
        ? { stimulus_skill: current.assessment_skill }
        : {}),
    }));
  }

  function selectedCorrectOptionIndexes(value: string): number[] {
    return [...new Set(String(value ?? "").split(",").map(part => Number(part.trim())).filter(index => Number.isInteger(index) && index >= 0))].sort((a, b) => a - b);
  }

  function updateCorrectOption(index: number, checked: boolean) {
    setForm(current => {
      const selectedIndexes = selectedCorrectOptionIndexes(current.correct_indexes);
      const nextIndexes = current.question_type === "multiple_select"
        ? checked ? [...new Set([...selectedIndexes, index])] : selectedIndexes.filter(value => value !== index)
        : checked ? [index] : [];
      return { ...current, correct_indexes: nextIndexes.sort((a, b) => a - b).join(",") };
    });
  }

  function applyResponseFormatChange(nextType: QuestionType) {
    if (form.question_type === "true_false" && (nextType === "single_choice" || nextType === "multiple_select")) {
      updateForm("options_text", "True\nFalse");
    }
    if (form.question_type === "multiple_select" && nextType === "single_choice") {
      const firstCorrect = selectedCorrectOptionIndexes(form.correct_indexes)[0];
      updateForm("correct_indexes", firstCorrect === undefined ? "" : String(firstCorrect));
    }
    updateForm("question_type", nextType);
  }

  function addReadingBlock(type: "heading" | "paragraph" | "list") {
    const block = createPlacementItemBankReadingBlock(type);
    setForm(current => ({ ...current, stimulus_skill: current.stimulus_skill ?? current.assessment_skill, reading_blocks: [...current.reading_blocks, block] }));
  }

  function updateReadingBlock(clientId: string, value: string) {
    setForm(current => ({
      ...current,
      reading_blocks: current.reading_blocks.map(block => block.client_id !== clientId
        ? block
        : block.type === "list" ? { ...block, items_text: value } : { ...block, text: value }),
    }));
  }

  function moveReadingBlock(index: number, direction: -1 | 1) {
    setForm(current => {
      const target = index + direction;
      if (target < 0 || target >= current.reading_blocks.length) return current;
      const reading_blocks = [...current.reading_blocks];
      [reading_blocks[index], reading_blocks[target]] = [reading_blocks[target], reading_blocks[index]];
      return { ...current, reading_blocks };
    });
  }

  function removeReadingBlock(clientId: string) {
    setForm(current => ({
      ...current,
      reading_blocks: current.reading_blocks.filter(block => block.client_id !== clientId),
    }));
  }

  async function selectEntry(item: PlacementItemBankEntry) {
    setBusy(true); setError(""); setNotice(""); setAudioPreviewUrl("");
    try {
      const detail = await getPlacementItemBankEntry(centerSlug, item.id);
      setSelected(detail);
      setEditingEntryId(null);
    } catch (loadError) { setError(errorMessage(loadError)); }
    finally { setBusy(false); }
  }

  function beginEdit(entry: PlacementItemBankEntry) {
    setForm(formFromEntry(entry));
    setEditingEntryId(entry.id);
    setAudioFile(null);
    setNotice("Editing creates a new revision; approved versions remain unchanged.");
  }

  function beginCreate() {
    setSelected(null);
    setEditingEntryId(null);
    setAudioFile(null);
    setForm(emptyForm(String(languages[0]?.id ?? ""), String(levels[0]?.id ?? "")));
    setNotice("");
    setError("");
  }

  async function saveItem(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (["single_choice", "multiple_select", "true_false"].includes(form.question_type)) {
      const optionCount = form.question_type === "true_false" ? 2 : lines(form.options_text).length;
      const correctIndexes = selectedCorrectOptionIndexes(form.correct_indexes);
      if (correctIndexes.length === 0 || correctIndexes.some(index => index >= optionCount)) {
        setError("Select at least one correct response from the options below.");
        return;
      }
      if (form.question_type !== "multiple_select" && correctIndexes.length !== 1) {
        setError("Select exactly one correct response for this question type.");
        return;
      }
    }
    setBusy(true); setError(""); setNotice("");
    try {
      const payload = toPayload(form);
      const saved = editingEntryId
        ? await createPlacementItemBankRevision(centerSlug, editingEntryId, payload)
        : await createPlacementItemBankEntry(centerSlug, payload);
      let entry = saved;
      if (audioFile && saved.latest_revision && payload.assessment_skill === "listening") {
        const uploaded = await uploadPlacementItemBankAudio(centerSlug, saved.id, saved.latest_revision.id, audioFile);
        entry = await getPlacementItemBankEntry(centerSlug, saved.id);
        if (uploaded.status !== "draft") throw new Error("Audio upload did not update the draft revision.");
      } else {
        entry = await getPlacementItemBankEntry(centerSlug, saved.id);
      }
      setSelected(entry);
      setEditingEntryId(null);
      setAudioFile(null);
      setNotice("Draft revision saved. It is not reusable until two independent reviewers approve it.");
      await loadItems();
    } catch (saveError) { setError(errorMessage(saveError)); }
    finally { setBusy(false); }
  }

  async function submitReview(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || !selectedRevision || !reviewerCanAct) return;
    setBusy(true); setError(""); setNotice("");
    try {
      await reviewPlacementItemBankRevision(centerSlug, selected.id, selectedRevision.id, {
        decision: reviewDecision, note: reviewNote,
        checklist: reviewChecklist,
      });
      const detail = await getPlacementItemBankEntry(centerSlug, selected.id);
      setSelected(detail); setReviewNote("");
      setNotice("Review recorded in the append-only history.");
    } catch (reviewError) { setError(errorMessage(reviewError)); }
    finally { setBusy(false); }
  }

  async function publishItem() {
    if (!selected || !selectedRevision || !canPublish) return;
    setBusy(true); setError(""); setNotice("");
    try {
      await publishPlacementItemBankRevision(centerSlug, selected.id, selectedRevision.id);
      const detail = await getPlacementItemBankEntry(centerSlug, selected.id);
      setSelected(detail); await loadItems();
      setNotice("This exact item revision is approved and can now be imported into draft placement tests.");
    } catch (publishError) { setError(errorMessage(publishError)); }
    finally { setBusy(false); }
  }

  async function retireItem() {
    if (!selected || !canReview) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const detail = await retirePlacementItemBankEntry(centerSlug, selected.id);
      setSelected(detail); setFilterStatus("all"); await loadItems();
      setNotice("The bank entry is retired. Historical versions and test provenance are retained.");
    } catch (retireError) { setError(errorMessage(retireError)); }
    finally { setBusy(false); }
  }

  async function playAudio() {
    if (!selected || !selectedRevision || !canPreviewAudio) return;
    setBusy(true); setError("");
    try {
      const preview = await getPlacementItemBankAudioPreview(centerSlug, selected.id, selectedRevision.id);
      setAudioPreviewUrl(preview.url);
    } catch (previewError) { setError(errorMessage(previewError)); }
    finally { setBusy(false); }
  }

  async function importSelected() {
    if (!targetTestId || selectedImports.length === 0) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const result = await importPlacementItemBankRevisions(centerSlug, Number(targetTestId), selectedImports);
      setNotice(result.imported_count + " approved item(s) imported. New test draft revision: " + result.draft_revision_id + ".");
      setSelectedImports([]);
      router.refresh();
    } catch (importError) { setError(errorMessage(importError)); }
    finally { setBusy(false); }
  }

  const toggleImport = (revisionId: number, checked: boolean) => {
    setSelectedImports(current => checked
      ? [...new Set([...current, revisionId])]
      : current.filter(id => id !== revisionId));
  };

  if (!user) return <main className="p-8 text-sm text-slate-600">Loading account…</main>;

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug}>
      <main className="mx-auto max-w-7xl space-y-6 p-4 sm:p-6 lg:p-8">
        <header className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.14em] text-slate-500">Assessment operations</p>
            <h1 className="mt-1 text-2xl font-black text-slate-900">Placement item bank</h1>
            <p className="mt-2 max-w-3xl text-sm text-slate-600">Reusable, versioned language assessment items. Every approved version is reviewed independently and remains traceable when reused.</p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href={"/admin/centers/" + encodeURIComponent(centerSlug) + "/placement-tests"} className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700">Placement tests</Link>
            <button type="button" onClick={beginCreate} disabled={!allowed} className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-bold text-white disabled:opacity-50">New bank item</button>
          </div>
        </header>

        {!allowed && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">Center administrator access is required for the item bank.</div>}
        {error && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
        {notice && <div role="status" className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">{notice}</div>}

        <section className="grid gap-5 xl:grid-cols-[minmax(280px,0.8fr)_minmax(0,1.6fr)]">
          <aside className="space-y-3">
            <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
              <h2 className="font-bold text-slate-900">Search and filters</h2>
              <label className="mt-3 block text-xs font-semibold text-slate-700">Search title, objective or CEFR descriptor<input value={filterQuery} onChange={event => { setFilterQuery(event.target.value); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" placeholder="e.g. basic meaning"/></label>
              <div className="mt-3 grid grid-cols-2 gap-2">
                <label className="text-xs font-semibold text-slate-700">Language<select value={filterLanguage} onChange={event => { setFilterLanguage(event.target.value); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">All languages</option>{languages.map(language => <option key={language.id} value={language.id}>{language.code}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-700">Skill<select value={filterSkill} onChange={event => { setFilterSkill(event.target.value as BankSkill | ""); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">All skills</option>{skills.map(skill => <option key={skill} value={skill}>{skillLabels[skill]}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-700">CEFR<select value={filterCefr} onChange={event => { setFilterCefr(event.target.value); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">All levels</option>{levels.map(level => <option key={level.id} value={level.code}>{level.code}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-700">Question type<select value={filterQuestionType} onChange={event => { setFilterQuestionType(event.target.value as QuestionType | ""); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">All question types</option>{questionTypes.map(type => <option key={type.value} value={type.value}>{type.label}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-700 col-span-2">Task type<select value={filterTaskType} onChange={event => { setFilterTaskType(event.target.value as BankTaskType | ""); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">All task types</option>{taskTypes.map(type => <option key={type.value} value={type.value}>{type.label}</option>)}</select></label>
              </div>
              <label className="mt-3 block text-xs font-semibold text-slate-700">Entry status<select value={filterStatus} onChange={event => { setFilterStatus(event.target.value as typeof filterStatus); setBankPage(1); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="active">Active</option><option value="retired">Retired</option><option value="all">All</option></select></label>
            </div>
            <div className="rounded-2xl border border-slate-200 bg-white p-3 shadow-sm">
              <div className="flex items-center justify-between px-1 pb-2"><h2 className="font-bold text-slate-900">Bank items</h2><span className="text-xs text-slate-500">{bankMeta.total} total · {items.length} on this page</span></div>
              {loading ? <p className="p-3 text-sm text-slate-500">Loading items…</p> : items.length === 0 ? <p className="p-3 text-sm text-slate-500">No items match these filters.</p> : <div className="max-h-[660px] space-y-2 overflow-y-auto">{items.map(item => {
                const revision = item.latest_revision;
                const active = selected?.id === item.id;
                return <button key={item.id} type="button" onClick={() => void selectEntry(item)} className={"w-full rounded-xl border p-3 text-left " + (active ? "border-slate-900 bg-slate-50" : "border-slate-200 hover:bg-slate-50")}>
                  <div className="flex items-start justify-between gap-2"><span className="text-sm font-bold text-slate-900">{item.title}</span><span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-600">{revision?.status ?? "no revision"}</span></div>
                  <p className="mt-1 text-xs text-slate-500">{skillLabels[revision?.assessment_skill ?? "grammar"]} · {revision?.target_cefr_level?.code ?? "Unmapped"} · v{revision?.version_number ?? 0}</p>
                  <p className="mt-1 line-clamp-2 text-xs text-slate-600">{revision?.content.prompt ?? "No item content"}</p>
                  <p className="mt-2 text-[10px] text-slate-500">{item.language?.code ?? "—"} · Used in {revision?.usage_count ?? 0} test question(s)</p>
                </button>;
              })}</div>}
              <div className="mt-3 flex items-center justify-between gap-2 border-t border-slate-100 pt-3">
                <p className="text-xs text-slate-500">Page {bankMeta.current_page} of {bankMeta.last_page}</p>
                <div className="flex gap-2">
                  <button type="button" onClick={() => setBankPage(value => Math.max(1, value - 1))} disabled={bankMeta.current_page <= 1 || loading || busy} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold disabled:opacity-40">Previous</button>
                  <button type="button" onClick={() => setBankPage(value => Math.min(bankMeta.last_page, value + 1))} disabled={bankMeta.current_page >= bankMeta.last_page || loading || busy} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold disabled:opacity-40">Next</button>
                </div>
              </div>
            </div>
          </aside>

          <div className="min-w-0 space-y-5">
            <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
              <div className="mb-4 flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-lg font-bold text-slate-900">{editingEntryId ? "Create next revision" : "Author a bank item"}</h2><p className="mt-1 text-xs text-slate-500">Saving creates a draft revision. It cannot be reused by a placement test until reviewed and approved.</p></div>{selected && !editingEntryId && <button type="button" onClick={() => beginEdit(selected)} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold">Edit as new revision</button>}</div>
              <form onSubmit={saveItem} data-current-assessment-skill={form.assessment_skill} data-current-task-type={form.task_type} data-current-response-format={form.question_type} className="space-y-4">
                <p className="text-xs leading-5 text-slate-600">Choose the skill first, then the assessment task. The response formats below are limited to those supported by that task.</p>
                <div className="grid gap-3 md:grid-cols-2">
                  <label className="text-xs font-semibold text-slate-700">Item title<input required minLength={2} maxLength={255} value={form.title} onChange={event => updateForm("title", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                  <label className="text-xs font-semibold text-slate-700">Language<select required value={form.language_id} disabled={Boolean(editingEntryId)} onChange={event => updateForm("language_id", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"><option value="">Select language</option>{languages.map(language => <option key={language.id} value={language.id}>{language.name} ({language.code})</option>)}</select></label>
                  <label className="text-xs font-semibold text-slate-700">Skill<select value={form.assessment_skill} onChange={event => { const skill = event.target.value as BankSkill; const nextTask: BankTaskType = skill === "reading" ? "extended_reading" : skill === "listening" ? "short_listening" : "selected_response"; const nextType = placementResponsesForTask(nextTask)[0]; if (!confirmSkillChange(skill, nextTask, nextType)) return; updateForm("assessment_skill", skill); updateForm("task_type", nextTask); applyResponseFormatChange(nextType); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal">{skills.map(skill => <option key={skill} value={skill}>{skillLabels[skill]}</option>)}</select></label>
                  <label className="text-xs font-semibold text-slate-700">Task type<select aria-label="Task type" value={form.task_type} onChange={event => { const task = event.target.value as BankTaskType; const nextType = placementResponsesForTask(task).includes(form.question_type) ? form.question_type : placementResponsesForTask(task)[0]; if (!confirmResponseFormatChange(nextType)) return; updateForm("task_type", task); if (nextType !== form.question_type) applyResponseFormatChange(nextType); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal">{placementTasksForSkill(form.assessment_skill).map(task => taskTypes.find(type => type.value === task)).filter((type): type is (typeof taskTypes)[number] => Boolean(type)).map(type => <option key={type.value} value={type.value}>{type.label}</option>)}</select></label>
                  <label className="text-xs font-semibold text-slate-700">Response format<select aria-label="Response format" value={form.question_type} onChange={event => { const nextType = event.target.value as QuestionType; if (!confirmResponseFormatChange(nextType)) return; applyResponseFormatChange(nextType); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal">{placementResponsesForTask(form.task_type).map(response => questionTypes.find(type => type.value === response)).filter((type): type is (typeof questionTypes)[number] => Boolean(type)).map(type => <option key={type.value} value={type.value}>{type.label}</option>)}</select><span className="mt-1 block text-[11px] font-normal leading-4 text-slate-500">Only the selected response format is stored in the next revision. A change after entering answers asks for confirmation.</span></label>
                  <label className="text-xs font-semibold text-slate-700">Target CEFR level<select required value={form.target_cefr_level_template_id} onChange={event => updateForm("target_cefr_level_template_id", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"><option value="">Select target level</option>{levels.map(level => <option key={level.id} value={level.id}>{level.code} · {level.name}</option>)}</select></label>
                </div>
                <label className="block text-xs font-semibold text-slate-700">Learning objective<textarea required minLength={5} value={form.learning_objective} onChange={event => updateForm("learning_objective", event.target.value)} rows={2} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                <label className="block text-xs font-semibold text-slate-700">CEFR descriptor (working specification, not a validated score cut)<textarea required minLength={5} value={form.cefr_descriptor} onChange={event => updateForm("cefr_descriptor", event.target.value)} rows={2} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                <label className="block text-xs font-semibold text-slate-700">Question prompt<textarea required minLength={2} value={form.prompt} onChange={event => updateForm("prompt", event.target.value)} rows={3} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                {(form.question_type === "single_choice" || form.question_type === "multiple_select" || form.question_type === "true_false") && <>
                  {form.question_type !== "true_false" && <label className="block text-xs font-semibold text-slate-700">Options (one per line)<textarea aria-label="Options (one per line)" value={form.options_text} onChange={event => updateForm("options_text", event.target.value)} rows={4} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/><span className="mt-1 block font-normal text-slate-500">Enter one answer option per line. Then select the correct answer below.</span></label>}
                  <fieldset className="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <legend className="px-1 text-xs font-bold text-slate-800">{form.question_type === "multiple_select" ? "Correct answers" : "Correct answer"}</legend>
                    <p className="text-[11px] text-slate-500">{form.question_type === "multiple_select" ? "Select every correct option." : "Select the one correct option."}</p>
                    <div className="grid gap-2 sm:grid-cols-2">
                      {(form.question_type === "true_false" ? ["True", "False"] : lines(form.options_text)).map((option, index) => <label key={index} className="flex min-h-11 items-center gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal text-slate-800">
                        <input
                          type={form.question_type === "multiple_select" ? "checkbox" : "radio"}
                          name={form.question_type === "multiple_select" ? undefined : "placement-item-bank-correct-option"}
                          aria-label={`Mark option ${index + 1} as correct`}
                          checked={selectedCorrectOptionIndexes(form.correct_indexes).includes(index)}
                          onChange={event => updateCorrectOption(index, event.target.checked)}
                          className="h-4 w-4 shrink-0 accent-slate-900"
                        />
                        <span className="min-w-0 break-words"><span className="mr-2 font-bold text-slate-500">{String.fromCharCode(65 + index)}.</span>{option || `Option ${index + 1}`}</span>
                      </label>)}
                    </div>
                    {selectedCorrectOptionIndexes(form.correct_indexes).length === 0 && <p role="status" className="text-xs text-amber-800">Select at least one correct response to save this item.</p>}
                  </fieldset>
                </>}
                {form.question_type === "short_answer" && <section className="space-y-3 rounded-xl border border-slate-200 p-3">
                  <div>
                    <h3 className="text-sm font-bold text-slate-900">Accepted answers</h3>
                    <p className="mt-1 text-xs text-slate-500">Enter every answer that should be accepted, one per line.</p>
                    <textarea required aria-label="Accepted answers (one per line)" value={form.short_answer_answers_text} onChange={event => updateForm("short_answer_answers_text", event.target.value)} rows={4} className="mt-2 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal" placeholder={"children\nChildren"} />
                  </div>
                  <AnswerNormalizationEditor value={form.short_answer_normalization} onChange={(key, value) => updateForm("short_answer_normalization", { ...form.short_answer_normalization, [key]: value })} />
                </section>}
                {form.question_type === "fill_in_the_blanks" && <section className="space-y-3 rounded-xl border border-slate-200 p-3">
                  <div>
                    <h3 className="text-sm font-bold text-slate-900">Blank answers</h3>
                    <p className="mt-1 text-xs text-slate-500">Add placeholders to the prompt, for example [blank_1]. Each placeholder below gets its own accepted answers and points.</p>
                  </div>
                  {getPlacementItemBankBlankIds(form.prompt).map((blankId, index) => {
                    const normalization = form.blank_normalization_by_id[blankId] ?? { case_sensitive: false, trim_whitespace: true, collapse_internal_whitespace: true, punctuation_sensitive: true, diacritic_sensitive: true };
                    return <section key={blankId} className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                      <h4 className="text-xs font-bold text-slate-800">Blank {index + 1}: [{blankId}]</h4>
                      <label className="block text-xs font-semibold text-slate-700">Accepted answers (one per line)
                        <textarea required aria-label={"Accepted answers for " + blankId} value={form.blank_answers_by_id[blankId] ?? ""} onChange={event => updateForm("blank_answers_by_id", { ...form.blank_answers_by_id, [blankId]: event.target.value })} rows={3} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal" />
                      </label>
                      <label className="block text-xs font-semibold text-slate-700">Points for this blank
                        <input required type="number" min="0.01" step="0.01" value={form.blank_points_by_id[blankId] ?? "1"} onChange={event => updateForm("blank_points_by_id", { ...form.blank_points_by_id, [blankId]: event.target.value })} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal" />
                      </label>
                      <AnswerNormalizationEditor value={normalization} onChange={(key, value) => updateForm("blank_normalization_by_id", { ...form.blank_normalization_by_id, [blankId]: { ...normalization, [key]: value } })} />
                    </section>;
                  })}
                  {getPlacementItemBankBlankIds(form.prompt).length === 0 && <p className="rounded-lg bg-amber-50 p-3 text-xs text-amber-800">Add at least one [blank_id] placeholder to the prompt to define its answer and score.</p>}
                </section>}
                <div className="grid gap-3 sm:grid-cols-2">
                  {form.question_type !== "fill_in_the_blanks"
                    ? <label className="text-xs font-semibold text-slate-700">Points<input required type="number" min="0.01" step="0.01" value={form.points} onChange={event => updateForm("points", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                    : <div className="text-xs font-semibold text-slate-700"><span className="block">Total points from blanks</span><span className="mt-1 block rounded-lg border border-slate-300 bg-slate-50 p-2.5 text-sm font-bold">{getPlacementItemBankBlankPoints(form.prompt, form).toFixed(2)}</span></div>}
                  <label className="text-xs font-semibold text-slate-700">Explanation (private to students until the test policy allows it)<textarea value={form.explanation} onChange={event => updateForm("explanation", event.target.value)} rows={2} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                </div>

                {(form.assessment_skill === "reading" || form.assessment_skill === "listening") && <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-3">
                  <h3 className="text-sm font-bold text-slate-900">{form.assessment_skill === "reading" ? "Reading passage" : "Listening stimulus"}</h3>
                  <label className="block text-xs font-semibold text-slate-700">Stimulus title<input required value={form.stimulus_title} onChange={event => updateForm("stimulus_title", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                  {form.assessment_skill === "reading" ? <section aria-label="Reading content blocks" className="space-y-3 rounded-lg border border-slate-200 bg-white p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <p className="text-xs font-bold text-slate-800">Reading content blocks</p>
                      <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => addReadingBlock("heading")} className="min-h-8 rounded border px-2 text-xs font-bold">Add heading</button>
                        <button type="button" onClick={() => addReadingBlock("paragraph")} className="min-h-8 rounded border px-2 text-xs font-bold">Add paragraph</button>
                        <button type="button" onClick={() => addReadingBlock("list")} className="min-h-8 rounded border px-2 text-xs font-bold">Add list</button>
                      </div>
                    </div>
                    {form.reading_blocks.length === 0 && <p className="rounded border border-dashed p-3 text-xs text-slate-500">Add a heading, paragraph or list to build the Reading passage.</p>}
                    {form.reading_blocks.map((block, index) => <section key={block.client_id} className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <h4 className="text-xs font-bold text-slate-800">{block.type === "heading" ? "Heading" : block.type === "paragraph" ? "Paragraph" : "List"} · block {index + 1}</h4>
                        <div className="flex gap-1">
                          <button type="button" aria-label={`Move block ${index + 1} up`} onClick={() => moveReadingBlock(index, -1)} disabled={index === 0} className="min-h-8 rounded border px-2 text-xs font-bold disabled:opacity-40">Up</button>
                          <button type="button" aria-label={`Move block ${index + 1} down`} onClick={() => moveReadingBlock(index, 1)} disabled={index === form.reading_blocks.length - 1} className="min-h-8 rounded border px-2 text-xs font-bold disabled:opacity-40">Down</button>
                          <button type="button" aria-label={`Remove block ${index + 1}`} onClick={() => removeReadingBlock(block.client_id)} className="min-h-8 rounded border px-2 text-xs font-bold">Remove</button>
                        </div>
                      </div>
                      {block.type === "list"
                        ? <label className="block text-xs font-semibold text-slate-700">List items (one per line)<textarea aria-label={`List items ${index + 1}`} value={block.items_text} onChange={event => updateReadingBlock(block.client_id, event.target.value)} rows={3} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>
                        : <label className="block text-xs font-semibold text-slate-700">{block.type === "heading" ? "Heading text" : "Paragraph text"}<textarea aria-label={`${block.type === "heading" ? "Heading" : "Paragraph"} ${index + 1}`} value={block.text} onChange={event => updateReadingBlock(block.client_id, event.target.value)} rows={block.type === "heading" ? 2 : 4} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm font-normal"/></label>}
                    </section>)}
                  </section> : <>
                    <label className="block text-xs font-semibold text-slate-700">Transcript (hidden from students during the attempt)<textarea value={form.listening_transcript} onChange={event => updateForm("listening_transcript", event.target.value)} rows={3} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                    <label className="block text-xs font-semibold text-slate-700">Audio file (MP3, M4A, OGG, WAV or WebM)<input type="file" accept="audio/mpeg,audio/mp4,audio/ogg,audio/wav,audio/webm,.mp3,.m4a,.ogg,.oga,.wav,.webm" onChange={event => { setAudioFile(event.target.files?.[0] ?? null); setForm(current => ({ ...current, stimulus_skill: current.stimulus_skill ?? current.assessment_skill })); }} className="mt-1 block w-full text-sm font-normal"/></label>
                    {selectedRevision?.content.stimulus?.audio_asset?.available && <div data-testid="placement-item-bank-audio-authoring" data-audio-available="true" data-preview-authorized={canPreviewAudio ? "true" : "false"} data-selected-entry-id={selected?.id ?? ""} data-selected-revision-id={selectedRevision.id} data-revision-author-id={selectedRevision.created_by_user_id} data-current-user-id={user?.id ?? ""} className="rounded-lg border border-emerald-200 bg-emerald-50/60 p-3">
                      <p className="text-xs font-semibold text-emerald-800">Stored audio: {selectedRevision.content.stimulus.audio_asset.original_filename}. Upload a new file to replace it in the next draft revision.</p>
                      <div className="mt-2 flex flex-wrap items-center gap-2">
                        <button type="button" aria-label="Preview listening audio" onClick={() => void playAudio()} disabled={busy || !canPreviewAudio} className="min-h-10 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold disabled:cursor-not-allowed disabled:opacity-50">Preview listening audio</button>
                        {!canPreviewAudio && <span className="text-xs text-slate-600">Preview is available to this revision&apos;s author or an assessment reviewer.</span>}
                      </div>
                      {audioPreviewUrl && <audio className="mt-2 w-full" controls src={audioPreviewUrl}>Audio preview is not supported in this browser.</audio>}
                    </div>}
                  </>}
                </div>}

                <div className="rounded-xl border border-slate-200 p-3 space-y-3">
                  <h3 className="text-sm font-bold text-slate-900">Source, rights and accessibility</h3>
                  <div className="grid gap-3 md:grid-cols-2">
                    <label className="text-xs font-semibold text-slate-700">Source title<input required placeholder="Title of the original work or internal source" value={form.source_title} onChange={event => updateForm("source_title", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                    <label className="text-xs font-semibold text-slate-700">Source URL (HTTPS)<input type="url" pattern="https://.+" title="Enter an HTTPS URL." placeholder="https://example.org/source" value={form.source_url} onChange={event => updateForm("source_url", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                  </div>
                  <label className="block text-xs font-semibold text-slate-700">Attribution<input required placeholder="Author, publisher or rights holder" value={form.attribution} onChange={event => updateForm("attribution", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                  <label className="block text-xs font-semibold text-slate-700">Content license / usage rights<input required placeholder="Licence name or written permission reference" value={form.content_license} onChange={event => updateForm("content_license", event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                  <label className="block text-xs font-semibold text-slate-700">Accessibility notes<textarea value={form.accessibility_notes} onChange={event => updateForm("accessibility_notes", event.target.value)} rows={2} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"/></label>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button disabled={busy || !allowed} className="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50">{busy ? "Saving…" : editingEntryId ? "Save next revision" : "Save draft item"}</button>
                  <button type="button" onClick={beginCreate} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700">Clear form</button>
                </div>
              </form>
            </section>

            {selected && selectedRevision && <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div><div className="flex items-center gap-2"><h2 className="text-lg font-bold text-slate-900">{selected.title}</h2><span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-700">{selected.status}</span></div><p className="mt-1 text-xs text-slate-500">Revision {selectedRevision.version_number} · {selectedRevision.status} · {selectedRevision.target_cefr_level?.code ?? "CEFR not mapped"} · {selectedRevision.usage_count} use(s)</p></div>
                <div className="flex flex-wrap gap-2">
                  {canReview && selected.status === "active" && <button type="button" onClick={() => void retireItem()} disabled={busy} className="rounded-lg border border-rose-300 px-3 py-2 text-xs font-bold text-rose-700">Retire item</button>}
                  {reviewerCanAct && <button type="button" onClick={() => void publishItem()} disabled={!canPublish || busy} className="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white disabled:opacity-40">Approve reusable version</button>}
                </div>
              </div>
              <div className="mt-4 grid gap-3 md:grid-cols-2">
                <div className="rounded-xl bg-slate-50 p-3"><p className="text-[10px] font-bold uppercase text-slate-500">Learning objective</p><p className="mt-1 text-sm text-slate-800">{selectedRevision.learning_objective}</p></div>
                <div className="rounded-xl bg-slate-50 p-3"><p className="text-[10px] font-bold uppercase text-slate-500">CEFR descriptor</p><p className="mt-1 text-sm text-slate-800">{selectedRevision.cefr_descriptor}</p></div>
              </div>
              <div className="mt-3 rounded-xl border border-slate-200 p-3"><p className="text-xs font-bold text-slate-500">ITEM CONTENT</p><p className="mt-2 whitespace-pre-wrap text-sm text-slate-900">{selectedRevision.content.prompt}</p><ul className="mt-2 space-y-1 text-sm text-slate-700">{selectedRevision.content.options.map((option, index) => <li key={index}>{option.is_correct ? "✓ " : "○ "}{option.option_text}</li>)}</ul></div>
              {selectedRevision.content.stimulus && <div className="mt-3 rounded-xl border border-slate-200 p-3"><p className="text-xs font-bold text-slate-700">{selectedRevision.content.stimulus.title}</p>{selectedRevision.content.stimulus.reading_content?.blocks.map((block, i) => <p key={i} className="mt-2 whitespace-pre-wrap text-sm text-slate-700">{"text" in block ? block.text : block.items.join(" · ")}</p>)}{selectedRevision.content.stimulus.audio_asset?.available && <p className="mt-3 text-xs text-slate-500">Private audio is attached to this revision. Preview it from the authoring panel.</p>}</div>}
              <div className="mt-4">
                <h3 className="text-sm font-bold text-slate-900">Independent reviews ({approvals.length}/2 required)</h3>
                {approvals.length === 0 ? <p className="mt-2 text-xs text-slate-500">No review recorded for this revision.</p> : <div className="mt-2 grid gap-2 md:grid-cols-2">{approvals.map(review => <div key={review.id} className="rounded-xl border border-slate-200 p-3 text-xs"><div className="flex justify-between gap-2 font-bold"><span>{review.reviewer_name ?? "Reviewer"} · round {review.round}</span><span>{review.decision}</span></div><p className="mt-1 text-slate-600">{review.note}</p></div>)}</div>}
              </div>
              {selected.revisions && selected.revisions.length > 0 && <div className="mt-4 rounded-xl border border-slate-200 p-3">
                <div className="flex items-center justify-between gap-2">
                  <h3 className="text-sm font-bold text-slate-900">Version history</h3>
                  <span className="text-[10px] text-slate-500">{selected.revisions.length} revision(s)</span>
                </div>
                <ol className="mt-3 space-y-2">
                  {selected.revisions.map(revision => <li key={revision.id} className="rounded-lg border border-slate-200 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="text-xs font-bold text-slate-900">{revision.content.title || selected.title} · v{revision.version_number}</span>
                      <span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-600">{revision.status}</span>
                    </div>
                    <p className="mt-1 text-xs text-slate-600">{skillLabels[revision.assessment_skill]} · {revision.target_cefr_level?.code ?? "Unmapped"} · {revision.task_type} · {revision.usage_count} use(s)</p>
                    <p className="mt-2 line-clamp-3 whitespace-pre-wrap text-xs text-slate-700">{revision.content.prompt}</p>
                    <p className="mt-2 text-[10px] text-slate-500">{revision.reviews.length} review record(s){revision.approved_at ? " · approved " + new Date(revision.approved_at).toLocaleDateString() : ""}</p>
                  </li>)}
                </ol>
              </div>}
              {reviewerCanAct && <form onSubmit={submitReview} className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <h3 className="text-sm font-bold text-slate-900">Review this exact revision</h3>
                <p className="mt-1 text-xs text-slate-500">You cannot review your own item. Approval requires all applicable criteria to be marked satisfied.</p>
                <div className="mt-3 grid gap-2 sm:grid-cols-2">{checklistLabels.map(([key, label]) => <label key={key} className="text-xs font-semibold text-slate-700">{label}<select value={reviewChecklist[key] ?? "needs_attention"} onChange={event => setReviewChecklist(current => ({ ...current, [key]: event.target.value }))} className="mt-1 w-full rounded-lg border border-slate-300 bg-white p-2 font-normal"><option value="needs_attention">Needs attention</option><option value="satisfied">Satisfied</option><option value="not_applicable">Not applicable</option></select></label>)}</div>
                <div className="mt-3 grid gap-2 sm:grid-cols-[180px_minmax(0,1fr)]"><label className="text-xs font-semibold text-slate-700">Decision<select value={reviewDecision} onChange={event => setReviewDecision(event.target.value as typeof reviewDecision)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white p-2 font-normal"><option value="approve">Approve</option><option value="needs_revision">Needs revision</option><option value="reject">Reject</option></select></label><label className="text-xs font-semibold text-slate-700">Review note<textarea required minLength={5} value={reviewNote} onChange={event => setReviewNote(event.target.value)} rows={2} className="mt-1 w-full rounded-lg border border-slate-300 bg-white p-2 font-normal"/></label></div>
                <button disabled={busy || reviewNote.trim().length < 5} className="mt-3 rounded-lg border border-slate-900 px-3 py-2 text-xs font-bold text-slate-900 disabled:opacity-40">Record review</button>
              </form>}
              {canReview && selectedRevision.status === "draft" && <p className="mt-3 text-xs text-slate-500">The version becomes reusable only after two different reviewers (not its author) approve this exact revision. A later edit creates a new draft and resets the review gate.</p>}
            </section>}

            <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
              <h2 className="text-lg font-bold text-slate-900">Import approved items into a draft placement test</h2>
              <p className="mt-1 text-xs text-slate-500">The latest approved revision remains reusable while a newer draft is under review. Items must match the test language; import copies stimuli and pins source revision IDs.</p>
              <div className="mt-3 grid gap-2 md:grid-cols-[minmax(0,1fr)_auto]"><label className="text-xs font-semibold text-slate-700">Target placement test<select value={targetTestId} onChange={event => setTargetTestId(event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 p-2 text-sm font-normal"><option value="">Select a draft test</option>{tests.filter(test => test.status === "draft").map(test => <option key={test.id} value={test.id}>{test.title} · {test.language?.code ?? "language"}</option>)}</select></label><button type="button" onClick={() => void importSelected()} disabled={busy || !targetTestId || selectedImports.length === 0} className="self-end rounded-lg bg-slate-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-40">Import selected ({selectedImports.length})</button></div>
              <div className="mt-3 space-y-2">{items.filter(item => item.status === "active" && item.latest_approved_revision?.status === "approved" && item.latest_approved_revision.id && (item.language_id === tests.find(test => test.id === Number(targetTestId))?.language_id || !targetTestId)).map(item => {
                const revision = item.latest_approved_revision!;
                return <label key={revision.id} className="flex items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm"><input type="checkbox" checked={selectedImports.includes(revision.id)} onChange={event => toggleImport(revision.id, event.target.checked)} className="mt-1"/><span className="min-w-0 flex-1"><span className="font-bold text-slate-900">{item.title}</span><span className="mt-0.5 block text-xs text-slate-500">{skillLabels[revision.assessment_skill]} · {revision.target_cefr_level?.code ?? "Unmapped"} · revision {revision.version_number} · {item.language?.code}</span><span className="mt-1 block text-xs text-slate-600">{revision.content.prompt}</span></span></label>;
              })}</div>
            </section>
          </div>
        </section>
      </main>
    </DashboardLayout>
  );
}
