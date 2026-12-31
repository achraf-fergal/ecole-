"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";
import {
  archiveAdminModuleAssessment, getAdminModuleAssessment, getTeacherModuleAssessment,
  publishAdminModuleAssessment, publishTeacherModuleAssessment,
  saveAdminModuleAssessment, saveTeacherModuleAssessment,
  type AdminFullExercise, type AdminModuleAssessment, type AdminModuleAssessmentRevision,
  type SaveModuleAssessmentPayload,
} from "@/lib/admin-learning";
import { validateExerciseDraft, sumExercisePoints } from "@/lib/exercise-authoring.mjs";
import { toDraftQuestion, type DraftQuestion, type ExerciseDraft } from "../lesson-editor/exercise-builder-types";
import { ExerciseQuestionAuthoring } from "./exercise-question-authoring";

type Role = "admin" | "teacher";
function revisionDraft(revision: AdminModuleAssessmentRevision): ExerciseDraft {
  return {
    id: revision.id, title: revision.title, instructions: revision.instructions,
    total_points: revision.total_points, passing_score: revision.passing_score,
    max_attempts: revision.max_attempts, show_correct_answers_after_submission: false,
    sort_order: 0, status: revision.status === "published" ? "published" : "draft",
    published_at: revision.published_at,
    questions: revision.questions.map((question) => toDraftQuestion({
      ...question,
      answer_config: question.answer_config as AdminFullExercise["questions"][number]["answer_config"],
    } as AdminFullExercise["questions"][number])),
  };
}

