"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { resolveActiveCenter, resolveInitialAdminCenterSlug } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { getAdminTimetable, type AdminTimetableData, type AdminTimetableEvent } from "@/lib/admin-timetable";

type Mode = "all" | "group" | "teachers";
type Locale = "en" | "fr" | "ar";

const words = {
  en: { title: "Weekly timetable", adminView: "Admin calendar", viewAll: "Center overview: all scheduled classes, groups and assigned teachers.", viewGroup: "Student group calendar: lessons scheduled for the selected group.", viewTeachers: "Teacher calendar: all teachers and their assigned classes.", all: "All classes", group: "Student group", teachers: "Teacher schedules", course: "Course", chooseCourse: "Choose a course", groupLabel: "Group", chooseGroup: "Choose a group", teacher: "Teacher", allTeachers: "All teachers", previous: "Previous week", next: "Next week", today: "This week", loading: "Loading timetable…", empty: "No published class times for this week.", room: "Room", online: "Online", inPerson: "In person", retry: "Try again", restricted: "Center Admin or Platform Admin access is required.", noCenter: "Choose an active center to view its timetable.", center: "Center", selectCenter: "Select center", noGroups: "No active groups for this course." },
  fr: { title: "Emploi du temps hebdomadaire", adminView: "Vue administration", viewAll: "Vue du centre : cours, groupes et enseignants affectés.", viewGroup: "Calendrier des élèves : cours prévus pour le groupe choisi.", viewTeachers: "Calendrier des enseignants : tous les enseignants et leurs cours affectés.", all: "Tous les cours", group: "Groupe d’élèves", teachers: "Emplois des enseignants", course: "Cours", chooseCourse: "Choisir un cours", groupLabel: "Groupe", chooseGroup: "Choisir un groupe", teacher: "Enseignant", allTeachers: "Tous les enseignants", previous: "Semaine précédente", next: "Semaine suivante", today: "Cette semaine", loading: "Chargement…", empty: "Aucun cours publié cette semaine.", room: "Salle", online: "En ligne", inPerson: "En présentiel", retry: "Réessayer", restricted: "Accès réservé à l’administration du centre.", noCenter: "Choisissez un centre actif.", center: "Centre", selectCenter: "Choisir un centre", noGroups: "Aucun groupe actif pour ce cours." },
  ar: { title: "الجدول الأسبوعي", adminView: "تقويم الإدارة", viewAll: "عرض المركز: جميع الحصص والمجموعات والأساتذة المعيّنين.", viewGroup: "جدول مجموعة الطلاب: الحصص المقررة للمجموعة المختارة.", viewTeachers: "جدول الأساتذة: حصص جميع الأساتذة والمجموعات التي يدرّسونها.", all: "كل الحصص", group: "جدول مجموعة الطلاب", teachers: "جداول الأساتذة", course: "الدورة", chooseCourse: "اختر دورة", groupLabel: "المجموعة", chooseGroup: "اختر مجموعة", teacher: "الأستاذ", allTeachers: "كل الأساتذة", previous: "الأسبوع السابق", next: "الأسبوع التالي", today: "هذا الأسبوع", loading: "جار تحميل الجدول…", empty: "لا توجد حصص منشورة هذا الأسبوع.", room: "القاعة", online: "عن بعد", inPerson: "حضوري", retry: "إعادة المحاولة", restricted: "يتطلب الوصول صلاحية مدير المركز أو مدير المنصة.", noCenter: "اختر مركزًا نشطًا لعرض جدوله.", center: "المركز", selectCenter: "اختر مركزًا", noGroups: "لا توجد مجموعات نشطة لهذه الدورة." },
} satisfies Record<Locale, Record<string, string>>;

