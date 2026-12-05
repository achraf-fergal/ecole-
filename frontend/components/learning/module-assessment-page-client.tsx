"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
  getLearningOverview,
  getModuleAssessment,
  getModuleAssessmentCurrent,
  getModuleAssessmentHistory,
  saveModuleAssessmentAnswers,
  startModuleAssessment,
  submitModuleAssessment,
  LearningApiError,
  type LearningOverview,
  type ModuleAssessmentAnswerPayload,
  type ModuleAssessmentAttempt,
  type ModuleAssessmentData,
} from "@/lib/learning";

export default function ModuleAssessmentPageClient({
  centerSlug,
  courseSlug,
  moduleId,
}: {
  centerSlug: string;
  courseSlug: string;
  moduleId: number;
}) {
  const params = useMemo(
    () => ({ centerSlug, courseSlug }),
    [centerSlug, courseSlug],
  );
  const [assessment, setAssessment] = useState<ModuleAssessmentData | null>(
    null,
  );
  const [attempt, setAttempt] = useState<ModuleAssessmentAttempt | null>(null);
  const [history, setHistory] = useState<ModuleAssessmentAttempt[]>([]);
  const [overview, setOverview] = useState<LearningOverview | null>(null);
  const [answers, setAnswers] = useState<
    Record<number, ModuleAssessmentAnswerPayload>
  >({});
  const [remaining, setRemaining] = useState<number | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [assessmentResult, currentResult, historyResult, overviewResult] =
        await Promise.all([
          getModuleAssessment(params, moduleId),
          getModuleAssessmentCurrent(params, moduleId),
          getModuleAssessmentHistory(params, moduleId),
          getLearningOverview(
            centerSlug,
            courseSlug,
            undefined,
            "student",
          ).catch(() => null),
        ]);
      setAssessment(assessmentResult.assessment);
      setAttempt(currentResult.active_attempt);
      setRemaining(currentResult.attempts_remaining);
      setHistory(historyResult);
      setOverview(overviewResult);
      if (currentResult.active_attempt)
        setAnswers(
          Object.fromEntries(
            currentResult.active_attempt.questions.map((question) => [
              question.id,
              {
                question_id: question.id,
                selected_option_id: question.selected_option_id,
                selected_option_ids: question.selected_option_ids ?? [],
                text_answer: question.text_answer ?? "",
                blank_answers: question.blank_answers ?? {},
              },
            ]),
          ),
        );
    } catch (cause) {
      setError(
        cause instanceof LearningApiError && cause.status === 409
          ? "This assessment is locked. Complete the earlier learning content first."
          : cause instanceof LearningApiError && cause.status === 404
            ? "This assessment is not available."
            : "Unable to load this assessment. Please try again.",
      );
    } finally {
      setLoading(false);
    }
  }, [centerSlug, courseSlug, params, moduleId]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void load();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  const start = async () => {
    setBusy(true);
    setError("");
    try {
      const next = await startModuleAssessment(params, moduleId);
      setAttempt(next);
      setAnswers(
        Object.fromEntries(
          next.questions.map((question) => [
            question.id,
            {
              question_id: question.id,
              selected_option_id: question.selected_option_id,
              selected_option_ids: question.selected_option_ids ?? [],
              text_answer: question.text_answer ?? "",
              blank_answers: question.blank_answers ?? {},
            },
          ]),
        ),
      );
      const state = await getModuleAssessmentCurrent(params, moduleId);
      setRemaining(state.attempts_remaining);
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Unable to start the attempt.",
      );
    } finally {
      setBusy(false);
    }
  };

  const answerFor = (questionId: number): ModuleAssessmentAnswerPayload =>
    answers[questionId] ?? { question_id: questionId };
  const updateAnswer = (
    questionId: number,
    update: Partial<ModuleAssessmentAnswerPayload>,
  ) =>
    setAnswers((current) => ({
      ...current,
      [questionId]: {
        ...answerFor(questionId),
        question_id: questionId,
        ...update,
      },
    }));

  const save = async () => {
    if (!attempt) return;
    setBusy(true);
    setError("");
    try {
      setAttempt(
        await saveModuleAssessmentAnswers(
          params,
          moduleId,
          Object.values(answers),
        ),
      );
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Unable to save answers.",
      );
    } finally {
      setBusy(false);
    }
  };

  const submit = async () => {
    if (
      !attempt ||
      !window.confirm(
        "Submit your answers for grading? You cannot change them afterward.",
      )
    )
      return;
    setBusy(true);
    setError("");
    try {
      setAttempt(
        await submitModuleAssessment(params, moduleId, Object.values(answers)),
      );
      const [currentResult, historyResult, overviewResult] = await Promise.all([
        getModuleAssessmentCurrent(params, moduleId),
        getModuleAssessmentHistory(params, moduleId),
        getLearningOverview(centerSlug, courseSlug, undefined, "student").catch(
          () => null,
        ),
      ]);
      setRemaining(currentResult.attempts_remaining);
      setHistory(historyResult);
      setOverview(overviewResult);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Unable to submit this attempt.",
      );
    } finally {
      setBusy(false);
    }
  };

  if (loading)
    return (
      <main className="mx-auto max-w-3xl p-8 text-sm text-slate-600">
        Loading assessment…
      </main>
    );
  if (error && !assessment)
    return (
      <main className="mx-auto max-w-3xl p-8">
        <p
          role="alert"
          className="rounded-xl bg-amber-50 p-5 text-sm text-amber-900"
        >
          {error}
        </p>
        <button
          onClick={() => void load()}
          className="mt-4 rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white"
        >
          Try again
        </button>
      </main>
    );
  if (!assessment) return null;
  const revision = assessment.revision;
  const questions = attempt?.questions ?? revision.questions;
  const courseBase = `/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`;
  const finalExam = overview?.final_exam ?? null;
  const continueTarget = overview?.continue_target ?? null;
  const nextStep =
    continueTarget?.type === "lesson"
      ? {
          href: `${courseBase}/lessons/${continueTarget.lesson_id}`,
          label: "Continue to next lesson →",
        }
      : continueTarget?.type === "assessment" &&
          continueTarget.module_id !== moduleId
        ? {
            href: `${courseBase}/modules/${continueTarget.module_id}/assessment`,
            label: "Next module assessment →",
          }
        : continueTarget?.type === "final_exam" ||
            (finalExam &&
              finalExam.status !== "locked" &&
              finalExam.status !== "unavailable")
          ? {
              href: `${courseBase}/final-exam`,
              label:
                finalExam?.status === "in_progress"
                  ? "Resume Final Exam →"
                  : finalExam?.status === "passed"
                    ? "View Final Exam & Certificate →"
                    : "Go to Final Exam →",
            }
          : null;
  const canAdvance = Boolean(
    attempt?.result?.passed ||
    history.some((item) => item.result?.passed) ||
    (attempt?.status === "graded" && nextStep !== null),
  );

  return (
    <main className="mx-auto max-w-3xl space-y-6 p-5 sm:p-8">
      <nav
        aria-label="Assessment navigation"
        className="flex flex-wrap items-center justify-between gap-3"
      >
        <Link href={courseBase} className="text-sm font-bold text-[#0e8988]">
          ← Back to course
        </Link>
        {canAdvance && nextStep && (
          <Link
            href={nextStep.href}
            className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white transition hover:bg-[#123b64]"
          >
            {nextStep.label}
          </Link>
        )}
      </nav>
      <header className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <p className="text-xs font-bold uppercase tracking-wider text-[#0e8988]">
          Module final assessment · Version {revision.version_number}
        </p>
        <h1 className="mt-2 text-2xl font-black text-[#102b4c]">
          {revision.title}
        </h1>
        {revision.instructions && (
          <p className="mt-3 whitespace-pre-line text-sm leading-6 text-slate-600">
            {revision.instructions}
          </p>
        )}
        <p className="mt-4 text-xs text-slate-500">
          {revision.questions.length} questions · Passing score{" "}
          {revision.passing_score}% ·{" "}
          {remaining === null
            ? "Unlimited attempts"
            : `${remaining} attempts remaining`}
        </p>
      </header>
      {error && (
        <p
          role="alert"
          className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800"
        >
          {error}
        </p>
      )}
      {attempt?.status === "graded" && attempt.result && (
        <section
          aria-live="polite"
          className={`rounded-2xl p-5 ${attempt.result.passed ? "bg-emerald-50 text-emerald-900" : "bg-amber-50 text-amber-900"}`}
        >
          <h2 className="text-lg font-black">
            {attempt.result.passed
              ? "Assessment passed"
              : "Assessment not passed"}
          </h2>
          <p className="mt-2 text-sm">
            {attempt.result.percentage !== null
              ? `${attempt.result.percentage}%`
              : "Result recorded"}
            {attempt.result.score !== null && attempt.result.max_score !== null
              ? ` · ${attempt.result.score}/${attempt.result.max_score}`
              : ""}
          </p>
          {attempt.result.attempts_remaining !== null && (
            <p className="mt-1 text-sm">
              {attempt.result.attempts_remaining} attempts remaining
            </p>
          )}
          {attempt.result.passed && nextStep && (
            <Link
              href={nextStep.href}
              className="mt-4 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white transition hover:bg-[#123b64]"
            >
              {nextStep.label}
            </Link>
          )}
        </section>
      )}
      {!attempt ? (
        <section className="rounded-2xl border border-slate-200 bg-white p-6">
          <h2 className="font-bold text-[#102b4c]">Ready when you are</h2>
          <p className="mt-2 text-sm text-slate-600">
            Your answers are graded by the course service when you submit.
          </p>
          <button
            type="button"
            disabled={busy || remaining === 0}
            onClick={() => void start()}
            className="mt-5 rounded-lg bg-[#0e8988] px-5 py-3 text-sm font-bold text-white disabled:opacity-50"
          >
            {busy ? "Starting…" : "Start assessment"}
          </button>
          {remaining === 0 && (
            <p className="mt-3 text-sm text-rose-700">
              No attempts remain for this version.
            </p>
          )}
        </section>
      ) : (
        <>
          {questions.map((question, index) => (
            <article
              key={question.id}
              className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5"
            >
              <h2 className="font-bold text-[#102b4c]">
                {index + 1}. {question.prompt}
                <span className="ml-2 text-xs font-normal text-slate-500">
                  {question.points} points
                </span>
              </h2>
              {question.question_type === "single_choice" ||
              question.question_type === "true_false" ? (
                question.options.map((option) => (
                  <label
                    key={option.id}
                    className="flex cursor-pointer items-center gap-3 rounded-lg bg-slate-50 p-3 text-sm"
                  >
                    <input
                      type="radio"
                      name={`q-${question.id}`}
                      disabled={attempt.status !== "in_progress"}
                      checked={
                        answerFor(question.id).selected_option_id === option.id
                      }
                      onChange={() =>
                        updateAnswer(question.id, {
                          selected_option_id: option.id,
                        })
                      }
                    />
                    {option.option_text}
                  </label>
                ))
              ) : question.question_type === "multiple_select" ? (
                question.options.map((option) => {
                  const selected =
                    answerFor(question.id).selected_option_ids ?? [];
                  return (
                    <label
                      key={option.id}
                      className="flex cursor-pointer items-center gap-3 rounded-lg bg-slate-50 p-3 text-sm"
                    >
                      <input
                        type="checkbox"
                        disabled={attempt.status !== "in_progress"}
                        checked={selected.includes(option.id)}
                        onChange={(event) =>
                          updateAnswer(question.id, {
                            selected_option_ids: event.target.checked
                              ? [...selected, option.id]
                              : selected.filter((id) => id !== option.id),
                          })
                        }
                      />
                      {option.option_text}
                    </label>
                  );
                })
              ) : question.question_type === "fill_in_the_blanks" ? (
                <div className="space-y-2">
                  {(question.blank_ids ?? []).map((blankId) => (
                    <label
                      key={blankId}
                      className="block text-xs font-semibold text-slate-600"
                    >
                      Answer for blank {blankId}
                      <input
                        disabled={attempt.status !== "in_progress"}
                        value={
                          answerFor(question.id).blank_answers?.[blankId] ?? ""
                        }
                        onChange={(event) =>
                          updateAnswer(question.id, {
                            blank_answers: {
                              ...(answerFor(question.id).blank_answers ?? {}),
                              [blankId]: event.target.value,
                            },
                          })
                        }
                        className="mt-1 w-full rounded-lg border border-slate-200 p-3 text-sm"
                      />
                    </label>
                  ))}
                </div>
              ) : (
                <textarea
                  disabled={attempt.status !== "in_progress"}
                  value={answerFor(question.id).text_answer ?? ""}
                  onChange={(event) =>
                    updateAnswer(question.id, {
                      text_answer: event.target.value,
                    })
                  }
                  rows={3}
                  className="w-full rounded-lg border border-slate-200 p-3 text-sm"
                  placeholder="Your answer"
                />
              )}
            </article>
          ))}
          {attempt.status === "in_progress" && (
            <div className="flex flex-wrap gap-3">
              <button
                type="button"
                disabled={busy}
                onClick={() => void save()}
                className="rounded-lg border border-slate-300 px-4 py-3 text-sm font-bold text-slate-700"
              >
                {busy ? "Saving…" : "Save answers"}
              </button>
              <button
                type="button"
                disabled={busy}
                onClick={() => void submit()}
                className="rounded-lg bg-[#092443] px-5 py-3 text-sm font-bold text-white"
              >
                {busy ? "Submitting…" : "Submit for grading"}
              </button>
            </div>
          )}
        </>
      )}
      {history.length > 0 && (
        <section className="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 className="font-black text-[#102b4c]">Attempt history</h2>
          <ul className="mt-3 space-y-2 text-sm text-slate-600">
            {history.map((item) => (
              <li key={item.id}>
                Attempt {item.attempt_number}:{" "}
                {item.result?.passed ? "Passed" : "Not passed"}
                {item.result?.percentage !== null &&
                item.result?.percentage !== undefined
                  ? ` · ${item.result.percentage}%`
                  : ""}
              </li>
            ))}
          </ul>
        </section>
      )}
    </main>
  );
}
