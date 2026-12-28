"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import {
  getMyTimetable,
  getTeacherTimetable,
  LearningApiError,
  type WeeklyTimetableCenter,
  type WeeklyTimetableEvent,
} from "@/lib/learning";

type Locale = "en" | "fr" | "ar";
type Copy = Record<string, string>;

const copy: Record<Locale, Copy> = {
  en: {
    title: "Weekly schedule", subtitle: "Published class times for your groups.", previous: "Previous week", next: "Next week", today: "This week", loading: "Loading your schedule…", retry: "Try again", noCenters: "No active center schedules are available.", noClasses: "No classes scheduled", course: "Course", group: "Group", teacher: "Teacher", location: "Room", online: "Online", inPerson: "In person", timezone: "Center time", back: "Back to My Learning", courses: "Teaching courses", chooseCenter: "Choose teaching center", empty: "No published class times are available for this week.",
  },
  fr: {
    title: "Emploi du temps hebdomadaire", subtitle: "Horaires publiés des cours de vos groupes.", previous: "Semaine précédente", next: "Semaine suivante", today: "Cette semaine", loading: "Chargement de l’emploi du temps…", retry: "Réessayer", noCenters: "Aucun emploi du temps de centre actif n’est disponible.", noClasses: "Aucun cours prévu", course: "Cours", group: "Groupe", teacher: "Enseignant", location: "Salle", online: "En ligne", inPerson: "En présentiel", timezone: "Heure du centre", back: "Retour à Mes cours", courses: "Cours enseignés", chooseCenter: "Choisir un centre", empty: "Aucun horaire de cours publié pour cette semaine.",
  },
  ar: {
    title: "الجدول الأسبوعي", subtitle: "مواعيد الحصص المنشورة لمجموعاتك.", previous: "الأسبوع السابق", next: "الأسبوع التالي", today: "هذا الأسبوع", loading: "جارٍ تحميل الجدول…", retry: "إعادة المحاولة", noCenters: "لا توجد جداول لمراكز نشطة.", noClasses: "لا توجد حصص مجدولة", course: "الدورة", group: "المجموعة", teacher: "الأستاذ", location: "القاعة", online: "عن بُعد", inPerson: "حضوري", timezone: "توقيت المركز", back: "العودة إلى تعلمي", courses: "الدورات التي أدرّسها", chooseCenter: "اختيار مركز التدريس", empty: "لا توجد مواعيد حصص منشورة لهذا الأسبوع.",
  },
};

