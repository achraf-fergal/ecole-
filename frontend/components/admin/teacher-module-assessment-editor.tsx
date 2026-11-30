"use client";

import { useCallback, useEffect, useState } from "react";
import {
  getTeacherModuleAssessment,
  publishTeacherModuleAssessment,
  saveTeacherModuleAssessment,
  type AdminModuleAssessment,
  type ModuleAssessmentQuestionType,
} from "@/lib/admin-learning";

type DraftQuestion = { question_type: ModuleAssessmentQuestionType; prompt: string; explanation: string; answer_config_text: string; points: number; options: { option_text: string; is_correct: boolean }[] };
const emptyQuestion = (): DraftQuestion => ({ question_type: "single_choice", prompt: "", explanation: "", answer_config_text: "", points: 1, options: [{ option_text: "", is_correct: true }, { option_text: "", is_correct: false }] });

export default function TeacherModuleAssessmentEditor({ centerSlug, courseSlug, moduleId }: { centerSlug: string; courseSlug: string; moduleId: number }) {
  const [assessment, setAssessment] = useState<AdminModuleAssessment | null>(null);
  const [title, setTitle] = useState(""); const [instructions, setInstructions] = useState(""); const [passingScore, setPassingScore] = useState(60); const [maxAttempts, setMaxAttempts] = useState(""); const [questions, setQuestions] = useState<DraftQuestion[]>([]);
  const [loading, setLoading] = useState(true); const [busy, setBusy] = useState(false); const [error, setError] = useState(""); const [message, setMessage] = useState("");
  const load = useCallback(async () => {
    setLoading(true); setError("");
    try {
      const value = await getTeacherModuleAssessment(centerSlug, courseSlug, moduleId); setAssessment(value);
      const revision = value?.draft_revision ?? value?.published_revision;
      setTitle(revision?.title ?? "Final assessment"); setInstructions(revision?.instructions ?? ""); setPassingScore(revision?.passing_score ?? 60); setMaxAttempts(revision?.max_attempts?.toString() ?? "");
      setQuestions(revision?.questions.map((question) => ({ question_type: question.question_type, prompt: question.prompt, explanation: question.explanation ?? "", answer_config_text: question.answer_config ? JSON.stringify(question.answer_config, null, 2) : "", points: question.points, options: question.options.map(({ option_text, is_correct }) => ({ option_text, is_correct })) })) ?? []);
    } catch (cause) { setError(cause instanceof Error ? cause.message : "Unable to load this assessment."); }
    finally { setLoading(false); }
  }, [centerSlug, courseSlug, moduleId]);
  useEffect(() => { const timer = window.setTimeout(() => { void load(); }, 0); return () => window.clearTimeout(timer); }, [load]);

  const save = async () => {
    setBusy(true); setError(""); setMessage("");
    try {
      const payload = { title, instructions: instructions || null, passing_score: passingScore, max_attempts: maxAttempts.trim() ? Number(maxAttempts) : null, questions: questions.map((question) => ({ question_type: question.question_type, prompt: question.prompt, explanation: question.explanation || null, answer_config: question.answer_config_text ? JSON.parse(question.answer_config_text) : null, points: question.points, options: question.options })) };
      setAssessment(await saveTeacherModuleAssessment(centerSlug, courseSlug, moduleId, payload)); setMessage("Draft saved.");
    } catch (cause) { setError(cause instanceof Error ? cause.message : "Unable to save the assessment."); }
    finally { setBusy(false); }
  };
  const publish = async () => { setBusy(true); setError(""); setMessage(""); try { setAssessment(await publishTeacherModuleAssessment(centerSlug, courseSlug, moduleId)); setMessage("Assessment published."); } catch (cause) { setError(cause instanceof Error ? cause.message : "Unable to publish the assessment."); } finally { setBusy(false); } };

  if (loading) return <p className="p-8 text-sm text-slate-600">Loading assessment…</p>;
  return <main className="mx-auto max-w-4xl space-y-5 p-5 sm:p-8">
    <header><p className="text-xs font-bold uppercase tracking-wider text-[#0e8988]">Teacher · Assigned course</p><h1 className="mt-1 text-2xl font-black text-[#102b4c]">Module final assessment</h1><p className="mt-2 text-sm text-slate-600">This assessment is shared by cohorts assigned to this course. You can manage it only while you are assigned to teach this course.</p></header>
    {error && <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}{message && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{message}</p>}
    {assessment?.status === "published" && <p className="rounded-lg bg-sky-50 p-3 text-xs font-bold text-sky-900">Published version {assessment.published_revision?.version_number}. Saving edits creates a new draft version; the current version remains active until publication.</p>}
    <section className="grid gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2">
      <label className="text-xs font-bold">Title<input value={title} onChange={(event) => setTitle(event.target.value)} className="mt-1 block w-full rounded-lg border p-2"/></label>
      <label className="text-xs font-bold">Passing score (%)<input type="number" min={0} max={100} value={passingScore} onChange={(event) => setPassingScore(Number(event.target.value))} className="mt-1 block w-full rounded-lg border p-2"/></label>
      <label className="text-xs font-bold">Maximum attempts (blank is unlimited)<input type="number" min={1} value={maxAttempts} onChange={(event) => setMaxAttempts(event.target.value)} className="mt-1 block w-full rounded-lg border p-2"/></label>
      <label className="text-xs font-bold">Instructions<textarea rows={2} value={instructions} onChange={(event) => setInstructions(event.target.value)} className="mt-1 block w-full rounded-lg border p-2"/></label>
    </section>
    <div className="flex items-center justify-between"><h2 className="font-black text-[#102b4c]">Questions</h2><button type="button" onClick={() => setQuestions((items) => [...items, emptyQuestion()])} className="rounded-lg bg-[#092443] px-3 py-2 text-xs font-bold text-white">Add question</button></div>
    {questions.map((question, index) => <article key={index} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
      <div className="grid gap-2 sm:grid-cols-[1fr_200px_90px]"><input aria-label="Question prompt" value={question.prompt} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, prompt: event.target.value } : item))} placeholder="Question prompt" className="rounded-lg border p-2 text-sm"/><select value={question.question_type} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, question_type: event.target.value as ModuleAssessmentQuestionType } : item))} className="rounded-lg border p-2 text-sm"><option value="single_choice">Single choice</option><option value="true_false">True / false</option><option value="multiple_select">Multiple select</option><option value="short_answer">Short answer</option><option value="fill_in_the_blanks">Fill in the blanks</option></select><input aria-label="Points" type="number" min="0.01" step="0.01" value={question.points} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, points: Number(event.target.value) } : item))} className="rounded-lg border p-2 text-sm"/></div>
      {["single_choice", "true_false", "multiple_select"].includes(question.question_type) ? <div className="space-y-2">{question.options.map((option, optionIndex) => <div key={optionIndex} className="flex gap-2"><input type="checkbox" aria-label="Correct answer" checked={option.is_correct} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, options: item.options.map((entry, j) => j === optionIndex ? { ...entry, is_correct: event.target.checked } : entry) } : item))}/><input value={option.option_text} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, options: item.options.map((entry, j) => j === optionIndex ? { ...entry, option_text: event.target.value } : entry) } : item))} placeholder={`Option ${optionIndex + 1}`} className="flex-1 rounded-lg border p-2 text-sm"/><button type="button" onClick={() => setQuestions((items) => items.map((item, i) => i === index ? { ...item, options: item.options.filter((_, j) => j !== optionIndex) } : item))} className="px-2 text-sm text-rose-700">Remove</button></div>)}<button type="button" onClick={() => setQuestions((items) => items.map((item, i) => i === index ? { ...item, options: [...item.options, { option_text: "", is_correct: false }] } : item))} className="text-xs font-bold text-[#0e8988]">Add option</button></div> : <label className="block text-xs font-bold">Answer configuration JSON<textarea value={question.answer_config_text} onChange={(event) => setQuestions((items) => items.map((item, i) => i === index ? { ...item, answer_config_text: event.target.value } : item))} rows={4} className="mt-1 w-full rounded-lg border p-2 font-mono text-xs"/></label>}
      <button type="button" onClick={() => setQuestions((items) => items.filter((_, i) => i !== index))} className="text-xs font-bold text-rose-700">Remove question</button>
    </article>)}
    <footer className="flex flex-wrap gap-3"><button type="button" disabled={busy || !title.trim() || questions.length === 0} onClick={() => void save()} className="rounded-lg bg-[#0e8988] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">Save draft</button>{assessment?.draft_revision && <button type="button" disabled={busy} onClick={() => void publish()} className="rounded-lg border border-emerald-300 px-5 py-3 text-sm font-bold text-emerald-800">Publish draft</button>}</footer>
  </main>;
}
