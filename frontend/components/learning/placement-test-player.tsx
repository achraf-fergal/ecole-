"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";
import QuestionResponseRenderer, { type QuestionResponseValue } from "./question-response-renderer";
import {
  getStudentPlacementAssignment,
  startPlacementAttempt,
  savePlacementAnswers,
  submitPlacementAttempt,
  getPlacementAudioAccess,
  type PlacementTest,
  type PlacementSkill,
  type PlacementStudentResultSummary,
} from "@/lib/placement-tests";
import type { ExerciseAttemptData, SaveAttemptAnswerPayload } from "@/lib/learning";

type PlacementAssignmentInfo = {
  data: { id: number; results_count?: number; placement_test?: { title: string } };
  active_attempt: { id: number; started_at: string; deadline_at: string | null } | null;
  test: PlacementTest;
  latest_result: PlacementStudentResultSummary | null;
};

type Locale = "en" | "fr" | "ar";
type SaveState = "saved" | "saving" | "failed";

const copy = {
  en: {
    back: "Back to My Learning", intro: "This assessment helps your center understand your current skills. It has no pass or fail result.",
    instructions: "Read each task carefully and choose or enter your answer. You can leave and resume before the time limit expires.",
    start: "Start or resume attempt", nextAttempt: "Start next attempt", submitted: "Submitted for review", reviewed: "Review completed",
    submittedHelp: "Your answers are recorded. Your center will review and confirm your placement result.", confirmedHelp: "Your center has reviewed your result and confirmed this placement level.",
    confirmed: "Confirmed placement", pending: "Your result is awaiting review.",
    performanceTitle: "Performance in this attempt", overallPerformance: "Overall performance", skillPerformance: "Performance by skill",
    point: "point", points: "points", notAvailable: "Not available",
    performanceDisclaimer: "These figures describe your performance in this attempt only. They are not separately calibrated CEFR levels for each skill or an official certificate. This assessment covers Grammar, Vocabulary, Reading and Listening only.",
    remaining: "Attempts remaining", remainingAfter: "Remaining after this attempt", saved: "All answers saved", saving: "Saving your answers…", saveFailed: "Some answers could not be saved",
    question: "Question", of: "of", previous: "Previous", next: "Next", reviewSubmit: "Review submission", reviewTitle: "Review before submitting",
    answered: "answered", unanswered: "unanswered", return: "Return to questions", submit: "Submit for review",
    confirmNote: "After submission, you cannot change answers in this attempt.", retry: "Retry", loading: "Loading placement test…",
    loadError: "Unable to load this placement test.", startError: "Could not start or resume this attempt.", saveError: "Answers could not be saved. Retry before continuing.",
    submitError: "Submission could not be confirmed. Your attempt remains available to retry.", refreshWarning: "Your submission succeeded, but the latest status could not be refreshed. Try refreshing this page.",
    noAttempts: "No attempts remain for this placement test.", language: "Language", selectAll: "Select all that apply.", yourAnswer: "Your answer", reading: "Reading passage", listening: "Listening audio", audioLoading: "Loading secure audio…", audioError: "Audio could not be loaded. Try again.", attribution: "Source and attribution",
    shortHelp: "Enter a short answer.", blankHelp: "Fill in each blank field.", blankIncomplete: "Some blanks are empty. Fill them in to complete this question.", option: "option", blank: "blank",
    timeRemaining: "Time remaining", timeExpired: "Time is up. Your saved answers were submitted.", scheduled: "This exam is not available yet.", availabilityExpired: "The exam availability window has ended.",
    examRules: "Exam rules", timeLimit: "Time allowed per attempt", availability: "Availability", attemptsTotal: "Attempts remaining / total",
    availableAnytime: "Any time after assignment", availableOn: "On", availableFrom: "From", through: "to", durationFor: "For",
    startingAt: "starting", hour: "hour", hours: "hours", minute: "minute", minutes: "minutes",
    centerTimezone: "Centre time zone", windowNote: "Calendar dates and availability start times use the centre time zone shown below. The countdown starts only when you begin. Once started, an active attempt can be completed even if the availability window closes."
  },
  fr: {
    back: "Retour à Mon apprentissage", intro: "Cette évaluation aide votre centre à comprendre vos compétences actuelles. Elle ne comporte ni réussite ni échec.",
    instructions: "Lisez chaque consigne attentivement, puis choisissez ou saisissez votre réponse. Vous pourrez reprendre avant la fin du temps imparti.",
    start: "Commencer ou reprendre", nextAttempt: "Commencer une nouvelle tentative", submitted: "Envoyé pour révision", reviewed: "Révision terminée",
    submittedHelp: "Vos réponses sont enregistrées. Votre centre examinera et confirmera votre résultat de placement.", confirmedHelp: "Votre centre a examiné votre résultat et confirmé ce niveau de placement.",
    confirmed: "Placement confirmé", pending: "Votre résultat est en attente de révision.",
    performanceTitle: "Performance pendant cette tentative", overallPerformance: "Performance globale", skillPerformance: "Performance par compétence",
    point: "point", points: "points", notAvailable: "Non disponible",
    performanceDisclaimer: "Ces chiffres décrivent uniquement votre performance pendant cette tentative. Ils ne constituent pas des niveaux CECRL étalonnés séparément pour chaque compétence ni un certificat officiel. Cette évaluation couvre la grammaire, le vocabulaire, la lecture et l’écoute.",
    remaining: "Tentatives restantes", remainingAfter: "Tentatives restantes après celle-ci", saved: "Toutes les réponses sont enregistrées", saving: "Enregistrement des réponses…", saveFailed: "Certaines réponses n’ont pas été enregistrées",
    question: "Question", of: "sur", previous: "Précédent", next: "Suivant", reviewSubmit: "Vérifier l’envoi", reviewTitle: "Vérifiez vos réponses avant l’envoi",
    answered: "répondues", unanswered: "sans réponse", return: "Revenir aux questions", submit: "Envoyer pour révision",
    confirmNote: "Après l’envoi, vous ne pourrez plus modifier les réponses de cette tentative.", retry: "Réessayer", loading: "Chargement de l’évaluation…",
    loadError: "Impossible de charger cette évaluation.", startError: "Impossible de démarrer ou de reprendre cette tentative.", saveError: "Les réponses n’ont pas été enregistrées. Réessayez avant de continuer.",
    submitError: "L’envoi n’a pas pu être confirmé. Vous pouvez réessayer cette tentative.", refreshWarning: "L’envoi a réussi, mais son statut n’a pas pu être actualisé. Actualisez cette page.",
    noAttempts: "Il ne reste aucune tentative pour cette évaluation.", language: "Langue", selectAll: "Sélectionnez toutes les réponses applicables.", yourAnswer: "Votre réponse", reading: "Texte de lecture", listening: "Audio d’écoute", audioLoading: "Chargement de l’audio sécurisé…", audioError: "Impossible de charger l’audio. Réessayez.", attribution: "Source et attribution",
    shortHelp: "Saisissez une réponse courte.", blankHelp: "Remplissez chaque champ.", blankIncomplete: "Certains champs sont vides. Remplissez-les pour terminer cette question.", option: "option", blank: "champ",
    timeRemaining: "Temps restant", timeExpired: "Le temps est écoulé. Vos réponses enregistrées ont été envoyées.", scheduled: "Cette évaluation n’est pas encore disponible.", availabilityExpired: "La période de disponibilité de cette évaluation est terminée.",
    examRules: "Règles de l’évaluation", timeLimit: "Durée autorisée par tentative", availability: "Disponibilité", attemptsTotal: "Tentatives restantes / total",
    availableAnytime: "À tout moment après l’attribution", availableOn: "Le", availableFrom: "Du", through: "au", durationFor: "Pendant",
    startingAt: "à partir du", hour: "heure", hours: "heures", minute: "minute", minutes: "minutes",
    centerTimezone: "Fuseau horaire du centre", windowNote: "Les dates et heures de disponibilité suivent le fuseau horaire du centre indiqué ci-dessous. Le compte à rebours commence uniquement lorsque vous démarrez. Une tentative commencée peut être terminée même si la période de disponibilité prend fin."
  },
  ar: {
    back: "العودة إلى مساحة التعلم", intro: "يساعد هذا التقييم المركز على فهم مهاراتك الحالية. لا توجد نتيجة نجاح أو رسوب.",
    instructions: "اقرأ كل مهمة بعناية ثم اختر إجابتك أو اكتبها. يمكنك المغادرة والعودة قبل انتهاء الوقت المحدد للمحاولة.",
    start: "ابدأ المحاولة أو تابعها", nextAttempt: "ابدأ محاولة جديدة", submitted: "تم الإرسال للمراجعة", reviewed: "اكتملت المراجعة",
    submittedHelp: "تم حفظ إجاباتك. سيراجع المركز نتيجة تحديد المستوى ويؤكدها.", confirmedHelp: "راجع المركز نتيجتك وأكد مستوى تحديد المستوى هذا.",
    confirmed: "المستوى المؤكد", pending: "نتيجتك بانتظار المراجعة.",
    performanceTitle: "الأداء في هذه المحاولة", overallPerformance: "الأداء الإجمالي", skillPerformance: "الأداء حسب المهارة",
    point: "نقطة", points: "نقاط", notAvailable: "غير متاح",
    performanceDisclaimer: "تعكس هذه الأرقام أداءك في هذه المحاولة فقط. وهي لا تمثل مستويات CEFR معايرة لكل مهارة على حدة، ولا تشكل شهادة رسمية. يغطي هذا التقييم القواعد والمفردات والقراءة والاستماع فقط.",
    remaining: "المحاولات المتبقية", remainingAfter: "المحاولات المتبقية بعد هذه المحاولة", saved: "تم حفظ جميع الإجابات", saving: "جارٍ حفظ الإجابات…", saveFailed: "تعذر حفظ بعض الإجابات",
    question: "السؤال", of: "من", previous: "السابق", next: "التالي", reviewSubmit: "مراجعة الإرسال", reviewTitle: "راجع إجاباتك قبل الإرسال",
    answered: "تمت الإجابة", unanswered: "بلا إجابة", return: "العودة إلى الأسئلة", submit: "إرسال للمراجعة",
    confirmNote: "بعد الإرسال لن تتمكن من تعديل إجابات هذه المحاولة.", retry: "إعادة المحاولة", loading: "جارٍ تحميل اختبار تحديد المستوى…",
    loadError: "تعذر تحميل اختبار تحديد المستوى.", startError: "تعذر بدء المحاولة أو متابعتها.", saveError: "تعذر حفظ الإجابات. أعد المحاولة قبل المتابعة.",
    submitError: "تعذر تأكيد الإرسال. يمكنك إعادة محاولة إرسال هذه المحاولة.", refreshWarning: "تم الإرسال بنجاح، لكن تعذر تحديث الحالة. حدّث هذه الصفحة.",
    noAttempts: "لا توجد محاولات متبقية لهذا التقييم.", language: "اللغة", selectAll: "اختر جميع الإجابات المناسبة.", yourAnswer: "إجابتك", reading: "نص القراءة", listening: "المادة الصوتية", audioLoading: "جارٍ تحميل الصوت الآمن…", audioError: "تعذر تحميل الصوت. حاول مرة أخرى.", attribution: "المصدر والإسناد",
    shortHelp: "اكتب إجابة قصيرة.", blankHelp: "املأ كل حقل فارغ.", blankIncomplete: "توجد حقول فارغة. أكملها للإجابة عن هذا السؤال.", option: "الخيار", blank: "الفراغ",
    timeRemaining: "الوقت المتبقي", timeExpired: "انتهى الوقت. تم إرسال الإجابات المحفوظة.", scheduled: "لم يحن موعد إتاحة الامتحان بعد.", availabilityExpired: "انتهت فترة إتاحة الامتحان.",
    examRules: "قواعد الامتحان", timeLimit: "المدة المسموحة لكل محاولة", availability: "فترة الإتاحة", attemptsTotal: "المحاولات المتبقية / الإجمالي",
    availableAnytime: "في أي وقت بعد إسناد الامتحان", availableOn: "في", availableFrom: "من", through: "إلى", durationFor: "لمدة",
    startingAt: "ابتداءً من", hour: "ساعة", hours: "ساعات", minute: "دقيقة", minutes: "دقائق",
    centerTimezone: "التوقيت المعتمد للمركز", windowNote: "تُحتسب التواريخ وأوقات الإتاحة وفق المنطقة الزمنية للمركز الموضحة أدناه. يبدأ العد التنازلي عند بدء المحاولة فقط، ويمكنك إكمال المحاولة التي بدأتَها حتى لو انتهت فترة الإتاحة."
  },
} satisfies Record<Locale, Record<string, string>>;