function localDate(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

function mondayOf(date: Date): Date {
  const monday = new Date(date.getFullYear(), date.getMonth(), date.getDate());
  monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
  return monday;
}

function shiftWeek(date: string, amount: number): string {
  const shifted = new Date(`${date}T12:00:00`);
  shifted.setDate(shifted.getDate() + amount * 7);
  return localDate(shifted);
}

function weekdayLabel(date: string, locale: Locale): string {
  return new Intl.DateTimeFormat(locale, { weekday: "long", timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
}

function dateLabel(date: string, locale: Locale): string {
  return new Intl.DateTimeFormat(locale, { month: "short", day: "numeric", timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
}

function eventCard(event: WeeklyTimetableEvent, text: Copy, isTeacher: boolean) {
  return <article key={event.id} className="rounded-xl border border-teal-100 bg-teal-50/60 p-3 text-start">
    <p className="text-sm font-black text-[#102b4c]">{event.start_time}–{event.end_time}</p>
    <h3 className="mt-1 text-sm font-bold text-[#102b4c]">{event.course_title}</h3>
    <p className="mt-1 text-xs text-slate-700">{text.group}: {isTeacher ? (event.cohort_code || event.cohort_name) : event.cohort_name}</p>
    <p className="mt-1 text-xs text-slate-600">{event.delivery_mode === "online" ? text.online : `${text.inPerson}${event.location ? ` · ${text.location}: ${event.location}` : ""}`}</p>
    {event.teachers.length > 0 && <p className="mt-1 text-xs text-slate-600">{text.teacher}: {event.teachers.map((teacher) => teacher.name).filter(Boolean).join(", ") || event.teachers.map((teacher) => `#${teacher.id}`).join(", ")}</p>}
    {isTeacher && <p className="mt-1 text-[11px] text-slate-500">{text.timezone}: {event.timezone}</p>}
  </article>;
}

export default function WeeklyTimetableClient({ centerSlug }: { centerSlug?: string }) {
  const router = useRouter();
  const isTeacher = Boolean(centerSlug);
  const [locale, setLocale] = useState<Locale>("en");
  const [weekDate, setWeekDate] = useState("");
  const [centers, setCenters] = useState<WeeklyTimetableCenter[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const text = copy[locale];

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const language = navigator.language.toLowerCase();
      setLocale(language.startsWith("ar") ? "ar" : language.startsWith("fr") ? "fr" : "en");
      setWeekDate(localDate(mondayOf(new Date())));
    }, 0);

    return () => window.clearTimeout(timer);
  }, []);

  const load = useCallback(async () => {
    if (!weekDate) return;
    setLoading(true);
    setError("");
    try {
      if (centerSlug) {
        setCenters([await getTeacherTimetable(centerSlug, weekDate)]);
      } else {
        setCenters(await getMyTimetable(weekDate));
      }
    } catch (cause) {
      if (cause instanceof LearningApiError && cause.status === 401) {
        const returnTo = centerSlug ? `/teacher/centers/${encodeURIComponent(centerSlug)}/schedule` : "/my-learning/schedule";
        router.replace(`/login?redirect=${encodeURIComponent(returnTo)}`);
        return;
      }
      setError(cause instanceof Error ? cause.message : text.empty);
    } finally {
      setLoading(false);
    }
  }, [centerSlug, router, text.empty, weekDate]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      if (weekDate) void load();
    }, 0);

    return () => window.clearTimeout(timer);
  }, [load, weekDate]);

  const days = useMemo(() => weekDate ? Array.from({ length: 7 }, (_, index) => {
    const value = new Date(`${weekDate}T12:00:00`);
    value.setDate(value.getDate() + index);
    return localDate(value);
  }) : [], [weekDate]);
  const hasEvents = centers.some((center) => center.events.length > 0);
  const direction = locale === "ar" ? "rtl" : "ltr";

  return <main dir={direction} className="mx-auto min-h-screen max-w-[1500px] px-4 py-8 sm:px-6">
    <nav className="mb-6 flex flex-wrap gap-4 text-sm font-bold">
      {isTeacher ? <><Link className="text-teal-800 underline" href={`/teacher/centers/${encodeURIComponent(centerSlug!)}/courses`}>{text.courses}</Link><Link className="text-teal-800 underline" href="/teacher/courses">{text.chooseCenter}</Link></> : <Link className="text-teal-800 underline" href="/my-learning">{text.back}</Link>}
    </nav>
    <header className="mb-6"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">{isTeacher ? "Teacher portal" : "Student portal"}</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">{text.title}</h1><p className="mt-2 text-sm text-slate-600">{text.subtitle}</p></header>
    <div className="mb-5 flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-3">
      <button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate((current) => shiftWeek(current, -1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50">‹ <span className="hidden sm:inline">{text.previous}</span></button>
      <p className="text-center text-sm font-bold text-[#102b4c]">{weekDate ? `${dateLabel(weekDate, locale)} – ${dateLabel(days[6] ?? weekDate, locale)}` : text.loading}</p>
      <div className="flex gap-2"><button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate(localDate(mondayOf(new Date())))} className="hidden min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50 sm:block">{text.today}</button><button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate((current) => shiftWeek(current, 1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50"><span className="hidden sm:inline">{text.next} </span>›</button></div>
    </div>
    {loading ? <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500" role="status">{text.loading}</div> : error ? <section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6"><p className="text-sm text-rose-800">{error}</p><button type="button" onClick={() => void load()} className="mt-4 min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white">{text.retry}</button></section> : centers.length === 0 ? <p className="rounded-2xl border border-dashed bg-white p-8 text-center text-sm text-slate-600">{text.noCenters}</p> : !hasEvents ? <p className="rounded-2xl border border-dashed bg-white p-8 text-center text-sm text-slate-600">{text.empty}</p> : <div className="space-y-6">{centers.map((center) => <section key={center.center.id} className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
      <header className="mb-4 flex flex-wrap items-start justify-between gap-2"><div><h2 className="text-lg font-black text-[#102b4c]">{center.center.name}</h2><p className="mt-1 text-xs text-slate-500">{text.timezone}: {center.center.timezone}</p></div><p className="text-xs text-slate-500">{center.week_start} – {center.week_end}</p></header>
      <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-7">{days.map((day) => {
        const dayEvents = center.events.filter((event) => event.date === day);
        return <section key={`${center.center.id}:${day}`} className="min-h-32 rounded-xl border border-slate-200 p-2.5">
          <h3 className="mb-2 border-b border-slate-100 pb-2 text-sm font-black capitalize text-[#102b4c]">{weekdayLabel(day, locale)} <span className="font-medium text-slate-500">{dateLabel(day, locale)}</span></h3>
          <div className="space-y-2">{dayEvents.length ? dayEvents.map((event) => eventCard(event, text, isTeacher)) : <p className="py-2 text-xs text-slate-400">{text.noClasses}</p>}</div>
        </section>;
      })}</div>
    </section>)}</div>}
  </main>;
}
