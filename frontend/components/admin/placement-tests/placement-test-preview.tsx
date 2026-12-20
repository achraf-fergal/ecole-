"use client";
import { useState } from "react";
import type { DraftQuestion } from "@/components/admin/lesson-editor/exercise-builder-types";
import QuestionResponseRenderer, { type QuestionResponseValue } from "@/components/learning/question-response-renderer";

export default function PlacementTestPreview({ questions, title }: { questions: DraftQuestion[]; title: string }) {
  const [open, setOpen] = useState(false);
  const [index, setIndex] = useState(0);
  const [answers, setAnswers] = useState<Record<string, QuestionResponseValue>>({});
  const question = questions[index];
  return <>
    <button type="button" disabled={!questions.length} onClick={() => setOpen(true)} className="min-h-10 rounded-lg border px-4 text-sm font-bold disabled:opacity-50">Preview as student</button>
    {open && question && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"><section role="dialog" aria-modal="true" aria-labelledby="placement-preview-title" className="w-full max-w-2xl rounded-2xl bg-white p-6 shadow-xl"><div className="flex items-start justify-between gap-3"><div><p className="text-xs font-bold uppercase tracking-wide text-teal-800">Student preview · no score or attempt</p><h2 id="placement-preview-title" className="mt-1 text-xl font-black">{title || "Placement test"}</h2></div><button type="button" onClick={() => setOpen(false)} className="min-h-10 rounded-lg border px-3 font-bold">Close</button></div><div className="mt-5 flex justify-between text-sm font-bold"><span>Question {index + 1} of {questions.length}</span><span>{(question as DraftQuestion & { assessment_skill?: string }).assessment_skill ?? "grammar"}</span></div><div className="mt-4 rounded-xl border p-5"><QuestionResponseRenderer questionType={question.question_type} prompt={question.prompt} options={question.options.map((option, i) => ({ id: option.id ?? i + 1, option_text: option.option_text }))} value={answers[question.clientId] ?? null} onChange={value => setAnswers(previous => ({ ...previous, [question.clientId]: value }))} questionNumber={index + 1} idPrefix={`placement-preview-${question.clientId}`} /></div><div className="mt-5 flex justify-between"><button type="button" disabled={index === 0} onClick={() => setIndex(i => i - 1)} className="min-h-10 rounded-lg border px-4 disabled:opacity-50">Previous</button><button type="button" disabled={index === questions.length - 1} onClick={() => setIndex(i => i + 1)} className="min-h-10 rounded-lg bg-[#092443] px-4 font-bold text-white disabled:opacity-50">Next</button></div></section></div>}
  </>;
}
