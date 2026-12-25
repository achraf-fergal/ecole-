"use client";

import { useEffect, useRef, useState } from "react";
import type { ReactNode } from "react";
import type { QuestionType } from "@/lib/learning";
import { createQuestionDraft, sumBlankPoints, validateExerciseDraft } from "@/lib/exercise-authoring.mjs";
import type { ExerciseDraft, DraftQuestion } from "../lesson-editor/exercise-builder-types";
import { createClientQuestionDraft, QUESTION_TYPE_OPTIONS } from "../lesson-editor/exercise-builder-types";
import { FillInTheBlanksEditor, MultipleSelectEditor, ShortAnswerEditor, SingleChoiceEditor, TrueFalseEditor } from "../lesson-editor/exercise-question-editors";
import ExercisePreview from "../lesson-editor/exercise-preview";
import type { BlankAnswerConfigPayload } from "@/lib/admin-learning";

export function newAssessmentQuestion(type: QuestionType = "single_choice"): DraftQuestion {
  return createClientQuestionDraft(type, createQuestionDraft);
}

export function ExerciseQuestionAuthoring({ questions, onChange, disabled = false, previewTitle, previewInstructions, passingScore, showPreview = true, onAddQuestion, onMoveQuestion, onDuplicateQuestion, onDeleteQuestion, onChangeQuestionType, selectedQuestionId, onSelectQuestion, focusQuestionId = null, renderQuestionMetadata, questionTypeOptions, questionTypeLabel = "Question type", showValidationErrors = true }: {
  questions: DraftQuestion[];
  onChange: (questions: DraftQuestion[]) => void;
  renderQuestionMetadata?: (question: DraftQuestion, index: number) => ReactNode;
  questionTypeOptions?: (question: DraftQuestion, index: number) => readonly QuestionType[];
  questionTypeLabel?: string;
  showValidationErrors?: boolean;
  disabled?: boolean;
  previewTitle: string;
  previewInstructions: string;
  passingScore: number;
  showPreview?: boolean;
  onAddQuestion?: () => string | void;
  onMoveQuestion?: (index: number, direction: -1 | 1) => void;
  onDuplicateQuestion?: (index: number) => void;
  onDeleteQuestion?: (index: number) => void;
  onChangeQuestionType?: (index: number, type: QuestionType) => void;
  selectedQuestionId?: string | null;
  focusQuestionId?: string | null;
  onSelectQuestion?: (clientId: string | null) => void;
}) {
  const [innerSelectedId, setInnerSelectedId] = useState<string | null>(questions[0]?.clientId ?? null);
  const selectedId = selectedQuestionId === undefined ? innerSelectedId : selectedQuestionId;
  const select = (id: string | null) => { setInnerSelectedId(id); onSelectQuestion?.(id); };
  const selectedQuestionEditorRef = useRef<HTMLFieldSetElement | null>(null);
  useEffect(() => {
    if (!focusQuestionId || selectedId !== focusQuestionId) return;
    const editor = selectedQuestionEditorRef.current;
    if (!editor) return;
    editor.scrollIntoView({ block: "center", behavior: "smooth" });
    editor.querySelector<HTMLTextAreaElement>("[data-question-prompt]")?.focus({ preventScroll: true });
  }, [focusQuestionId, selectedId]);
  const [previewOpen, setPreviewOpen] = useState(false);

  const draft: ExerciseDraft = {
    id: 0, title: previewTitle, instructions: previewInstructions, total_points: 0,
    max_attempts: null, passing_score: passingScore, show_correct_answers_after_submission: false,
    sort_order: 0, status: "draft", published_at: null, questions,
  };
  const validation = validateExerciseDraft(draft);
  const selectedIndex = questions.findIndex((q) => q.clientId === selectedId) >= 0
    ? questions.findIndex((q) => q.clientId === selectedId)
    : questions.length ? 0 : -1;
  const selected = questions[selectedIndex] ?? null;
  const availableQuestionTypes = selected
    ? questionTypeOptions?.(selected, selectedIndex) ?? QUESTION_TYPE_OPTIONS.map((option) => option.value)
    : [];
  const availableQuestionTypeOptions = selected
    ? questionTypeOptions
      ? availableQuestionTypes
        .map((value) => QUESTION_TYPE_OPTIONS.find((option) => option.value === value))
        .filter((option): option is (typeof QUESTION_TYPE_OPTIONS)[number] => option !== undefined)
      : QUESTION_TYPE_OPTIONS
    : [];
  const readError = (path: string) => showValidationErrors ? validation.errors?.[path] : undefined;
  const patch = (index: number, values: Partial<DraftQuestion>) => onChange(questions.map((q, i) => i === index ? { ...q, ...values } : q));
  const move = (index: number, by: number) => {
    if (onMoveQuestion) { onMoveQuestion(index, by as -1 | 1); return; }
    const next = [...questions]; const target = index + by;
    if (target < 0 || target >= next.length) return;
    [next[index], next[target]] = [next[target], next[index]];
    onChange(next.map((q, sort_order) => ({ ...q, sort_order })));
  };
  const add = () => { if (onAddQuestion) { const clientId = onAddQuestion(); if (clientId) select(clientId); return; } const q = newAssessmentQuestion(); onChange([...questions, { ...q, sort_order: questions.length }]); select(q.clientId); };
  const remove = (index: number) => { if (onDeleteQuestion) { onDeleteQuestion(index); return; } const next = questions.filter((_, i) => i !== index).map((q, sort_order) => ({ ...q, sort_order })); onChange(next); select(next[Math.min(index, next.length - 1)]?.clientId ?? null); };
  const duplicate = (index: number) => {
    if (onDuplicateQuestion) { onDuplicateQuestion(index); return; }
    const source = questions[index]; const q = newAssessmentQuestion(source.question_type as QuestionType);
    const copy = { ...source, id: undefined, clientId: q.clientId, options: source.options.map((o, i) => ({ ...o, id: undefined, clientId: q.options[i]?.clientId ?? `${q.clientId}-o${i}` })), sort_order: index + 1 };
    const next = [...questions]; next.splice(index + 1, 0, copy); onChange(next.map((item, sort_order) => ({ ...item, sort_order }))); select(copy.clientId);
  };
  const changeType = (type: QuestionType) => { if (!selected) return; if (onChangeQuestionType) { onChangeQuestionType(selectedIndex, type); return; } const fresh = newAssessmentQuestion(type); patch(selectedIndex, { ...fresh, clientId: selected.clientId, id: selected.id, sort_order: selected.sort_order }); };

  return <section className="space-y-3" aria-label="Assessment question authoring">
    <div className="flex items-center justify-between border-t border-slate-100 pt-3"><h2 className="text-sm font-black text-[#102b4c]">Questions ({questions.length})</h2><button type="button" disabled={disabled} onClick={add} className="rounded-lg bg-[#092443] px-3 py-2 text-xs font-bold text-white disabled:opacity-50">+ Add question</button></div>
    {questions.length === 0 ? <div className="rounded-xl border border-dashed p-8 text-center text-sm text-slate-500">Add a question to build the final assessment.</div> : <div className="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(150px,0.28fr)_minmax(0,1fr)] 2xl:grid-cols-[190px_minmax(0,1fr)]">
      <nav aria-label="Question list" className="min-w-0 space-y-2">{questions.map((q, i) => { const type = QUESTION_TYPE_OPTIONS.find((t) => t.value === q.question_type); const hasError = showValidationErrors && Boolean(validation.questionErrors?.[i]); return <button key={q.clientId} type="button" aria-current={q.clientId === selectedId ? "step" : undefined} onClick={() => select(q.clientId)} className={`w-full rounded-xl border p-3 text-left ${q.clientId === selectedId ? "border-[#0e8988] bg-teal-50" : "border-slate-200 bg-white"}`}><div className="flex justify-between text-xs font-bold"><span>Q{i + 1} Â· {type?.shortLabel ?? q.question_type}</span><span>{q.points} pts</span></div><p className="mt-1 truncate text-xs text-slate-600">{q.prompt || "Empty prompt"}</p><span className={`text-[10px] ${hasError ? "text-amber-700" : "text-emerald-700"}`}>{hasError ? "Needs attention" : showValidationErrors ? "Ready" : "Draft"}</span></button>; })}</nav>
      {selected && <fieldset key={selected.clientId} ref={selectedQuestionEditorRef} className="min-w-0 rounded-xl border border-slate-200 p-3 sm:p-4"><legend className="px-1 text-xs font-bold text-slate-700">Question {selectedIndex + 1}</legend><div className="space-y-3">
        {renderQuestionMetadata?.(selected, selectedIndex)}
        <div>
          <span className="text-xs font-semibold text-slate-700">{questionTypeLabel}</span>
          {questionTypeOptions && <>
            <p className="mt-1 text-[11px] text-slate-500">Available response formats are filtered by the selected task type.</p>
            <p className="mt-1 text-[11px] leading-4 text-slate-500">Only the active response format is saved in a revision. When entered answers would be replaced, you will be asked to confirm first.</p>
          </>}
          <div role="radiogroup" aria-label={questionTypeLabel} className="mt-1.5 grid grid-cols-1 gap-2 sm:grid-cols-2 2xl:grid-cols-3">
            {availableQuestionTypeOptions.map((type) => <button key={type.value} type="button" role="radio" aria-checked={selected.question_type === type.value} disabled={disabled} onClick={() => changeType(type.value)} className={`rounded-xl border p-2.5 text-left ${selected.question_type === type.value ? "border-[#0e8988] bg-teal-50 ring-1 ring-[#0e8988]" : "border-slate-200"}`}>
              <span className="text-xs font-bold">{type.label}</span>
              <p className="mt-1 text-[11px] text-slate-600">{type.description}</p>
              <p className="text-[10px] text-slate-400">Best for: {type.useCase}</p>
            </button>)}
          </div>
          {availableQuestionTypes.length === 0 && <p role="alert" className="mt-2 text-xs text-rose-700">No response format is compatible with this task. Select another task.</p>}
        </div>
        {selected.question_type !== "fill_in_the_blanks" && <label className="block max-w-[200px] text-xs font-semibold">Points<input type="number" min={0} step={0.01} value={selected.points ?? 1} disabled={disabled} onChange={(e) => patch(selectedIndex, { points: Number(e.target.value) })} className="mt-1 w-full rounded-lg border border-slate-300 p-2"/>{readError(`questions.${selectedIndex}.points`) && <span role="alert" className="text-rose-700">{readError(`questions.${selectedIndex}.points`)}</span>}</label>}
        {selected.question_type !== "fill_in_the_blanks" && <label className="block text-xs font-semibold">Prompt<textarea data-question-prompt rows={2} value={selected.prompt} disabled={disabled} onChange={(e) => patch(selectedIndex, { prompt: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-300 p-2"/>{readError(`questions.${selectedIndex}.prompt`) && <span role="alert" className="text-rose-700">{readError(`questions.${selectedIndex}.prompt`)}</span>}</label>}
      </div>
      {selected.question_type === "single_choice" && <SingleChoiceEditor question={selected} questionIndex={selectedIndex} readError={readError} onUpdateQuestion={(p) => patch(selectedIndex, p)}/>}
      {selected.question_type === "true_false" && <TrueFalseEditor question={selected} questionIndex={selectedIndex} readError={readError} onUpdateQuestion={(p) => patch(selectedIndex, p)}/>}
      {selected.question_type === "multiple_select" && <MultipleSelectEditor question={selected} questionIndex={selectedIndex} readError={readError} onUpdateQuestion={(p) => patch(selectedIndex, p)}/>}
      {selected.question_type === "short_answer" && <ShortAnswerEditor question={selected} questionIndex={selectedIndex} readError={readError} onUpdateQuestion={(p) => patch(selectedIndex, p)}/>}
      {selected.question_type === "fill_in_the_blanks" && <FillInTheBlanksEditor question={selected} questionIndex={selectedIndex} readError={readError} onUpdateQuestion={(p) => patch(selectedIndex, p)}/>}
      <label className="mt-3 block text-xs font-semibold">Explanation<textarea rows={2} value={selected.explanation ?? ""} disabled={disabled} onChange={(e) => patch(selectedIndex, { explanation: e.target.value })} className="mt-1 w-full rounded-lg border border-slate-300 p-2"/></label>
      <div className="mt-3 flex flex-wrap gap-2 border-t pt-3"><button type="button" disabled={disabled || selectedIndex === 0} onClick={() => move(selectedIndex, -1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Move up</button><button type="button" disabled={disabled || selectedIndex === questions.length - 1} onClick={() => move(selectedIndex, 1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Move down</button><button type="button" disabled={disabled} onClick={() => duplicate(selectedIndex)} className="rounded border px-2 py-1 text-xs">Duplicate</button><button type="button" disabled={disabled} onClick={() => remove(selectedIndex)} className="rounded border border-rose-200 px-2 py-1 text-xs text-rose-700">Delete</button><span className="ml-auto text-xs text-slate-500">{selected.question_type.replaceAll("_", " ")} Â· {selected.question_type === "fill_in_the_blanks" ? sumBlankPoints((selected.answer_config as BlankAnswerConfigPayload | null)?.blanks ?? []) : selected.points} points</span></div>
      </fieldset>}
    </div>}
    {showPreview && questions.length > 0 && <button type="button" onClick={() => setPreviewOpen(true)} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold">Preview as student</button>}
    {previewOpen && <ExercisePreview draft={draft} onClose={() => setPreviewOpen(false)}/>}
  </section>;
}
