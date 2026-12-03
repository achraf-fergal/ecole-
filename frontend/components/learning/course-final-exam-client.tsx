"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import {
  getCourseFinalExamStatus, saveCourseFinalExamAnswers, startCourseFinalExam, submitCourseFinalExam,
  LearningApiError, type CourseFinalExamStatus, type ExerciseAttemptData, type LearningExercise,
} from "@/lib/learning";
import { answersFromAttempt, attemptAnswerPayload, getQuestionCompletionStatus, type AnswerValue } from "./exercise-attempt-utils";
import { ExerciseAttemptRunner } from "./exercise-attempt-runner";
import type { QuestionResponseValue } from "./question-response-renderer";

export default function CourseFinalExamClient({ centerSlug, courseSlug }: { centerSlug: string; courseSlug: string }) {
  const router = useRouter();
  const params = useMemo(() => ({ centerSlug, courseSlug }), [centerSlug, courseSlug]);
  const [state, setState] = useState<CourseFinalExamStatus | null>(null);
  const [attempt, setAttempt] = useState<ExerciseAttemptData | null>(null);
  const [answers, setAnswers] = useState<Record<number, AnswerValue>>({});
  const [questionIndex, setQuestionIndex] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState(false);

  const refresh = useCallback(async () => {
    const next = await getCourseFinalExamStatus(params);
    setState(next);
    if (next.active_attempt) {
      setAttempt(next.active_attempt);
      setAnswers(answersFromAttempt(next.active_attempt.questions));
    } else {
      setAttempt(null);
    }
  }, [params]);

  useEffect(() => {
    let active = true;
    void getCourseFinalExamStatus(params).then((next) => {
      if (!active) return;
      setState(next);
      if (next.active_attempt) {
        setAttempt(next.active_attempt);
        setAnswers(answersFromAttempt(next.active_attempt.questions));
      }
    }).catch((cause: unknown) => {
      if (active) setError(cause instanceof Error ? cause.message : "Could not load the final exam.");
    }).finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [params]);

  const exam = state?.exam;
  const exercise: LearningExercise | null = exam ? {
    id: exam.id, title: exam.title, instructions: exam.instructions, total_points: exam.total_points,
    passing_score: exam.passing_score, max_attempts: exam.max_attempts, sort_order: 0, status: "published", published_at: null,
    questions: exam.questions.map((question, sort_order) => ({
      id: question.id, question_type: question.question_type, prompt: question.prompt, points: question.points,
      sort_order, options: question.options.map((option) => ({ ...option, is_correct: false })),
    })),
  } : null;

  const start = async () => {
    setBusy(true); setError("");
    try {
      const next = await startCourseFinalExam(params);
      setAttempt(next); setAnswers(answersFromAttempt(next.questions)); setQuestionIndex(0); await refresh();
    } catch (cause) { setError(cause instanceof Error ? cause.message : "Could not start the exam."); }
    finally { setBusy(false); }
  };

  const handleResponse = (question: ExerciseAttemptData["questions"][number], value: QuestionResponseValue) => {
    let next: AnswerValue;
    if (question.question_type === "fill_in_the_blanks") next = typeof value === "object" && value !== null && !Array.isArray(value) ? value : {};
    else if (question.question_type === "short_answer") next = typeof value === "string" ? value : "";
    else if (question.question_type === "multiple_select") next = Array.isArray(value) ? value.filter((id): id is number => typeof id === "number") : [];
    else next = typeof value === "number" ? value : null;
    setAnswers((current) => ({ ...current, [question.id]: next })); setSaved(false);
  };

  const save = async () => {
    if (!attempt) return;
    setBusy(true); setError("");
    try { setAttempt(await saveCourseFinalExamAnswers(params, attemptAnswerPayload(attempt.questions, answers))); setSaved(true); }
    catch (cause) { setError(cause instanceof LearningApiError ? cause.message : "Could not save your answers."); }
    finally { setBusy(false); }
  };

  const submit = async () => {
    if (!attempt) return;
    setBusy(true); setError("");
    try {
      const result = await submitCourseFinalExam(params, attemptAnswerPayload(attempt.questions, answers));
      setAttempt(result.attempt); await refresh();
    } catch (cause) { setError(cause instanceof Error ? cause.message : "Could not submit the exam."); }
    finally { setBusy(false); }
  };

  if (loading) return <main className="mx-auto max-w-4xl p-6"><div className="rounded-xl border bg-white p-8 text-sm text-slate-500">Loading final exam…</div></main>;
  if (!state || !exam || !exercise) return <main className="mx-auto max-w-4xl p-6"><section role="alert" className="rounded-xl border bg-white p-6 text-sm text-rose-800">{error || "Final exam is unavailable."}</section></main>;

  const completedAttempt = attempt?.status === "graded" ? attempt : state.latest_attempt;
  const activeAttempt = attempt?.status === "in_progress" ? attempt : state.active_attempt;
  const answeredCount = activeAttempt ? activeAttempt.questions.filter((question) => getQuestionCompletionStatus(question, answers[question.id]) === "answered").length : 0;
  const onSave = async () => save();

  return <main className="mx-auto min-h-screen max-w-5xl px-4 py-7 sm:px-6">
    <Link href={`/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`} className="text-sm font-bold text-teal-800">← Back to course</Link>
    <header className="my-5 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Course Final Exam</p><h1 className="mt-1 text-2xl font-black text-[#102b4c]">{exam.title}</h1>{exam.instructions && <p className="mt-2 text-sm leading-6 text-slate-600">{exam.instructions}</p>}<p className="mt-3 text-xs text-slate-500">{exam.questions.length} questions · {exam.total_points} points · Passing score {exam.passing_score}%{state.attempts_remaining !== null ? ` · ${state.attempts_remaining} attempts remaining` : ""}</p></header>
    {error && <div role="alert" className="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
    {!activeAttempt && !completedAttempt && <section className="rounded-2xl border bg-white p-6"><p className="text-sm text-slate-700">{state.status === "locked" ? state.reasons[0] : state.status === "attempts_exhausted" ? "No attempts remain." : "You are ready to begin."}</p>{state.status === "available" && <button disabled={busy} onClick={() => void start()} className="mt-4 rounded-lg bg-[#092443] px-5 py-3 text-sm font-bold text-white">Start Final Exam</button>}</section>}
    {activeAttempt && <ExerciseAttemptRunner mode="attempt" exercise={exercise} activeAttempt={activeAttempt} currentQuestionIndex={questionIndex} answeredCount={answeredCount} selectedAnswers={answers} isSaving={busy} isSubmitting={busy} actionError={error || null} saveSuccessMessage={saved ? "Answers saved." : null} navigateToQuestion={setQuestionIndex} handleStudentResponseChange={handleResponse} handleSaveAnswers={onSave} handleSubmitAttempt={submit} />}
    {completedAttempt && <section className="rounded-2xl border border-slate-200 bg-white p-6"><h2 className="text-xl font-black text-[#102b4c]">{completedAttempt.passed === true ? "Final exam passed" : completedAttempt.passed === false ? "Final exam not passed" : "Submission received"}</h2><div className="mt-3 flex flex-wrap gap-4 text-sm text-slate-700">{completedAttempt.result_visibility?.show_score && completedAttempt.score !== null && <span>Score: {completedAttempt.score} / {completedAttempt.max_score}</span>}{completedAttempt.result_visibility?.show_percentage && completedAttempt.percentage !== null && <span>{completedAttempt.percentage}%</span>}{completedAttempt.result_visibility?.show_pass_fail && completedAttempt.passed !== null && <span>{completedAttempt.passed ? "Passed" : "Not passed"}</span>}</div>{completedAttempt.passed && state.certificate?.status === "issued" && <a href={state.certificate.download_url} className="mt-5 inline-flex rounded-lg bg-[#0e8988] px-4 py-2.5 text-sm font-bold text-white">Download Certificate</a>}{state.status === "passed" && <Link href={`/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`} className="ml-2 inline-flex rounded-lg border px-4 py-2.5 text-sm font-bold">Return to course</Link>}</section>}
  </main>;
}
