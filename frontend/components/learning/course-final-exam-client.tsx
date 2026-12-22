"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  getCourseFinalExamAttemptStatus, getCourseFinalExamHistory, getCourseFinalExamStatus, saveCourseFinalExamAnswers,
  startCourseFinalExam, submitCourseFinalExam,
  type CourseFinalExamHistoryItem, type CourseFinalExamStatus, type ExerciseAttemptData, type LearningExercise,
  type SaveAttemptAnswerPayload,
} from "@/lib/learning";
import { downloadCourseCertificate } from "@/lib/course-final-exam";
import { answersFromAttempt, attemptAnswerPayload, getQuestionCompletionStatus, type AnswerValue } from "./exercise-attempt-utils";
import { ExerciseAttemptRunner } from "./exercise-attempt-runner";
import { DebouncedAutosave, type AutosaveState } from "./course-final-exam-autosave.mjs";
import { submissionRecoveryState } from "./course-final-exam-submission-recovery.mjs";
import {
  selectCurrentRevisionResult,
  activeAttemptRevisionNotice,
} from "./course-final-exam-view-state.mjs";
import type { QuestionResponseValue } from "./question-response-renderer";

type AutosavePayload = { attemptId: number; answers: SaveAttemptAnswerPayload[] };

export default function CourseFinalExamClient({ centerSlug, courseSlug, locale = "en" }: {
  centerSlug: string; courseSlug: string; locale?: "en" | "fr";
}) {
  const french = locale === "fr";
  const tr = useCallback((english: string, francais: string) => french ? francais : english, [french]);
  const params = useMemo(() => ({ centerSlug, courseSlug }), [centerSlug, courseSlug]);
  const paramsRef = useRef(params);
  const [state, setState] = useState<CourseFinalExamStatus | null>(null);
  const [history, setHistory] = useState<CourseFinalExamHistoryItem[]>([]);
  const [attempt, setAttempt] = useState<ExerciseAttemptData | null>(null);
  const attemptRef = useRef<ExerciseAttemptData | null>(null);
  const [answers, setAnswers] = useState<Record<number, AnswerValue>>({});
  const answersRef = useRef<Record<number, AnswerValue>>({});
  const [questionIndex, setQuestionIndex] = useState(0);
  const [loading, setLoading] = useState(true);
  const [isStarting, setIsStarting] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const isSubmittingRef = useRef(false);
  const [autosaveState, setAutosaveState] = useState<AutosaveState>("saved");
  const [error, setError] = useState("");
  const [saveError, setSaveError] = useState("");
  const [downloadError, setDownloadError] = useState("");
  const autosaveRef = useRef<DebouncedAutosave<AutosavePayload> | null>(null);
  const runnerSectionRef = useRef<HTMLElement | null>(null);

  useEffect(() => {
    const autosave = new DebouncedAutosave<AutosavePayload>(async ({ attemptId, answers: payload }) => {
      if (!isSubmittingRef.current) {
        await saveCourseFinalExamAnswers(paramsRef.current, attemptId, payload);
      }
    }, (next) => {
      setAutosaveState(next);
      setSaveError(next === "error" ? tr("Unable to save answers.", "Impossible d'enregistrer les réponses.") : "");
    });
    autosaveRef.current = autosave;
    return () => {
      autosave.dispose();
      if (autosaveRef.current === autosave) autosaveRef.current = null;
    };
  }, [tr]);

  useEffect(() => { paramsRef.current = params; }, [params]);

  const installAttempt = useCallback((next: ExerciseAttemptData) => {
    const restored = answersFromAttempt(next.questions);
    attemptRef.current = next;
    answersRef.current = restored;
    setAttempt(next);
    setAnswers(restored);
    setQuestionIndex(0);
    setAutosaveState("saved");
    setSaveError("");
  }, [setAttempt, setAnswers, setQuestionIndex, setAutosaveState, setSaveError]);

  const refresh = useCallback(async () => {
    const [next, nextHistory] = await Promise.all([
      getCourseFinalExamStatus(paramsRef.current),
      getCourseFinalExamHistory(paramsRef.current),
    ]);
    setState(next);
    setHistory(nextHistory);
    if (next.active_attempt) {
      if (attemptRef.current?.id !== next.active_attempt.id) installAttempt(next.active_attempt);
    } else if (attemptRef.current?.status === "in_progress") {
      attemptRef.current = null;
      setAttempt(null);
      answersRef.current = {};
      setAnswers({});
    }
  }, [installAttempt]);

  useEffect(() => {
    let mounted = true;
    void Promise.all([getCourseFinalExamStatus(params), getCourseFinalExamHistory(params)])
      .then(([next, nextHistory]) => {
        if (!mounted) return;
        setState(next);
        setHistory(nextHistory);
        if (next.active_attempt) installAttempt(next.active_attempt);
      })
      .catch((cause: unknown) => {
        if (mounted) setError(cause instanceof Error ? cause.message : tr("Could not load the final exam.", "Impossible de charger l'examen final."));
      })
      .finally(() => { if (mounted) setLoading(false); });
    return () => { mounted = false; };
  }, [params, installAttempt, tr]);

  const start = async () => {
    if (isStarting || isSubmittingRef.current) return;
    setIsStarting(true); setError("");
    try {
      const next = await startCourseFinalExam(paramsRef.current);
      installAttempt(next);
      await refresh();
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not start the exam.", "Impossible de commencer l'examen.")); }
    finally { setIsStarting(false); }
  };

  const handleResponse = (question: ExerciseAttemptData["questions"][number], value: QuestionResponseValue) => {
    let next: AnswerValue;
    if (question.question_type === "fill_in_the_blanks") next = typeof value === "object" && value !== null && !Array.isArray(value) ? value : {};
    else if (question.question_type === "short_answer") next = typeof value === "string" ? value : "";
    else if (question.question_type === "multiple_select") next = Array.isArray(value) ? value.filter((id): id is number => typeof id === "number") : [];
    else next = typeof value === "number" ? value : null;
    const updated = { ...answersRef.current, [question.id]: next };
    answersRef.current = updated;
    setAnswers(updated);
    setSaveError("");
    setAutosaveState("unsaved");
    const active = attemptRef.current;
    if (active?.status === "in_progress") {
      autosaveRef.current?.schedule({ attemptId: active.id, answers: attemptAnswerPayload(active.questions, updated) });
    }
  };

  const retrySave = async () => {
    const active = attemptRef.current;
    if (!active || active.status !== "in_progress") return;
    setSaveError("");
    await autosaveRef.current?.retry({ attemptId: active.id, answers: attemptAnswerPayload(active.questions, answersRef.current) });
  };

  const submit = async () => {
    const active = attemptRef.current;
    if (!active || active.status !== "in_progress" || isSubmittingRef.current) return;
    isSubmittingRef.current = true;
    setIsSubmitting(true); setError("");
    try {
      await autosaveRef.current?.pauseForSubmit();
      const completePayload = attemptAnswerPayload(active.questions, answersRef.current);
      const result = await submitCourseFinalExam(paramsRef.current, active.id, completePayload);
      attemptRef.current = result.attempt;
      setAttempt(result.attempt);
      autosaveRef.current?.dispose();
      await refresh();
    } catch (cause) {
      const submitError = cause instanceof Error ? cause.message : tr("Could not submit the exam.", "Impossible de soumettre l'examen.");
      try {
        const exactAttempt = await getCourseFinalExamAttemptStatus(paramsRef.current, active.id);
        const recoveryState = submissionRecoveryState(exactAttempt);
        if (recoveryState === "graded") {
          installAttempt(exactAttempt);
          autosaveRef.current?.dispose();
          setError("");
          await refresh();
        } else if (recoveryState === "in_progress") {
          attemptRef.current = exactAttempt;
          setAttempt(exactAttempt);
          setError(submitError);
          autosaveRef.current?.resume();
          autosaveRef.current?.schedule({ attemptId: exactAttempt.id, answers: attemptAnswerPayload(exactAttempt.questions, answersRef.current) });
        } else {
          attemptRef.current = exactAttempt;
          setAttempt(exactAttempt);
          setError(tr("The server returned an unexpected attempt state. Your answers are still on this device; retry submission or reload the attempt status.", "Le serveur a renvoyé un état inattendu. Vos réponses restent sur cet appareil ; réessayez l'envoi ou rechargez l'état de la tentative."));
        }
      } catch {
        setError(tr("Submission could not be confirmed. Your answers remain on this device. Retry submission to the same attempt; a new attempt will not be started.", "La soumission n'a pas pu être confirmée. Vos réponses restent sur cet appareil. Réessayez l'envoi pour cette même tentative ; aucune nouvelle tentative ne sera créée."));
      }
    } finally {
      isSubmittingRef.current = false;
      setIsSubmitting(false);
    }
  };

  const manualSave = async () => {
    await autosaveRef.current?.flush();
  };

  const activeAttempt = attempt?.status === "in_progress" ? attempt : state?.active_attempt ?? null;
  const currentExercise: LearningExercise | null = state?.exam ? {
    id: state.exam.id, title: state.exam.title, instructions: state.exam.instructions, total_points: state.exam.total_points,
    passing_score: state.exam.passing_score, max_attempts: state.exam.max_attempts, sort_order: 0, status: "published", published_at: null,
    questions: state.exam.questions.map((question, sort_order) => ({
      id: question.id, question_type: question.question_type, prompt: question.prompt, points: question.points,
      sort_order, options: question.options.map((option, optionIndex) => ({ ...option, is_correct: false, sort_order: optionIndex })),
    })),
  } : null;
  const runnerExercise: LearningExercise | null = activeAttempt ? {
    id: activeAttempt.exercise_id,
    title: activeAttempt.exam_revision?.title ?? state?.exam?.title ?? tr("Course Final Exam", "Examen final du cours"),
    instructions: activeAttempt.exam_revision?.instructions ?? null,
    total_points: activeAttempt.questions.reduce((sum, question) => sum + Number(question.points_possible ?? 0), 0),
    passing_score: activeAttempt.passing_score ?? 70,
    max_attempts: activeAttempt.max_attempts_snapshot ?? null,
    sort_order: 0, status: "published", published_at: null,
    questions: activeAttempt.questions.map((question, sort_order) => ({
      id: question.id, question_type: question.question_type, prompt: question.prompt,
      points: Number(question.points_possible ?? 0), sort_order,
      options: question.options.map((option, optionIndex) => ({ id: option.id, option_text: option.option_text, is_correct: false, sort_order: optionIndex })),
    })),
  } : currentExercise;
  const answeredCount = activeAttempt ? activeAttempt.questions.filter((question) => getQuestionCompletionStatus(question, answers[question.id]) === "answered").length : 0;
  const resultAttempt = selectCurrentRevisionResult({
    localAttempt: attempt,
    history,
    publishedRevisionId: state?.published_revision_id ?? null,
    published: state?.availability.published ?? false,
  });
  const activeAttemptNotice = activeAttemptRevisionNotice({
    activeAttempt,
    availability: state?.availability ?? {
      enabled: false,
      published: false,
      published_revision_number: null,
    },
    publishedRevisionId: state?.published_revision_id ?? null,
  });
  const autosaveMessage = autosaveState === "saving" ? tr("Saving answers…", "Enregistrement des réponses…")
    : autosaveState === "saved" ? tr("Saved.", "Enregistrées.")
      : autosaveState === "unsaved" ? tr("Unsaved changes", "Modifications non enregistrées") : null;

  if (loading) return <main className="mx-auto max-w-4xl p-6"><div className="rounded-xl border bg-white p-8 text-sm text-slate-500">{tr("Loading final exam…", "Chargement de l'examen final…")}</div></main>;
  if (!state) return <main className="mx-auto max-w-4xl p-6"><section role="alert" className="rounded-xl border bg-white p-6 text-sm text-rose-800">{error || tr("Could not load this exam.", "Impossible de charger cet examen.")}</section></main>;

  return <main className="mx-auto min-h-screen max-w-5xl px-4 py-7 sm:px-6">
    <Link href={`/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`} className="text-sm font-bold text-teal-800">{tr("← Back to course", "← Retour au cours")}</Link>
    <div className="mt-4 flex flex-wrap gap-2 text-xs font-bold"><span className="rounded-full bg-slate-100 px-3 py-1">{tr("Availability", "Disponibilité")}: {state.availability.enabled ? tr("Enabled", "Activé") : tr("Disabled", "Désactivé")}</span><span className="rounded-full bg-slate-100 px-3 py-1">{state.availability.published ? tr("Published", "Publié") : tr("Unpublished", "Dépublié")}{state.availability.published_revision_number ? ` · v${state.availability.published_revision_number}` : ""}</span></div>
    {activeAttempt && (
      <div className="mt-3 rounded-xl border border-teal-200 bg-teal-50 p-3 text-sm">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <span className="font-semibold text-teal-900">
            {tr("Overall attempt", "Tentative globale")} #{activeAttempt.attempt_number}
            {" · "}
            {tr("Version", "Version")} {activeAttempt.exam_revision?.version_number ?? "—"}
          </span>

          <button
            type="button"
            onClick={() =>
              runnerSectionRef.current?.scrollIntoView({
                behavior: "smooth",
                block: "start",
              })
            }
            className="rounded-lg bg-teal-800 px-3 py-2 text-xs font-bold text-white"
          >
            {tr("Resume attempt", "Reprendre la tentative")}
          </button>
        </div>
      </div>
    )}

    {activeAttemptNotice === "newer_revision" && (
      <div
        role="status"
        className="mt-3 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900"
      >
        <p className="font-bold">
          {tr(
            "A newer exam version has been published.",
            "Une nouvelle version de l'examen a été publiée."
          )}
        </p>

        <p className="mt-1 leading-6">
          {tr(
            "Your current attempt remains attached to its original version. Finish this attempt before starting the new version.",
            "Votre tentative actuelle reste liée à sa version d'origine. Terminez cette tentative avant de commencer la nouvelle version."
          )}
        </p>

        <p className="mt-2 text-xs font-semibold">
          {tr(
            "Currently published version",
            "Version actuellement publiée"
          )}
          : v{state.availability.published_revision_number ?? "—"}
        </p>
      </div>
    )}

    {activeAttemptNotice === "unavailable" && (
      <div
        role="status"
        className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
      >
        <p className="font-bold">
          {tr(
            "The exam is unavailable for new attempts.",
            "L'examen n'est pas disponible pour de nouvelles tentatives."
          )}
        </p>

        <p className="mt-1 leading-6">
          {tr(
            "You can still complete the attempt you already started using its original exam version.",
            "Vous pouvez toujours terminer la tentative déjà commencée en utilisant sa version originale."
          )}
        </p>
      </div>
    )}
    {state.exam && <header className="my-5 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">{tr("Course Final Exam", "Examen final du cours")} · v{state.exam.version_number}</p><h1 className="mt-1 text-2xl font-black text-[#102b4c]">{state.exam.title}</h1>{state.exam.instructions && <p className="mt-2 text-sm leading-6 text-slate-600">{state.exam.instructions}</p>}<p className="mt-3 text-xs text-slate-500">{state.exam.questions.length} {tr("questions", "questions")} · {state.exam.total_points} {tr("points", "points")} · {tr("Passing score", "Score de réussite")} {state.exam.passing_score}%{state.attempts_remaining !== null ? ` · ${state.attempts_remaining} ${tr("attempts remaining", "tentatives restantes")}` : ""}</p></header>}
    {error && <div role="alert" className="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
    {downloadError && <div role="alert" className="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{downloadError}</div>}

    {!activeAttempt && state.exam && state.status !== "passed" && <section className="mb-5 rounded-2xl border bg-white p-6"><p className="text-sm text-slate-700">{state.status === "locked" ? state.reasons[0] : state.status === "attempts_exhausted" ? tr("No attempts remain for this version.", "Aucune tentative ne reste pour cette version.") : tr("You are ready to begin.", "Vous pouvez commencer.")}</p>{state.status === "available" && <button disabled={isStarting || isSubmitting} onClick={() => void start()} className="mt-4 rounded-lg bg-[#092443] px-5 py-3 text-sm font-bold text-white">{isStarting ? tr("Starting…", "Démarrage…") : tr("Start Final Exam", "Commencer l'examen final")}</button>}</section>}

    {activeAttempt && runnerExercise && <section ref={runnerSectionRef} className="mb-5"><div className="mb-3 flex flex-wrap items-center justify-between gap-2"><span className="text-xs font-semibold text-teal-800">{tr("Attempt", "Tentative")} #{activeAttempt.attempt_number} · {tr("Version", "Version")} {activeAttempt.exam_revision?.version_number ?? tr("Historical", "Historique")} · {activeAttempt.exam_revision?.title ?? tr("Historical version", "Version historique")}</span><span aria-live="polite" className="text-xs text-slate-600">{isSubmitting ? tr("Submitting…", "Soumission…") : autosaveMessage}</span></div>{saveError && <div role="alert" className="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800"><span>{tr("Unable to save — Retry", "Impossible d'enregistrer — Réessayer")}: {saveError}</span><button type="button" disabled={isSubmitting} onClick={() => void retrySave()} className="rounded border border-rose-300 px-3 py-1.5 font-bold">{tr("Retry", "Réessayer")}</button></div>}<ExerciseAttemptRunner mode="attempt" exercise={runnerExercise} activeAttempt={activeAttempt} currentQuestionIndex={questionIndex} answeredCount={answeredCount} selectedAnswers={answers} isSaving={autosaveState === "saving"} isSubmitting={isSubmitting} actionError={error || null} saveSuccessMessage={autosaveState === "saved" ? tr("Answers saved.", "Réponses enregistrées.") : null} saveError={saveError || null} navigateToQuestion={setQuestionIndex} handleStudentResponseChange={handleResponse} handleSaveAnswers={manualSave} handleSubmitAttempt={submit} /></section>}

    {resultAttempt && (
      <section className="mb-5 rounded-2xl border border-slate-200 bg-white p-5">
        <h2 className="text-lg font-black text-[#102b4c]">
          {tr("Current version result", "Résultat de la version actuelle")}
          {" · "}
          {resultAttempt.exam_revision?.title ?? ""}
          {" · v"}
          {resultAttempt.exam_revision?.version_number ?? "—"}
        </h2>
        <div className="mt-3 flex flex-wrap gap-4 text-sm text-slate-700">{resultAttempt.result_visibility?.show_score && resultAttempt.score !== null && <span>{tr("Score", "Score")}: {resultAttempt.score} / {resultAttempt.max_score}</span>}{resultAttempt.result_visibility?.show_percentage && resultAttempt.percentage !== null && <span>{resultAttempt.percentage}%</span>}{resultAttempt.result_visibility?.show_pass_fail && resultAttempt.passed !== null && <span>{resultAttempt.passed ? tr("Passed", "Réussi") : tr("Not passed", "Non réussi")}</span>}</div>
      </section>
    )}

    {state.certificate && <section className="mb-5 rounded-2xl border border-teal-200 bg-white p-5"><h2 className="font-black text-[#102b4c]">{tr("Certificate", "Certificat")} · {state.certificate.certificate_number}</h2><p className="mt-1 text-sm text-slate-700">{state.certificate.status === "issued" ? tr("Issued", "Délivré") : tr("Revoked", "Révoqué")} · {state.certificate.issued_at}</p>{state.certificate.status === "issued" && <button type="button" onClick={() => { setDownloadError(""); void downloadCourseCertificate(state.certificate!.download_url, `${state.certificate!.certificate_number}.pdf`).catch((cause: unknown) => setDownloadError(cause instanceof Error ? cause.message : tr("Could not download the certificate.", "Impossible de télécharger le certificat."))); }} className="mt-3 rounded-lg bg-[#0e8988] px-4 py-2.5 text-sm font-bold text-white">{tr("Download Certificate", "Télécharger le certificat")}</button>}</section>}

    {state.status === "unavailable" && !state.exam && !activeAttempt && history.length === 0 && <p className="mb-5 rounded-xl border bg-white p-5 text-sm text-slate-700">{tr("The final exam is not currently available.", "L'examen final n'est pas disponible actuellement.")}</p>}

    <section className="rounded-2xl border border-slate-200 bg-white p-5"><h2 className="text-lg font-black text-[#102b4c]">{tr("Attempt History", "Historique des tentatives")}</h2>{history.length === 0 ? <p className="mt-2 text-sm text-slate-600">{tr("No completed attempts yet.", "Aucune tentative terminée.")}</p> : <ol className="mt-3 divide-y divide-slate-100">{history.map((item) => <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 py-3 text-sm"><div><p className="font-bold text-slate-800">{tr("Overall attempt", "Tentative globale")} #{item.attempt_number} · {item.exam_revision?.title ?? tr("Historical version", "Version historique")} {item.exam_revision && <span className="font-normal text-slate-500">v{item.exam_revision.version_number}</span>}</p><p className="mt-1 text-xs text-slate-500">{item.submitted_at ? new Date(item.submitted_at).toLocaleString(french ? "fr-FR" : "en-US") : tr("Not submitted", "Non soumise")}</p></div><div className="flex flex-wrap gap-3 text-xs text-slate-700">{item.result_visibility?.show_score && item.score !== null && <span>{item.score} / {item.max_score}</span>}{item.result_visibility?.show_percentage && item.percentage !== null && <span>{item.percentage}%</span>}{item.result_visibility?.show_pass_fail && item.passed !== null && <span className={item.passed ? "font-bold text-emerald-700" : "font-bold text-amber-800"}>{item.passed ? tr("Passed", "Réussi") : tr("Not passed", "Non réussi")}</span>}</div></li>)}</ol>}</section>
  </main>;
}