const placementSkills: PlacementSkill[] = ["grammar", "vocabulary", "reading", "listening"];
const skillLabels: Record<Locale, Record<PlacementSkill, string>> = {
  en: { grammar: "Grammar", vocabulary: "Vocabulary", reading: "Reading", listening: "Listening" },
  fr: { grammar: "Grammaire", vocabulary: "Vocabulaire", reading: "Lecture", listening: "Compréhension orale" },
  ar: { grammar: "القواعد", vocabulary: "المفردات", reading: "القراءة", listening: "الاستماع" },
};

function formatPoints(value: number, locale: Locale): string {
  return new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(value);
}

function formatCalendarDate(value: string, locale: Locale): string {
  const [year, month, day] = value.split("-").map(Number);
  return new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeZone: "UTC" })
    .format(new Date(Date.UTC(year, month - 1, day, 12)));
}

function formatExamDuration(
  totalMinutes: number,
  locale: Locale,
  units: { hour: string; hours: string; minute: string; minutes: string },
): string {
  const hours = Math.floor(totalMinutes / 60);
  const minutes = totalMinutes % 60;
  const parts: string[] = [];

  if (hours > 0) {
    parts.push(`${formatPoints(hours, locale)} ${hours === 1 ? units.hour : units.hours}`);
  }
  if (minutes > 0 || parts.length === 0) {
    parts.push(`${formatPoints(minutes, locale)} ${minutes === 1 ? units.minute : units.minutes}`);
  }

  return parts.join(" ");
}