export default function ModuleAssessmentWorkspace({ centerSlug, courseSlug, moduleId, role, returnHref }: {
  centerSlug: string; courseSlug: string; moduleId: number; role: Role; returnHref?: string;
}) {
  const searchParams = useSearchParams();
  const french = searchParams.get("locale") === "fr";
  const localeSuffix = searchParams.get("locale") ? `?locale=${encodeURIComponent(searchParams.get("locale")!)}` : "";
  const courseReturnHref = returnHref ?? `/${role === "admin" ? "admin/learning" : "teacher"}/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`;
  const tr = (en: string, fr: string) => french ? fr : en;
  const [assessment, setAssessment] = useState<AdminModuleAssessment | null>(null);
  const [draft, setDraft] = useState<ExerciseDraft | null>(null);
  const [dirty, setDirty] = useState(false);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const load = useCallback(async () => {
    setLoading(true); setError(null);
    try {
      const result = role === "admin"
        ? await getAdminModuleAssessment(centerSlug, courseSlug, moduleId)
        : await getTeacherModuleAssessment(centerSlug, courseSlug, moduleId);
      setAssessment(result);
      const active = result?.draft_revision ?? result?.published_revision;
      setDraft(active ? revisionDraft(active) : {
        id: 0, title: "", instructions: "", total_points: 0, passing_score: 70,
        max_attempts: null, show_correct_answers_after_submission: false, sort_order: 0,
        status: "draft", published_at: null, questions: [],
      });
      setDirty(false);
    } catch (cause) { setError(cause instanceof Error ? cause.message : (french ? "Impossible de charger l’évaluation." : "Could not load assessment.")); }
    finally { setLoading(false); }
  }, [role, centerSlug, courseSlug, moduleId, french]);
  useEffect(() => {
    const timer = window.setTimeout(() => { void load(); }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  const validation = draft ? validateExerciseDraft(draft) : null;
  const editable = assessment?.status !== "archived";
  const canPublish = Boolean(assessment?.draft_revision || dirty);
  const payload = (): SaveModuleAssessmentPayload => {
    if (!draft) throw new Error("Assessment draft is unavailable.");
    const issues = validateExerciseDraft(draft);
    if (!issues.valid) throw new Error(tr("Fix the question validation errors before saving.", "Corrigez les erreurs des questions avant d’enregistrer."));
    return {
      title: draft.title.trim(), instructions: draft.instructions?.trim() || null,
      passing_score: Number(draft.passing_score), max_attempts: draft.max_attempts === null ? null : Number(draft.max_attempts),
      questions: draft.questions.map((q) => ({
        question_type: q.question_type, prompt: q.prompt, explanation: q.explanation ?? null,
        answer_config: q.answer_config as Record<string, unknown> | null,
        points: Number(q.points ?? 1), options: q.options.map((o) => ({ option_text: o.option_text, is_correct: o.is_correct })),
      })),
    };
  };
  const save = async () => {
    if (!draft) return;
    setBusy(true); setError(null); setSaved(false);
    try {
      const result = role === "admin"
        ? await saveAdminModuleAssessment(centerSlug, courseSlug, moduleId, payload())
        : await saveTeacherModuleAssessment(centerSlug, courseSlug, moduleId, payload());
      setAssessment(result); setDraft(result.draft_revision ? revisionDraft(result.draft_revision) : draft); setDirty(false); setSaved(true);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not save assessment.", "Impossible d’enregistrer l’évaluation.")); }
    finally { setBusy(false); }
  };
  const publish = async () => {
    setBusy(true); setError(null);
    try {
      if (dirty) {
        const result = role === "admin" ? await saveAdminModuleAssessment(centerSlug, courseSlug, moduleId, payload()) : await saveTeacherModuleAssessment(centerSlug, courseSlug, moduleId, payload());
        setAssessment(result); setDraft(result.draft_revision ? revisionDraft(result.draft_revision) : draft); setDirty(false);
      }
      const published = role === "admin" ? await publishAdminModuleAssessment(centerSlug, courseSlug, moduleId) : await publishTeacherModuleAssessment(centerSlug, courseSlug, moduleId);
      setAssessment(published); setDraft(published.draft_revision ? revisionDraft(published.draft_revision) : published.published_revision ? revisionDraft(published.published_revision) : draft); setDirty(false);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not publish assessment.", "Impossible de publier l’évaluation.")); }
    finally { setBusy(false); }
  };
  const archive = async () => {
    if (role !== "admin" || !window.confirm(tr("Archive this module assessment?", "Archiver cette évaluation de module ?"))) return;
    setBusy(true); setError(null);
    try { await archiveAdminModuleAssessment(centerSlug, courseSlug, moduleId); await load(); }
    catch (cause) { setError(cause instanceof Error ? cause.message : "Could not archive assessment."); }
    finally { setBusy(false); }
  };
  const update = (patch: Partial<ExerciseDraft>) => setDraft((current) => current ? { ...current, ...patch } : current);

  return <main className="mx-auto max-w-6xl px-4 py-6 sm:px-6">
    <div className="mb-5"><Link href={`${courseReturnHref}${localeSuffix}`} className="text-xs font-bold text-teal-800">← {tr("Back to course", "Retour au cours")}</Link></div>
    <header className="mb-6 flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5">
      <div><p className="text-xs font-bold uppercase tracking-wider text-teal-800">{tr("Module workspace", "Espace du module")}</p><h1 className="mt-1 text-2xl font-black text-[#102b4c]">{tr("Module final assessment", "Évaluation finale du module")}</h1><p className="mt-1 text-sm text-slate-600">{tr("Build the assessment learners complete after finishing this module.", "Créez l’évaluation que les apprenants passent après ce module.")}</p></div>
      {assessment && <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold capitalize">{assessment.status}</span>}
    </header>
    {error && <div role="alert" className="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
    {loading || !draft ? <div className="rounded-xl border bg-white p-8 text-sm text-slate-500">{tr("Loading assessment…", "Chargement de l’évaluation…")}</div> : <div className="space-y-5">
      <section className="grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 md:grid-cols-2">
        <label className="text-xs font-bold text-slate-700">{tr("Assessment title", "Titre de l’évaluation")}<input value={draft.title} maxLength={255} disabled={!editable || busy} onChange={(e) => { update({ title: e.target.value }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm"/></label>
        <label className="text-xs font-bold text-slate-700">{tr("Passing score (%)", "Score de réussite (%)")}<input type="number" min={0} max={100} value={draft.passing_score} disabled={!editable || busy} onChange={(e) => { update({ passing_score: Number(e.target.value) }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm"/></label>
        <label className="text-xs font-bold text-slate-700">{tr("Maximum attempts", "Tentatives maximum")}<input type="number" min={1} value={draft.max_attempts ?? ""} placeholder={tr("Unlimited", "Illimitées")} disabled={!editable || busy} onChange={(e) => { update({ max_attempts: e.target.value ? Number(e.target.value) : null }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm"/></label>
        <label className="text-xs font-bold text-slate-700 md:col-span-2">{tr("Instructions", "Consignes")}<textarea rows={3} maxLength={10000} value={draft.instructions ?? ""} disabled={!editable || busy} onChange={(e) => { update({ instructions: e.target.value }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm"/></label>
        <p className="text-xs text-slate-600 md:col-span-2">{tr("Question points", "Points des questions")}: {sumExercisePoints(draft.questions)} · {tr("Questions", "Questions")}: {draft.questions.length}{validation && !validation.valid ? ` · ${Object.keys(validation.errors ?? {}).length} ${tr("validation issues", "erreurs de validation")}` : ""}</p>
      </section>
      <section className="rounded-2xl border border-slate-200 bg-white p-5"><ExerciseQuestionAuthoring questions={draft.questions} disabled={!editable || busy} previewTitle={draft.title} previewInstructions={draft.instructions ?? ""} passingScore={Number(draft.passing_score)} onChange={(questions: DraftQuestion[]) => { update({ questions }); setDirty(true); }}/></section>
      <footer className="sticky bottom-3 flex flex-wrap justify-between gap-3 rounded-2xl border border-slate-200 bg-white/95 p-4 shadow-lg backdrop-blur"><div className="self-center text-xs text-slate-600">{saved ? tr("Saved", "Enregistré") : dirty ? tr("Unsaved changes", "Modifications non enregistrées") : tr("All changes saved", "Toutes les modifications sont enregistrées")}</div><div className="flex flex-wrap gap-2">{role === "admin" && assessment && assessment.status !== "archived" && <button disabled={busy} onClick={() => void archive()} className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700 disabled:opacity-50">{tr("Archive", "Archiver")}</button>}<button type="button" disabled={busy || !editable || !dirty} onClick={() => void save()} className="rounded-lg border border-teal-300 px-4 py-2 text-xs font-bold text-teal-900 disabled:opacity-50">{busy ? tr("Saving…", "Enregistrement…") : tr("Save draft", "Enregistrer le brouillon")}</button><button type="button" disabled={busy || !editable || !canPublish || !draft.questions.length || !validation?.valid} onClick={() => void publish()} className="rounded-lg bg-[#0e8988] px-4 py-2 text-xs font-bold text-white disabled:opacity-50">{tr("Publish", "Publier")}</button></div></footer>
    </div>}
  </main>;
}