function toDateString(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

function monday(date: Date): string {
  const value = new Date(date.getFullYear(), date.getMonth(), date.getDate());
  value.setDate(value.getDate() - ((value.getDay() + 6) % 7));
  return toDateString(value);
}

function shiftWeek(date: string, amount: number): string {
  const value = new Date(`${date}T12:00:00`);
  value.setDate(value.getDate() + amount * 7);
  return toDateString(value);
}

function minuteOfDay(value: string): number {
  const [hour, minute] = value.split(":").map(Number);
  return hour * 60 + minute;
}

function labelDate(date: string, locale: Locale, options: Intl.DateTimeFormatOptions): string {
  return new Intl.DateTimeFormat(locale, { ...options, timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
}

function EventBlock({ event, mode, text, locale }: { event: AdminTimetableEvent; mode: Mode; text: Record<string, string>; locale: Locale }) {
  const group = event.cohort_code && event.cohort_name !== event.cohort_code
    ? `${event.cohort_code} · ${event.cohort_name}`
    : event.cohort_code || event.cohort_name;
  const teachers = event.teachers.map((teacher) => teacher.name).filter(Boolean).join(", ");
  const isOnline = event.delivery_mode === "online";
  return <article className={`h-full rounded-xl border-2 p-3 text-start shadow-sm ${isOnline ? "border-indigo-200 bg-indigo-50" : "border-teal-200 bg-teal-50"}`} aria-label={`${event.start_time}–${event.end_time}, ${event.course_title}, ${group}${teachers ? `, ${teachers}` : ""}, ${isOnline ? text.online : `${text.inPerson}, ${text.room} ${event.location || "—"}`}`}>
    <div className="flex flex-wrap items-center justify-between gap-1">
      <p className="text-sm font-black tabular-nums text-[#102b4c]">{event.start_time}–{event.end_time}</p>
      <span className={`rounded-full px-2 py-1 text-[11px] font-extrabold ${isOnline ? "bg-indigo-100 text-indigo-800" : "bg-teal-100 text-teal-900"}`}>{isOnline ? text.online : text.inPerson}</span>
    </div>
    <h3 className="mt-2 break-words text-sm font-black leading-snug text-slate-950">{event.course_title}</h3>
    <p className="mt-2 break-words text-xs leading-snug text-slate-700"><span className="font-bold">{text.groupLabel}:</span> {group}</p>
    {teachers && <p className="mt-1 break-words text-xs leading-snug text-slate-700"><span className="font-bold">{text.teacher}:</span> {teachers}</p>}
    {!isOnline && <p className="mt-1 break-words text-xs font-semibold leading-snug text-slate-700"><span className="font-bold">{text.room}:</span> {event.location || "—"}</p>}
    {mode === "teachers" && <p className="mt-2 text-[11px] font-semibold text-slate-500">{labelDate(event.date, locale, { weekday: "short" })}</p>}
  </article>;
}

export default function AdminWeeklyTimetable() {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [centerSlug, setCenterSlug] = useState("");
  const [loadingUser, setLoadingUser] = useState(true);
  const [locale, setLocale] = useState<Locale>("en");
  const [weekDate, setWeekDate] = useState("");
  const [mode, setMode] = useState<Mode>("all");
  const [courseId, setCourseId] = useState("");
  const [cohortId, setCohortId] = useState("");
  const [teacherId, setTeacherId] = useState("");
  const [data, setData] = useState<AdminTimetableData | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const text = words[locale];

  useEffect(() => {
    let alive = true;
    const timer = window.setTimeout(() => {
      const lang = navigator.language.toLowerCase();
      if (alive) {
        setLocale(lang.startsWith("ar") ? "ar" : lang.startsWith("fr") ? "fr" : "en");
        setWeekDate(monday(new Date()));
      }
      void apiGetMe().then((current) => {
        if (!alive) return;
        setUser(current);
        setCenterSlug(resolveInitialAdminCenterSlug(current));
      }).catch(() => { if (alive) setUser(null); }).finally(() => { if (alive) setLoadingUser(false); });
    }, 0);
    return () => { alive = false; window.clearTimeout(timer); };
  }, []);

  const authorized = Boolean(user?.is_platform_admin || user?.centers.some((center) => center.roles.some((role) => role.key === "center_admin")));
  const activeCenter = user ? resolveActiveCenter(user, centerSlug) : null;
  const canManageCenter = Boolean(activeCenter && (user?.is_platform_admin || activeCenter.roles?.some((role) => role.key === "center_admin")));

  const load = useCallback(async () => {
    if (!centerSlug || !weekDate || !canManageCenter) return;
    setLoading(true);
    setError("");
    try {
      setData(await getAdminTimetable(centerSlug, {
        weekDate,
        ...(mode === "group" && courseId ? { courseId: Number(courseId) } : {}),
        ...(mode === "group" && cohortId ? { cohortId: Number(cohortId) } : {}),
        ...(mode === "teachers" && teacherId ? { teacherId: Number(teacherId) } : {}),
      }));
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Unable to load timetable.");
    } finally { setLoading(false); }
  }, [canManageCenter, centerSlug, cohortId, courseId, mode, teacherId, weekDate]);

  useEffect(() => {
    const timer = window.setTimeout(() => { void load(); }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  const weekDays = useMemo(() => weekDate ? Array.from({ length: 7 }, (_, index) => {
    const date = new Date(`${weekDate}T12:00:00`);
    date.setDate(date.getDate() + index);
    return toDateString(date);
  }) : [], [weekDate]);
  const cohorts = data?.filters.cohorts.filter((cohort) => !courseId || cohort.course_id === Number(courseId)) ?? [];
  const hours = useMemo(() => {
    const starts = data?.events.map((event) => minuteOfDay(event.start_time)) ?? [];
    const ends = data?.events.map((event) => minuteOfDay(event.end_time)) ?? [];
    const from = starts.length ? Math.max(0, Math.floor(Math.min(...starts) / 60)) : 8;
    const until = ends.length ? Math.min(24, Math.ceil(Math.max(...ends) / 60)) : 20;
    return Array.from({ length: Math.max(1, until - from) }, (_, index) => from + index);
  }, [data?.events]);
  const hourStart = (hours[0] ?? 8) * 60;
  const hourHeight = 88;
  const gridHeight = hours.length * hourHeight;
  const direction = locale === "ar" ? "rtl" : "ltr";
  const centerOptions = user?.centers ?? [];
  const selectCenter = (slug: string) => {
    setCenterSlug(slug);
    setCourseId("");
    setCohortId("");
    setTeacherId("");
    setData(null);
  };

  if (loadingUser) return <div className="flex min-h-screen items-center justify-center text-sm text-slate-500">{text.loading}</div>;
  if (!user || !authorized) return <div className="p-8 text-center text-sm text-slate-600">{text.restricted}</div>;

  return <DashboardLayout user={user} activeCenterSlug={centerSlug} onCenterChange={selectCenter}>
    <main dir={direction} className="mx-auto max-w-[1700px] space-y-5 p-4 sm:p-6">
      <header><p className="text-xs font-bold uppercase tracking-wider text-teal-700">{text.adminView}</p><h1 className="mt-1 text-2xl font-black text-[#092443]">{text.title}</h1><p className="mt-1 text-sm text-slate-600">{mode === "all" ? text.viewAll : mode === "group" ? text.viewGroup : text.viewTeachers}</p></header>
      <section className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4">
        {user.is_platform_admin && <label className="grid gap-1 text-xs font-bold text-slate-700"><span>{text.center}</span><select className="min-h-10 rounded-lg border px-3" value={centerSlug} onChange={(event) => selectCenter(event.target.value)}><option value="">{text.selectCenter}</option>{centerOptions.map((center) => <option key={center.id} value={center.slug}>{center.name}</option>)}</select></label>}
        <div className="flex flex-wrap gap-2" role="group" aria-label={text.title}>
          {(["all", "group", "teachers"] as const).map((value) => <button key={value} aria-pressed={mode === value} type="button" onClick={() => setMode(value)} className={`min-h-10 rounded-lg px-3 text-sm font-bold ${mode === value ? "bg-[#092443] text-white" : "border text-slate-700 hover:bg-slate-50"}`}>{text[value]}</button>)}
        </div>
        {mode === "group" && <>
          <label className="grid min-w-48 gap-1 text-xs font-bold text-slate-700"><span>{text.course}</span><select className="min-h-10 rounded-lg border px-3" value={courseId} onChange={(event) => { setCourseId(event.target.value); setCohortId(""); }}><option value="">{text.chooseCourse}</option>{data?.filters.courses.map((course) => <option key={course.id} value={course.id}>{course.title}</option>)}</select></label>
          <label className="grid min-w-48 gap-1 text-xs font-bold text-slate-700"><span>{text.groupLabel}</span><select className="min-h-10 rounded-lg border px-3" value={cohortId} disabled={!courseId} onChange={(event) => setCohortId(event.target.value)}><option value="">{text.chooseGroup}</option>{cohorts.map((cohort) => <option key={cohort.id} value={cohort.id}>{cohort.code ? `${cohort.code} · ` : ""}{cohort.name}</option>)}</select></label>
        </>}
        {mode === "teachers" && <label className="grid min-w-48 gap-1 text-xs font-bold text-slate-700"><span>{text.teacher}</span><select className="min-h-10 rounded-lg border px-3" value={teacherId} onChange={(event) => setTeacherId(event.target.value)}><option value="">{text.allTeachers}</option>{data?.filters.teachers.map((teacher) => <option key={teacher.id} value={teacher.id}>{teacher.name}</option>)}</select></label>}
      </section>

      <section className="rounded-2xl border border-slate-200 bg-white p-3 sm:p-4">
        <div className="mb-3 flex items-center justify-between gap-2">
          <button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate((date) => shiftWeek(date, -1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50">‹ <span className="hidden sm:inline">{text.previous}</span></button>
          <p className="text-center text-sm font-bold text-[#092443]">{weekDays.length ? `${labelDate(weekDays[0], locale, { month: "short", day: "numeric" })} – ${labelDate(weekDays[6], locale, { month: "short", day: "numeric", year: "numeric" })}` : text.loading}</p>
          <div className="flex gap-2"><button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate(monday(new Date()))} className="hidden min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50 sm:block">{text.today}</button><button type="button" disabled={loading || !weekDate} onClick={() => setWeekDate((date) => shiftWeek(date, 1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-50"><span className="hidden sm:inline">{text.next} </span>›</button></div>
        </div>
        {!centerSlug || !canManageCenter ? <p className="p-8 text-center text-sm text-slate-500">{text.noCenter}</p>
          : error ? <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">{error}<button type="button" onClick={() => void load()} className="ms-3 font-bold underline">{text.retry}</button></div>
          : loading || !data ? <p role="status" className="p-8 text-center text-sm text-slate-500">{text.loading}</p>
            : mode === "group" && (!courseId || !cohortId) ? <p className="p-8 text-center text-sm text-slate-500">{text.chooseGroup}</p>
              : data.events.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">{mode === "group" && courseId && !cohorts.length ? text.noGroups : text.empty}</p>
                : <>
                  <div className="space-y-3 sm:hidden">
                    {weekDays.map((day) => {
                      const dayEvents = data.events.filter((event) => event.date === day).sort((a, b) => a.start_time.localeCompare(b.start_time));
                      return <section key={day} className="rounded-xl border border-slate-200 p-3"><h3 className="mb-2 font-bold capitalize text-[#092443]">{labelDate(day, locale, { weekday: "long", month: "short", day: "numeric" })}</h3>{dayEvents.length ? <div className="space-y-2">{dayEvents.map((event) => <div key={event.id} className="min-h-24"><EventBlock event={event} mode={mode} text={text} locale={locale} /></div>)}</div> : <p className="text-xs text-slate-400">—</p>}</section>;
                    })}
                  </div>
                  <div className="hidden overflow-x-auto sm:block">
                  <div className="min-w-[1530px]">
                    <div className="grid grid-cols-[76px_repeat(7,minmax(205px,1fr))] border-b border-slate-200">
                      <div className="p-2 text-xs font-bold text-slate-500">{data.center.timezone}</div>
                      {weekDays.map((day) => <div key={day} className="border-s border-slate-100 p-3 text-center text-sm font-bold capitalize text-[#092443]">{labelDate(day, locale, { weekday: "short", day: "numeric" })}</div>)}
                    </div>
                    <div className="grid grid-cols-[76px_repeat(7,minmax(205px,1fr))]">
                      <div className="relative" style={{ height: gridHeight }}>{hours.map((hour) => <div key={hour} className="absolute end-1 -translate-y-1/2 text-xs font-medium text-slate-500" style={{ top: `${(hour - (hours[0] ?? 8)) * hourHeight}px` }}>{String(hour).padStart(2, "0")}:00</div>)}</div>
                      {weekDays.map((day) => {
                        const dayEvents = data.events.filter((event) => event.date === day);
                        return <div key={day} className="relative border-s border-slate-100" style={{ height: gridHeight }}>
                          {hours.map((hour) => <div key={hour} className="absolute inset-x-0 border-t border-slate-200" style={{ top: `${(hour - (hours[0] ?? 8)) * hourHeight}px` }} />)}
                          {dayEvents.map((event, index) => {
                            const top = ((minuteOfDay(event.start_time) - hourStart) / 60) * hourHeight;
                            const height = Math.max(84, ((minuteOfDay(event.end_time) - minuteOfDay(event.start_time)) / 60) * hourHeight - 4);
                            const overlaps = dayEvents.filter((other) => minuteOfDay(other.start_time) < minuteOfDay(event.end_time) && minuteOfDay(other.end_time) > minuteOfDay(event.start_time));
                            const lane = overlaps.findIndex((other) => other.id === event.id);
                            const width = overlaps.length > 1 ? `${100 / overlaps.length}%` : "100%";
                            return <div key={event.id} className="absolute px-0.5" style={{ top: `${top}px`, height: `${height}px`, width, insetInlineStart: `${lane * (100 / overlaps.length)}%`, zIndex: index + 1 }}><EventBlock event={event} mode={mode} text={text} locale={locale} /></div>;
                          })}
                        </div>;
                      })}
                    </div>
                  </div>
                </div>
                </>}
      </section>
    </main>
  </DashboardLayout>;
}
