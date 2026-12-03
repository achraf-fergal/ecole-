"use client";

import Link from "next/link";
import Image from "next/image";
import { useCallback, useEffect, useRef, useState } from "react";
import { useSearchParams } from "next/navigation";
import { ExerciseQuestionAuthoring } from "@/components/admin/module-assessment/exercise-question-authoring";
import { saveBeforePublish } from "./publish-flow.mjs";
import { toDraftQuestion, type DraftQuestion, type ExerciseDraft } from "@/components/admin/lesson-editor/exercise-builder-types";
import type { AdminFullExercise } from "@/lib/admin-learning";
import {
  getCourseCertificateSettings, getCourseFinalExam, publishCourseFinalExam,
  saveCourseCertificateSettings, saveCourseFinalExam, unpublishCourseFinalExam,
  type CourseCertificateSettings, type CourseFinalExam,
} from "@/lib/course-final-exam";

type Role = "admin" | "teacher";

const DEFAULT_RESULT_SETTINGS = {
  show_score: true, show_percentage: true, show_pass_fail: true, show_question_results: true,
  show_student_answers: true, show_correct_answers: false, show_explanations: false,
  show_points_per_question: true, release_timing: "immediately" as const,
};

function toDraft(exam: CourseFinalExam | null): ExerciseDraft {
  return {
    id: exam?.id ?? 0, title: exam?.title ?? "", instructions: exam?.instructions ?? "",
    total_points: exam?.total_points ?? 0, passing_score: exam?.passing_score ?? 70,
    max_attempts: exam?.max_attempts ?? null, show_correct_answers_after_submission: false,
    result_settings: exam?.result_settings ?? DEFAULT_RESULT_SETTINGS,
    sort_order: 0, status: exam?.status ?? "draft", published_at: exam?.published_at ?? null,
    questions: exam?.questions.map((question) => toDraftQuestion(question as AdminFullExercise["questions"][number])) ?? [],
  };
}

