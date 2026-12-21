"use client";

import { useState } from "react";
import type { DraftQuestion } from "@/components/admin/lesson-editor/exercise-builder-types";
import { getPlacementAudioPreview, type PlacementStimulus } from "@/lib/placement-tests";
import QuestionResponseRenderer, { type QuestionResponseValue } from "@/components/learning/question-response-renderer";

export default function PlacementTestPreview({ questions, title, instructions, stimuli = [], centerSlug, testId }: { questions: DraftQuestion[]; title: string; instructions: string; stimuli?: PlacementStimulus[]; centerSlug?: string; testId?: number }) {
  const [open, setOpen] = useState(false);
  const [index, setIndex] = useState(0);
  const [answers, setAnswers] = useState<Record<string, QuestionResponseValue>>({});
  const [audioUrl, setAudioUrl] = useState("");
  const [audioError, setAudioError] = useState("");
  const question = questions[index];
  const stimulusId = question ? (question as DraftQuestion & { placement_stimulus_id?: number }).placement_stimulus_id : undefined;
  const stimulus = stimuli.find(item => item.id === stimulusId);

  return <>
    <button type="button" disabled={!questions.length} onClick={() => { setIndex(0); setOpen(true); }} className="min-h-10 rounded-lg border px-4 text-sm font-bold disabled:opacity-50">Preview as student</button>
    {open && question && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"><section role="dialog" aria-modal="true" aria-labelledby="placement-preview-title" className="w-full max-w-2xl rounded-2xl bg-white p-6 shadow-xl">
      <div className="flex items-start justify-between gap-3"><div><p className="text-xs font-bold uppercase tracking-wide text-teal-800">Student preview · no score or saved attempt</p><h2 id="placement-preview-title" className="mt-1 text-xl font-black">{title || "Placement test"}</h2><p className="mt-2 text-sm leading-6 text-slate-600">{instructions || "Student instructions will appear here."}</p></div><button type="button" onClick={() => setOpen(false)} className="min-h-10 rounded-lg border px-3 font-bold">Close</button></div>
      <div className="mt-5 flex justify-between text-sm font-bold"><span>Question {index + 1} of {questions.length}</span><span>{(question as DraftQuestion & { assessment_skill?: string }).assessment_skill ?? "grammar"}</span></div>
      <div className="mt-3 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label={`Preview progress ${index + 1} of ${questions.length}`} aria-valuenow={index + 1} aria-valuemin={0} aria-valuemax={questions.length}><div className="h-full rounded-full bg-teal-600" style={{ width: `${((index + 1) / questions.length) * 100}%` }} /></div>
      {stimulus?.kind === "reading_passage" && stimulus.reading_content && <section className="mt-4 rounded-xl border border-teal-200 bg-teal-50/40 p-4"><h3 className="font-bold">{stimulus.title}</h3><div className="mt-2 space-y-2 text-sm leading-6">{stimulus.reading_content.blocks.map((block, blockIndex) => block.type === "list" ? <ul key={blockIndex} className="list-inside list-disc">{block.items.map((item, itemIndex) => <li key={itemIndex}>{item}</li>)}</ul> : block.type === "heading" ? <h4 key={blockIndex} className="font-bold">{block.text}</h4> : <p key={blockIndex}>{block.text}</p>)}</div></section>}
      {stimulus?.kind === "listening_audio" && <section className="mt-4 rounded-xl border border-teal-200 bg-teal-50/40 p-4"><h3 className="font-bold">{stimulus.title}</h3>{audioUrl ? <audio controls preload="none" src={audioUrl} className="mt-2 w-full" aria-label={`Preview: ${stimulus.title}`} /> : <button type="button" disabled={!centerSlug || !testId || !stimulus.media_asset} onClick={async () => { try { setAudioError(""); setAudioUrl((await getPlacementAudioPreview(centerSlug!, testId!, stimulus.id)).url); } catch (error) { setAudioError(error instanceof Error ? error.message : "Audio preview unavailable."); } }} className="mt-2 min-h-10 rounded border px-3 text-xs font-bold disabled:opacity-50">Load authorized audio preview</button>}{audioError && <p role="alert" className="mt-2 text-xs text-rose-800">{audioError}</p>}</section>}
      <div className="mt-4 rounded-xl border p-5"><QuestionResponseRenderer questionType={question.question_type} prompt={question.prompt} options={question.options.map((option, optionIndex) => ({ id: option.id ?? optionIndex + 1, option_text: option.option_text }))} value={answers[question.clientId] ?? null} onChange={value => setAnswers(previous => ({ ...previous, [question.clientId]: value }))} questionNumber={index + 1} idPrefix={`placement-preview-${question.clientId}`} /></div>
      <div className="mt-5 flex justify-between"><button type="button" disabled={index === 0} onClick={() => setIndex(current => current - 1)} className="min-h-10 rounded-lg border px-4 disabled:opacity-50">Previous</button><button type="button" disabled={index === questions.length - 1} onClick={() => setIndex(current => current + 1)} className="min-h-10 rounded-lg bg-[#092443] px-4 font-bold text-white disabled:opacity-50">Next</button></div>
    </section></div>}
  </>;
}