function toAnswerPayload(values: Record<number, QuestionResponseValue>): SaveAttemptAnswerPayload[] {
  return Object.entries(values).map(([id, value]) => ({
    question_id: Number(id),
    ...(typeof value === "number" ? { selected_option_id: value }
      : Array.isArray(value) ? { selected_option_ids: value }
        : typeof value === "string" ? { text_answer: value }
          : value && typeof value === "object" ? { blank_answers: value as Record<string, string> } : {}),
  }));
}

export default function PlacementTestPlayer({ assignmentId, center, locale }: { assignmentId: number; center: string; locale: Locale }) {
  const router = useRouter();
  const t = copy[locale];
  const [info, setInfo] = useState<PlacementAssignmentInfo>();
  const [attempt, setAttempt] = useState<ExerciseAttemptData | null>(null);
  const [answers, setAnswers] = useState<Record<number, QuestionResponseValue>>({});
  const [index, setIndex] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [saveState, setSaveState] = useState<SaveState>("saved");
  const [confirmSubmit, setConfirmSubmit] = useState(false);
  const [audioResult, setAudioResult] = useState<{ stimulusId: number; url?: string; failed?: boolean } | null>(null);
  const timer = useRef<number | undefined>(undefined);
  const latest = useRef<Record<number, QuestionResponseValue>>({});
  const expiryTriggered = useRef<number | null>(null);
  const [clockNow, setClockNow] = useState(() => Date.now());

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    try {
      const result = await getStudentPlacementAssignment(center, assignmentId);
      setInfo(result);
      setError("");
    } catch (e) {
      setError(e instanceof Error ? e.message : t.loadError);
      if (!silent) setInfo(undefined);
      throw e;
    } finally {
      if (!silent) setLoading(false);
    }
  }, [assignmentId, center, t.loadError]);

  useEffect(() => {
    const initialLoad = window.setTimeout(() => { void load().catch(() => undefined); }, 0);
    return () => { window.clearTimeout(initialLoad); window.clearTimeout(timer.current); };
  }, [load]);

  useEffect(() => {
    let active = true;
    const question = attempt?.questions[index];
    const stimulus = question?.placement_stimulus_id
      ? attempt?.stimuli?.find(item => item.id === question.placement_stimulus_id)
      : undefined;
    if (stimulus?.kind !== "listening_audio" || !stimulus.access_route) {
      return () => { active = false; };
    }
    void getPlacementAudioAccess(stimulus.access_route).then(access => {
      if (active) setAudioResult({ stimulusId: stimulus.id, url: access.url });
    }).catch(() => {
      if (active) setAudioResult({ stimulusId: stimulus.id, failed: true });
    });
    return () => { active = false; };
  }, [attempt, index]);

  const start = async () => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const active = await startPlacementAttempt(center, assignmentId);
      if (active.status !== "in_progress") {
        setAttempt(null);
        await load(true);
        setNotice(t.timeExpired);
        return;
      }
      setAttempt(active);
      setInfo(previous => previous ? { ...previous, active_attempt: { id: active.id, started_at: active.started_at, deadline_at: active.deadline_at ?? null } } : previous);
      setIndex(0);
      const values: Record<number, QuestionResponseValue> = {};
      active.questions.forEach(q => { values[q.id] = q.selected_option_ids ?? q.selected_option_id ?? q.text_answer ?? q.blank_answers ?? null; });
      latest.current = values;
      setAnswers(values);
      setSaveState("saved");
    } catch (e) {
      setError(e instanceof Error ? e.message : t.startError);
    } finally {
      setBusy(false);
    }
  };

  const persist = useCallback(async (values: Record<number, QuestionResponseValue>) => {
    if (!attempt) return false;
    setSaveState("saving");
    try {
      await savePlacementAnswers(center, assignmentId, attempt.id, toAnswerPayload(values));
      setSaveState("saved");
      return true;
    } catch (e) {
      setSaveState("failed");
      setError(e instanceof Error ? e.message : t.saveError);
      return false;
    }
  }, [assignmentId, attempt, center, t.saveError]);

  const change = (value: QuestionResponseValue) => {
    if (!attempt || attempt.status !== "in_progress") return;
    const questionId = attempt.questions[index]?.id;
    if (!questionId) return;
    const next = { ...answers, [questionId]: value };
    latest.current = next;
    setAnswers(next);
    setError("");
    setSaveState("saving");
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => { void persist(next); }, 500);
  };

  const navigateQuestion = async (nextIndex: number) => {
    window.clearTimeout(timer.current);
    setBusy(true);
    const saved = await persist(latest.current);
    setBusy(false);
    if (saved) setIndex(Math.max(0, Math.min(nextIndex, (attempt?.questions.length ?? 1) - 1)));
  };

  const submit = useCallback(async (expired = false) => {
    if (!attempt || !info) return;
    setBusy(true);
    setError("");
    window.clearTimeout(timer.current);
    try {
      // The server atomically accepts these answers before the deadline, or discards them after it.
      // Avoid a separate autosave request racing the deadline and blocking the final submission.
      const response = await submitPlacementAttempt(center, assignmentId, attempt.id, toAnswerPayload(latest.current));
      setAttempt(null);
      setConfirmSubmit(false);
      setInfo(previous => previous ? {
        ...previous,
        data: { ...previous.data, results_count: (previous.data.results_count ?? 0) + 1 },
        active_attempt: null,
        latest_result: {
          review_status: response.data.review_status,
          submitted_at: response.data.submitted_at ?? new Date().toISOString(),
          confirmed_level: null,
          confirmed_center_level: null,
          performance_summary: null,
        },
      } : previous);
      setNotice(expired || Boolean(attempt.deadline_at && Date.now() >= Date.parse(attempt.deadline_at)) ? t.timeExpired : t.submittedHelp);
      try {
        await load(true);
      } catch {
        setError("");
        setNotice(t.refreshWarning);
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : t.submitError);
    } finally {
      setBusy(false);
    }
  }, [attempt, info, center, assignmentId, load, t.submitError, t.timeExpired, t.submittedHelp, t.refreshWarning]);

  useEffect(() => {
    if (!attempt?.deadline_at || attempt.status !== 'in_progress') return;
    const interval = window.setInterval(() => setClockNow(Date.now()), 1000);
    return () => window.clearInterval(interval);
  }, [attempt?.deadline_at, attempt?.status]);

  const remainingTimeSeconds = attempt?.deadline_at
    ? Math.max(0, Math.ceil((Date.parse(attempt.deadline_at) - clockNow) / 1000))
    : null;

  useEffect(() => {
    if (remainingTimeSeconds === 0 && attempt?.status === 'in_progress' && !busy && expiryTriggered.current !== attempt.id) {
      expiryTriggered.current = attempt.id;
      void submit(true);
    }
  }, [remainingTimeSeconds, attempt?.id, attempt?.status, busy, submit]);

  if (loading) return <main className="mx-auto max-w-3xl p-6" aria-live="polite">{t.loading}</main>;
  if (!info) return <main className="mx-auto max-w-3xl p-6"><p role="alert">{error || t.loadError}</p><button onClick={() => void load().catch(() => undefined)} className="mt-3 min-h-11 rounded-lg bg-slate-900 px-4 py-2 text-white">{t.retry}</button></main>;

  const test = info.test;
  const question = attempt?.questions[index];
  const currentStimulus = question?.placement_stimulus_id
    ? attempt?.stimuli?.find(item => item.id === question.placement_stimulus_id)
    : undefined;
  const remaining = Math.max(0, test.max_attempts - (info.data.results_count ?? 0));
  const remainingAfterCurrent = Math.max(0, remaining - 1);
  const canStartAttempt = remaining > 0 && (test.availability_status === 'available' || info.active_attempt !== null);
  const availabilityMessage = test.availability_status === 'scheduled' ? t.scheduled : t.availabilityExpired;
  const availabilitySummary = (() => {
    const timezone = test.availability_timezone ?? "UTC";
    if (test.availability_mode === "single_date" && test.availability_date) {
      return `${t.availableOn} ${formatCalendarDate(test.availability_date, locale)} (${t.centerTimezone}: ${timezone})`;
    }
    if (test.availability_mode === "date_range" && test.availability_start_date && test.availability_end_date) {
      return `${t.availableFrom} ${formatCalendarDate(test.availability_start_date, locale)} ${t.through} ${formatCalendarDate(test.availability_end_date, locale)} (${t.centerTimezone}: ${timezone})`;
    }
    if (test.availability_mode === "duration" && test.availability_starts_at && test.availability_duration_minutes) {
      return `${t.durationFor} ${formatExamDuration(test.availability_duration_minutes, locale, t)} ${t.startingAt} ${test.availability_starts_at.replace("T", " ")} (${test.availability_timezone ?? "UTC"})`;
    }
    return t.availableAnytime;
  })();
  const examRulesPanel = (
    <section data-testid="placement-exam-rules" aria-labelledby="placement-exam-rules-title" className="mt-5 rounded-xl border border-slate-200 bg-white p-4">
      <h2 id="placement-exam-rules-title" className="text-sm font-black text-[#102b4c]">{t.examRules}</h2>
      <dl className="mt-3 grid gap-3 sm:grid-cols-3">
        <div data-testid="placement-time-limit">
          <dt className="text-xs font-semibold text-slate-500">{t.timeLimit}</dt>
          <dd className="mt-1 text-sm font-bold text-[#102b4c]">{formatExamDuration(test.time_limit_minutes, locale, t)}</dd>
        </div>
        <div data-testid="placement-availability">
          <dt className="text-xs font-semibold text-slate-500">{t.availability}</dt>
          <dd className="mt-1 text-sm font-bold text-[#102b4c]">{availabilitySummary}</dd>
        </div>
        <div data-testid="placement-attempts-remaining">
          <dt className="text-xs font-semibold text-slate-500">{t.attemptsTotal}</dt>
          <dd className="mt-1 text-sm font-bold text-[#102b4c]">{formatPoints(remaining, locale)} / {formatPoints(test.max_attempts, locale)}</dd>
        </div>
      </dl>
      <p className="mt-3 border-t border-slate-100 pt-3 text-xs leading-5 text-slate-600">{t.windowNote}</p>
    </section>
  );

  const submitted = Boolean(info.latest_result?.submitted_at);
  const isFinished = submitted && !attempt;
  const answeredCount = attempt?.questions.filter(q => {
    const answer = answers[q.id];
    return typeof answer === "number" || (Array.isArray(answer) && answer.length > 0) || (typeof answer === "string" && answer.trim().length > 0) || (answer !== null && typeof answer === "object" && Object.values(answer).some(value => value.trim().length > 0));
  }).length ?? 0;

  return <main dir={locale === "ar" ? "rtl" : "ltr"} lang={locale} className="mx-auto min-h-screen max-w-3xl px-4 py-8 sm:px-6">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <Link href="/my-learning" className="text-sm font-bold text-teal-800 underline">{t.back}</Link>
      <label className="flex min-h-10 items-center gap-2 text-xs font-semibold"><span>{t.language}</span><select aria-label={t.language} value={locale} onChange={event => { const query = new URLSearchParams(window.location.search); query.set("locale", event.target.value); router.replace(`${window.location.pathname}?${query.toString()}`); }} className="rounded border px-2 py-2"><option value="en">English</option><option value="fr">Français</option><option value="ar">العربية</option></select></label>
    </div>
    <header className="my-6">
      <p className="text-xs font-bold uppercase tracking-widest text-teal-800">{test.language?.name} · Placement</p>
      <h1 className="mt-2 text-3xl font-black text-[#102b4c]">{test.title}</h1>
      <p className="mt-2 text-sm leading-6 text-slate-600">{t.intro}</p>
    </header>

    {error && <p role="alert" className="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">{error}</p>}
    {notice && <p role="status" className="mb-4 rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm text-teal-900">{notice}</p>}

    {isFinished ? <section className="rounded-2xl border border-teal-200 bg-white p-6 shadow-sm sm:p-8">
      <div className="flex items-start gap-4"><span aria-hidden="true" className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-teal-100 text-xl text-teal-800">✓</span><div><p className="text-xs font-bold uppercase tracking-widest text-teal-800">{info.latest_result?.confirmed_level ? t.reviewed : t.submitted}</p><h2 className="mt-1 text-2xl font-black text-[#102b4c]">{info.latest_result?.confirmed_level ? t.confirmed : t.pending}</h2><p className="mt-2 text-sm leading-6 text-slate-600">{info.latest_result?.confirmed_level ? t.confirmedHelp : t.submittedHelp}</p></div></div>
      {info.latest_result?.confirmed_level && <div className="mt-5 rounded-xl border border-teal-200 bg-teal-50 p-5"><p className="text-xs font-bold uppercase tracking-wide text-teal-800">{t.confirmed}</p><p className="mt-1 text-xl font-black text-[#102b4c]">{info.latest_result.confirmed_level.name}{info.latest_result.confirmed_level.code !== info.latest_result.confirmed_level.name && <span className="text-base font-bold"> ({info.latest_result.confirmed_level.code})</span>}</p></div>}
      {info.latest_result?.performance_summary && <section aria-labelledby="placement-performance-heading" className="mt-5 rounded-xl border border-slate-200 bg-white p-5">
        <h3 id="placement-performance-heading" className="text-base font-black text-[#102b4c]">{t.performanceTitle}</h3>
        {info.latest_result.performance_summary.overall_percentage !== null && <div className="mt-3 rounded-lg bg-slate-50 p-3">
          <p className="text-xs font-semibold text-slate-600">{t.overallPerformance}</p>
          <p className="mt-1 text-2xl font-black text-[#102b4c]">{info.latest_result.performance_summary.overall_percentage.toFixed(1)}%</p>
        </div>}
        <div className="mt-3 grid gap-2 sm:grid-cols-2">
          {placementSkills.map(skill => {
            const performance = info.latest_result?.performance_summary?.skills[skill] ?? null;
            return <div key={skill} className="rounded-lg border border-slate-200 p-3">
              <p className="text-sm font-bold text-[#102b4c]">{skillLabels[locale][skill]}</p>
              {performance ? <>
                <p className="mt-1 text-sm text-slate-700">{formatPoints(performance.points_earned, locale)} / {formatPoints(performance.points_available, locale)} {performance.points_available === 1 ? t.point : t.points}</p>
                <p className="mt-1 text-lg font-black text-teal-800">{performance.percentage === null ? t.notAvailable : `${performance.percentage.toFixed(1)}%`}</p>
              </> : <p className="mt-2 text-sm text-slate-500">{t.notAvailable}</p>}
            </div>;
          })}
        </div>
        <p className="mt-3 text-xs leading-5 text-slate-600">{t.performanceDisclaimer}</p>
      </section>}
      {examRulesPanel}
      <p className="mt-5 border-t pt-4 text-sm font-semibold text-slate-700">{t.remaining}: {remaining}</p>
      {canStartAttempt && <button disabled={busy} onClick={() => void start()} className="mt-4 min-h-11 rounded-xl bg-[#092443] px-5 py-3 font-bold text-white disabled:opacity-50">{busy ? "…" : t.nextAttempt}</button>}
      {!canStartAttempt && remaining > 0 && <p className="mt-3 text-sm text-slate-600">{availabilityMessage}</p>}
      {remaining === 0 && <p className="mt-3 text-sm text-slate-500">{t.noAttempts}</p>}
    </section> : !attempt ? <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
      <p className="text-sm leading-6 text-slate-700">{test.instructions || t.instructions}</p>
      {examRulesPanel}
      <div className="mt-5 flex flex-wrap items-center justify-end gap-4 rounded-xl bg-slate-50 p-4">{canStartAttempt && <button disabled={busy} onClick={() => void start()} className="min-h-11 rounded-xl bg-[#092443] px-5 py-3 font-bold text-white disabled:opacity-50">{busy ? "…" : t.start}</button>}</div>
      {!canStartAttempt && remaining > 0 && info.active_attempt === null && <p className="mt-4 text-sm text-slate-600">{availabilityMessage}</p>}
      {remaining === 0 && <p className="mt-4 text-sm text-slate-600">{t.noAttempts}</p>}
    </section> : <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
      <div className="flex flex-wrap items-center justify-between gap-2 text-sm font-bold"><span>{t.question} {index + 1} {t.of} {attempt.questions.length}</span><span className="text-slate-600">{t.remainingAfter}: {remainingAfterCurrent}</span>{remainingTimeSeconds !== null && <span role="timer" aria-live="off" className={remainingTimeSeconds <= 60 ? "rounded-lg bg-rose-50 px-3 py-1 text-rose-700" : "rounded-lg bg-slate-100 px-3 py-1 text-slate-700"}>{t.timeRemaining}: {String(Math.floor(remainingTimeSeconds / 60)).padStart(2, '0')}:{String(remainingTimeSeconds % 60).padStart(2, '0')}</span>}</div>
      <div className="mt-3 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label={`${t.question} ${index + 1} ${t.of} ${attempt.questions.length}`} aria-valuenow={index + 1} aria-valuemin={0} aria-valuemax={attempt.questions.length}><div className="h-full rounded-full bg-teal-600 transition-[width]" style={{ width: `${((index + 1) / Math.max(1, attempt.questions.length)) * 100}%` }} /></div>
      <p aria-live="polite" className={`mt-2 text-end text-xs ${saveState === "failed" ? "text-rose-700" : "text-slate-500"}`}>{saveState === "saved" ? t.saved : saveState === "failed" ? t.saveFailed : t.saving}</p>
      {currentStimulus?.kind === "reading_passage" && currentStimulus.reading_content && <section aria-label={t.reading} className="mt-6 rounded-xl border border-teal-200 bg-teal-50/40 p-4 sm:p-5"><h2 className="text-sm font-black text-[#102b4c]">{currentStimulus.title || t.reading}</h2><div className="mt-3 space-y-3 text-sm leading-7 text-slate-800">{currentStimulus.reading_content.blocks.map((block, blockIndex) => block.type === "heading" ? <h3 key={blockIndex} className="text-base font-bold">{block.text}</h3> : block.type === "list" ? <ul key={blockIndex} className="list-inside list-disc space-y-1">{block.items.map((item, itemIndex) => <li key={itemIndex}>{item}</li>)}</ul> : <p key={blockIndex}>{block.text}</p>)}</div><p className="mt-3 border-t border-teal-200 pt-2 text-xs text-slate-600">{t.attribution}: {currentStimulus.attribution}</p></section>}
      {currentStimulus?.kind === "listening_audio" && <section aria-label={t.listening} className="mt-6 rounded-xl border border-teal-200 bg-teal-50/40 p-4"><h2 className="text-sm font-black text-[#102b4c]">{currentStimulus.title || t.listening}</h2>{audioResult?.stimulusId !== currentStimulus.id && <p role="status" className="mt-3 text-sm text-slate-600">{t.audioLoading}</p>}{audioResult?.stimulusId === currentStimulus.id && audioResult.failed && <button type="button" onClick={() => { setAudioResult(null); void getPlacementAudioAccess(currentStimulus.access_route ?? "").then(access => setAudioResult({ stimulusId: currentStimulus.id, url: access.url })).catch(() => setAudioResult({ stimulusId: currentStimulus.id, failed: true })); }} className="mt-3 min-h-10 rounded border px-3 text-sm font-bold">{t.audioError}</button>}{audioResult?.stimulusId === currentStimulus.id && audioResult.url && <audio controls preload="none" src={audioResult.url} aria-label={currentStimulus.title || t.listening} className="mt-3 w-full">Your browser does not support audio playback.</audio>}<p className="mt-3 text-xs text-slate-600">{t.attribution}: {currentStimulus.attribution}</p></section>}
      {question && <div className="mt-7"><QuestionResponseRenderer questionType={question.question_type} prompt={question.prompt} options={question.options.map(option => ({ id: option.id, option_text: option.option_text }))} value={answers[question.id] ?? null} onChange={change} questionNumber={index + 1} idPrefix={`placement-${question.id}`} labels={{ selectAll: t.selectAll, yourAnswer: t.yourAnswer, shortAnswerHelp: t.shortHelp, blankHelp: t.blankHelp, blankIncomplete: t.blankIncomplete, questionLabel: t.question, optionLabel: t.option, blankLabel: t.blank }} /></div>}
      <div className="mt-8 flex flex-wrap justify-between gap-3"><button disabled={index === 0 || busy} onClick={() => void navigateQuestion(index - 1)} className="min-h-11 rounded-lg border px-4 disabled:opacity-50">{t.previous}</button>{index < attempt.questions.length - 1 ? <button disabled={busy} onClick={() => void navigateQuestion(index + 1)} className="min-h-11 rounded-lg bg-[#092443] px-5 font-bold text-white disabled:opacity-50">{t.next}</button> : <button disabled={busy} onClick={() => setConfirmSubmit(true)} className="min-h-11 rounded-lg bg-teal-700 px-5 font-bold text-white disabled:opacity-50">{t.reviewSubmit}</button>}</div>
    </section>}

    {confirmSubmit && attempt && <div className="fixed inset-0 z-50 grid place-items-center bg-slate-950/50 p-4"><section role="dialog" aria-modal="true" aria-labelledby="placement-submit-title" className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl"><p className="text-xs font-bold uppercase tracking-widest text-teal-800">{t.reviewSubmit}</p><h2 id="placement-submit-title" className="mt-1 text-xl font-black text-[#102b4c]">{t.reviewTitle}</h2><p className="mt-3 text-sm text-slate-600">{answeredCount} {t.answered} · {attempt.questions.length - answeredCount} {t.unanswered}</p><p className="mt-3 rounded-xl bg-amber-50 p-3 text-sm leading-6 text-amber-900">{t.confirmNote}</p><div className="mt-5 flex flex-wrap justify-end gap-3"><button disabled={busy} onClick={() => { const firstUnanswered = attempt.questions.findIndex(item => { const value = answers[item.id]; return !(typeof value === "number" || (Array.isArray(value) && value.length > 0) || (typeof value === "string" && value.trim()) || (value !== null && typeof value === "object" && Object.values(value).some(answer => answer.trim()))); }); if (firstUnanswered >= 0) setIndex(firstUnanswered); setConfirmSubmit(false); }} className="min-h-11 rounded-lg border px-4 font-bold">{t.return}</button><button disabled={busy} onClick={() => void submit()} className="min-h-11 rounded-lg bg-teal-700 px-4 font-bold text-white disabled:opacity-50">{busy ? "…" : t.submit}</button></div></section></div>}
  </main>;
}