export default function CourseFinalExamWorkspace({ centerSlug, courseSlug, role }: {
  centerSlug: string; courseSlug: string; role: Role;
}) {
  const searchParams = useSearchParams();
  const french = searchParams.get("locale") === "fr";
  const localeSuffix = french ? "?locale=fr" : "";
  const tr = useCallback((english: string, francais: string) => french ? francais : english, [french]);
  const [exam, setExam] = useState<CourseFinalExam | null>(null);
  const [courseMeta, setCourseMeta] = useState<{ title: string; center_name: string; center_logo_url: string | null }>({ title: "", center_name: "", center_logo_url: null });
  const [draft, setDraft] = useState<ExerciseDraft | null>(null);
  const [certificate, setCertificate] = useState<CourseCertificateSettings>({
    certificate_enabled: false, certificate_title: "", certificate_statement: "",
    certificate_signatory_name: "", certificate_signatory_title: "",
  });
  const [dirty, setDirty] = useState(false);
  const [certificateDirty, setCertificateDirty] = useState(false);
  const [loading, setLoading] = useState(true);
  const [savingExam, setSavingExam] = useState(false);
  const [publishing, setPublishing] = useState(false);
  const [savingCertificate, setSavingCertificate] = useState(false);
  const [unpublishing, setUnpublishing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const saveLock = useRef(false);
  const publishLock = useRef(false);
  const certificateLock = useRef(false);
  const unpublishLock = useRef(false);
  const busy = savingExam || publishing || savingCertificate || unpublishing;

  const load = useCallback(async () => {
    setLoading(true); setError(null);
    try {
      const [workspaceResult, certificateResult] = await Promise.all([
        getCourseFinalExam(centerSlug, courseSlug, role),
        role === "admin" ? getCourseCertificateSettings(centerSlug, courseSlug) : Promise.resolve({
          certificate_enabled: false, certificate_title: "", certificate_statement: "",
          certificate_signatory_name: "", certificate_signatory_title: "",
        }),
      ]);
      setExam(workspaceResult.exam); setCourseMeta(workspaceResult.course); setDraft(toDraft(workspaceResult.exam)); setCertificate(certificateResult);
      setDirty(false); setCertificateDirty(false);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not load course settings.", "Impossible de charger les paramètres du cours.")); }
    finally { setLoading(false); }
  }, [centerSlug, courseSlug, role, tr]);

  useEffect(() => {
    if (!dirty && !certificateDirty) return;
    const warn = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ""; };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty, certificateDirty]);

  useEffect(() => { const timer = window.setTimeout(() => void load(), 0); return () => window.clearTimeout(timer); }, [load]);

  const updateDraft = (patch: Partial<ExerciseDraft>) => setDraft((current) => current ? { ...current, ...patch } : current);
  const updateCertificate = (patch: Partial<CourseCertificateSettings>) => setCertificate((current) => ({ ...current, ...patch }));
  const saveExam = async (): Promise<CourseFinalExam | null> => {
    if (!draft || saveLock.current) return null;
    saveLock.current = true; setSavingExam(true); setError(null); setSaved(false);
    try {
      const result = await saveCourseFinalExam(centerSlug, courseSlug, role, {
        enabled: Boolean(exam?.enabled), title: draft.title.trim(), instructions: draft.instructions?.trim() || null,
        passing_score: Number(draft.passing_score), max_attempts: draft.max_attempts === null ? null : Number(draft.max_attempts),
        result_settings: draft.result_settings ?? DEFAULT_RESULT_SETTINGS,
        questions: draft.questions.map((question, index) => ({
          ...(question.id ? { id: question.id } : {}), prompt: question.prompt, question_type: question.question_type,
          answer_config: question.answer_config as CourseFinalExam["questions"][number]["answer_config"],
          explanation: question.explanation ?? null, points: Number(question.points ?? 1), sort_order: index,
          options: question.options.map((option, sort_order) => ({
            ...(option.id ? { id: option.id } : {}), option_text: option.option_text, is_correct: option.is_correct, sort_order,
          })),
        })),
      });
      setExam(result); setDraft(toDraft(result)); setDirty(false); setSaved(true);
      return result;
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not save final exam.", "Impossible d'enregistrer l'examen final.")); throw cause; }
    finally { saveLock.current = false; setSavingExam(false); }
  };

  const publish = async () => {
    if (publishLock.current) return;
    publishLock.current = true; setPublishing(true); setError(null);
    try {
      const result = await saveBeforePublish({
        dirty, hasDraft: Boolean(exam?.has_draft), save: saveExam,
        publish: () => publishCourseFinalExam(centerSlug, courseSlug, role),
      });
      setExam(result); setDraft(toDraft(result)); setDirty(false); setSaved(true);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not publish final exam.", "Impossible de publier l'examen final.")); }
    finally { publishLock.current = false; setPublishing(false); }
  };

  const toggleEnabled = async (enabled: boolean) => {
    if (!draft) return;
    if (saveLock.current) return;
    saveLock.current = true; setSavingExam(true); setError(null);
    try {
      const result = await saveCourseFinalExam(centerSlug, courseSlug, role, {
        enabled, title: draft.title.trim() || tr("Course final exam", "Examen final du cours"),
        instructions: draft.instructions?.trim() || null, passing_score: Number(draft.passing_score),
        max_attempts: draft.max_attempts, result_settings: draft.result_settings ?? DEFAULT_RESULT_SETTINGS,
        questions: draft.questions.map((question, index) => ({
          ...(question.id ? { id: question.id } : {}), prompt: question.prompt, question_type: question.question_type,
          answer_config: question.answer_config as CourseFinalExam["questions"][number]["answer_config"],
          explanation: question.explanation ?? null, points: Number(question.points ?? 1), sort_order: index,
          options: question.options.map((option, sort_order) => ({
            ...(option.id ? { id: option.id } : {}), option_text: option.option_text, is_correct: option.is_correct, sort_order,
          })),
        })),
      });
      setExam(result); setDraft(toDraft(result)); setDirty(false);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not update exam availability.", "Impossible de modifier la disponibilité.")); }
    finally { saveLock.current = false; setSavingExam(false); }
  };

  const saveCertificate = async () => {
    if (role !== "admin" || certificateLock.current) return;
    certificateLock.current = true; setSavingCertificate(true); setError(null);
    try {
      setCertificate(await saveCourseCertificateSettings(centerSlug, courseSlug, certificate));
      setCertificateDirty(false);
    } catch (cause) { setError(cause instanceof Error ? cause.message : tr("Could not save certificate settings.", "Impossible d'enregistrer les paramètres du certificat.")); }
    finally { certificateLock.current = false; setSavingCertificate(false); }
  };

  const statusLabel = exam?.status === "published" ? tr("Published", "Publié") : tr("Draft", "Brouillon");
  return <main className="mx-auto max-w-6xl px-4 py-6 sm:px-6">
    <div className="mb-5"><Link href={`/${role === "admin" ? "admin/learning" : "teacher"}/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}${localeSuffix}`} onClick={(event) => { if ((dirty || certificateDirty) && !window.confirm(tr("You have unsaved changes. Leave this page?", "Des modifications ne sont pas enregistrées. Quitter cette page ?"))) event.preventDefault(); }} className="text-xs font-bold text-teal-800">← {tr("Back to course", "Retour au cours")}</Link></div>
    <header className="mb-6 flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5">
      <div><p className="text-xs font-bold uppercase tracking-wider text-teal-800">{tr("Course assessment", "Évaluation du cours")}</p><h1 className="mt-1 text-2xl font-black text-[#102b4c]">{tr("Final Exam", "Examen final")}</h1><p className="mt-1 text-sm text-slate-600">{tr("This exam belongs to the whole course and unlocks after required lessons and module assessments are complete.", "Cet examen concerne tout le cours et se déverrouille après les leçons et évaluations de module requises.")}</p></div>
      <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold">{statusLabel}</span>
    </header>
    {error && <div role="alert" className="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
    {loading || !draft ? <div className="rounded-xl border bg-white p-8 text-sm text-slate-500">{tr("Loading final exam…", "Chargement de l'examen final…")}</div> : <div className="space-y-5">
      <section className="grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 md:grid-cols-2">
        <label className="flex items-center gap-3 text-sm font-bold text-slate-800 md:col-span-2"><input type="checkbox" checked={Boolean(exam?.enabled)} disabled={busy} onChange={(event) => void toggleEnabled(event.target.checked)} />{tr("Enable this course final exam for students", "Activer cet examen final pour les étudiants")}</label>
        <label className="text-xs font-bold text-slate-700">{tr("Exam title", "Titre de l'examen")}<input value={draft.title} maxLength={255} disabled={busy} onChange={(event) => { updateDraft({ title: event.target.value }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm" /></label>
        <label className="text-xs font-bold text-slate-700">{tr("Passing score (%)", "Score de réussite (%)")}<input type="number" min={0} max={100} value={draft.passing_score} disabled={busy} onChange={(event) => { updateDraft({ passing_score: Number(event.target.value) }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm" /></label>
        <label className="text-xs font-bold text-slate-700">{tr("Maximum attempts", "Nombre maximal de tentatives")}<input type="number" min={1} value={draft.max_attempts ?? ""} placeholder={tr("Unlimited", "Illimitées")} disabled={busy} onChange={(event) => { updateDraft({ max_attempts: event.target.value ? Number(event.target.value) : null }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm" /></label>
        <label className="text-xs font-bold text-slate-700 md:col-span-2">{tr("Instructions", "Consignes")}<textarea rows={3} maxLength={10000} value={draft.instructions ?? ""} disabled={busy} onChange={(event) => { updateDraft({ instructions: event.target.value }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 p-2.5 text-sm" /></label>
        <p className="text-xs text-slate-600 md:col-span-2">{tr("Question total", "Total des points")}: {draft.questions.reduce((sum, question) => sum + Number(question.points ?? 0), 0)}</p>
      </section>
      <section className="rounded-2xl border border-slate-200 bg-white p-5"><ExerciseQuestionAuthoring questions={draft.questions as DraftQuestion[]} disabled={busy} previewTitle={draft.title} previewInstructions={draft.instructions ?? ""} passingScore={Number(draft.passing_score)} onChange={(questions) => { updateDraft({ questions }); setDirty(true); }} /></section>
      <section className="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 className="text-lg font-black text-[#102b4c]">{tr("Result visibility", "Visibilité des résultats")}</h2>
        <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {([
            ["show_score", tr("Show score", "Afficher le score")],
            ["show_percentage", tr("Show percentage", "Afficher le pourcentage")],
            ["show_pass_fail", tr("Show pass/fail", "Afficher la réussite")],
            ["show_question_results", tr("Show question results", "Afficher les résultats par question")],
            ["show_student_answers", tr("Show student answers", "Afficher les réponses de l'étudiant")],
            ["show_correct_answers", tr("Show correct answers", "Afficher les bonnes réponses")],
            ["show_explanations", tr("Show explanations", "Afficher les explications")],
            ["show_points_per_question", tr("Show points per question", "Afficher les points par question")],
          ] as const).map(([key, label]) => <label key={key} className="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" checked={Boolean((draft.result_settings ?? DEFAULT_RESULT_SETTINGS)[key])} disabled={busy} onChange={(event) => { updateDraft({ result_settings: { ...(draft.result_settings ?? DEFAULT_RESULT_SETTINGS), [key]: event.target.checked } }); setDirty(true); }} />{label}</label>)}
        </div>
        <label className="mt-4 block max-w-sm text-xs font-bold text-slate-700">{tr("Release results", "Publication des résultats")}<select value={(draft.result_settings ?? DEFAULT_RESULT_SETTINGS).release_timing} disabled={busy} onChange={(event) => { updateDraft({ result_settings: { ...(draft.result_settings ?? DEFAULT_RESULT_SETTINGS), release_timing: event.target.value as "immediately" | "after_final_attempt" } }); setDirty(true); }} className="mt-1 w-full rounded-lg border border-slate-300 bg-white p-2.5 text-sm"><option value="immediately">{tr("Immediately", "Immédiatement")}</option><option value="after_final_attempt">{tr("After the final attempt", "Après la dernière tentative")}</option></select></label>
      </section>
      {role === "admin" && <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5">
        <div><h2 className="text-lg font-black text-[#102b4c]">{tr("Optional certificate", "Certificat facultatif")}</h2><p className="mt-1 text-sm text-slate-600">{tr("Automatically issued after course requirements are complete and a student passes this exam.", "Émis automatiquement après les exigences du cours et la réussite de cet examen.")}</p></div>
        <label className="flex items-center gap-3 text-sm font-bold"><input type="checkbox" checked={certificate.certificate_enabled} disabled={busy} onChange={(event) => { updateCertificate({ certificate_enabled: event.target.checked }); setCertificateDirty(true); }} />{tr("Issue certificates automatically", "Émettre automatiquement les certificats")}</label>
        <div className="grid gap-3 md:grid-cols-2">
          <label className="text-xs font-bold">{tr("Certificate title", "Titre du certificat")}<input value={certificate.certificate_title ?? ""} disabled={busy} maxLength={255} onChange={(event) => { updateCertificate({ certificate_title: event.target.value }); setCertificateDirty(true); }} className="mt-1 w-full rounded-lg border p-2.5 text-sm" /></label>
          <label className="text-xs font-bold">{tr("Completion statement", "Mention de réussite")}<input value={certificate.certificate_statement ?? ""} disabled={busy} maxLength={2000} onChange={(event) => { updateCertificate({ certificate_statement: event.target.value }); setCertificateDirty(true); }} className="mt-1 w-full rounded-lg border p-2.5 text-sm" /></label>
          <label className="text-xs font-bold">{tr("Signatory name", "Nom du signataire")}<input value={certificate.certificate_signatory_name ?? ""} disabled={busy} maxLength={255} onChange={(event) => { updateCertificate({ certificate_signatory_name: event.target.value }); setCertificateDirty(true); }} className="mt-1 w-full rounded-lg border p-2.5 text-sm" /></label>
          <label className="text-xs font-bold">{tr("Signatory title", "Titre du signataire")}<input value={certificate.certificate_signatory_title ?? ""} disabled={busy} maxLength={255} onChange={(event) => { updateCertificate({ certificate_signatory_title: event.target.value }); setCertificateDirty(true); }} className="mt-1 w-full rounded-lg border p-2.5 text-sm" /></label>
        </div>
        <div className="rounded-xl border border-teal-100 bg-teal-50 p-5 sm:p-7"><p className="text-center text-xs font-bold uppercase tracking-widest text-teal-800">{tr("Certificate preview", "Aperçu du certificat")}</p><div className="mx-auto mt-3 flex max-w-3xl items-center justify-between gap-3 border-b border-teal-200 pb-3">{courseMeta.center_logo_url ? <Image src={courseMeta.center_logo_url} alt="" width={96} height={40} unoptimized className="h-10 max-w-24 object-contain" /> : <span className="text-xs text-slate-500">{tr("Center logo", "Logo du centre")}</span>}<span className="text-sm font-bold text-slate-700">{courseMeta.center_name}</span></div><div className="mx-auto max-w-3xl py-6 text-center"><h3 className="text-2xl font-black text-[#102b4c]">{certificate.certificate_title || tr("Certificate of Completion", "Certificat de réussite")}</h3><p className="mt-4 text-sm text-slate-700">{tr("Awarded to", "Décerné à")}</p><p className="mt-1 break-words text-2xl font-bold text-slate-900">{tr("Student Name", "Nom de l'étudiant")}</p><p className="mt-3 text-sm text-slate-700">{tr("for successfully completing", "pour avoir terminé avec succès")}</p><p className="mt-1 break-words text-lg font-bold text-slate-900">{courseMeta.title || tr("Course title", "Titre du cours")}</p><p className="mx-auto mt-3 max-w-2xl text-sm text-slate-600">{certificate.certificate_statement || tr("Course requirements and final exam completed.", "Exigences du cours et examen final réussis.")}</p></div><div className="mx-auto flex max-w-3xl items-end justify-between gap-4 border-t border-teal-200 pt-3 text-xs text-slate-600"><div><p>{tr("Issue date", "Date de délivrance")}</p><p className="mt-1 font-bold">{tr("Date issued", "Date de délivrance")}</p></div><div className="text-center"><p className="font-bold text-slate-800">{certificate.certificate_signatory_name || tr("Authorized signatory", "Signataire autorisé")}</p><p>{certificate.certificate_signatory_title || tr("Position", "Fonction")}</p></div><div className="text-right"><p>{tr("QR verification code is included on the issued PDF.", "Le code QR de vérification figure sur le PDF émis.")}</p><p className="mt-1">{tr("Preview only · no certificate issued", "Aperçu uniquement · aucun certificat émis")}</p></div></div></div>
      </section>}
      <footer className="sticky bottom-3 flex flex-wrap justify-between gap-3 rounded-2xl border border-slate-200 bg-white/95 p-4 shadow-lg backdrop-blur">
        <div className="self-center text-xs text-slate-600">{saved ? tr("Saved", "Enregistré") : dirty || certificateDirty ? tr("Unsaved changes", "Modifications non enregistrées") : tr("All changes saved", "Toutes les modifications sont enregistrées")}</div>
        <div className="flex flex-wrap gap-2">
          {role === "admin" && <button disabled={busy || !certificateDirty} onClick={() => void saveCertificate()} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold">{savingCertificate ? tr("Saving certificate…", "Enregistrement du certificat…") : tr("Save certificate settings", "Enregistrer le certificat")}</button>}
          {exam?.status === "published" && <button disabled={busy} onClick={async () => { if (unpublishLock.current) return; unpublishLock.current = true; setUnpublishing(true); setError(null); try { const next = await unpublishCourseFinalExam(centerSlug, courseSlug, role); setExam(next); } catch (cause) { setError(cause instanceof Error ? cause.message : "Could not unpublish exam."); } finally { unpublishLock.current = false; setUnpublishing(false); } }} className="rounded-lg border border-amber-300 px-3 py-2 text-xs font-bold">{unpublishing ? tr("Unpublishing…", "Dépublication…") : tr("Unpublish", "Dépublier")}</button>}
          <button type="button" disabled={busy || !dirty} onClick={() => void saveExam().catch(() => undefined)} className="rounded-lg border border-teal-300 px-4 py-2 text-xs font-bold text-teal-900">{savingExam ? tr("Saving draft…", "Enregistrement du brouillon…") : tr("Save draft", "Enregistrer le brouillon")}</button>
          <button type="button" disabled={busy || !draft.questions.length || !exam || (!exam.has_draft && !dirty)} onClick={() => void publish()} className="rounded-lg bg-[#0e8988] px-4 py-2 text-xs font-bold text-white">{publishing ? tr("Publishing…", "Publication…") : exam?.published_version ? tr("Publish new version", "Publier la nouvelle version") : tr("Publish", "Publier")}</button>
        </div>
      </footer>
    </div>}
  </main>;
}
