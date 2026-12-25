"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter, resolveInitialAdminCenterSlug } from "@/components/dashboard/dashboard-navigation.mjs";
import TrainingCourseManager from "@/components/admin/training-course-manager";
import CenterTimetableAvailabilityEditor from "@/components/admin/timetable/center-timetable-availability-editor";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { apiGetTrainingAssignments, type TrainingAssignmentCourse } from "@/lib/admin";

type Locale = "en" | "fr" | "ar";
const labels: Record<Locale, Record<string, string>> = {
  en: {
    eyebrow: "Schedule management", title: "Create or edit class schedules",
    description: "Choose a course, create or select a class group, set its weekly lesson times, and assign the teacher. Teacher timetables are generated from group lesson assignments.",
    calendar: "Back to timetable", center: "Center", chooseCenter: "Choose a center",
    course: "Course", chooseCourse: "Choose an in-person or hybrid course",
    noCourses: "No published in-person or hybrid cohort-based courses are available.",
    restricted: "Center Admin or Platform Admin access is required.",
    loading: "Loading schedule tools…", groupsOnly: "Cohort-based courses only",
  },
  fr: {
    eyebrow: "Gestion des horaires", title: "Créer ou modifier un emploi du temps",
    description: "Choisissez un cours, créez ou sélectionnez un groupe, définissez ses horaires hebdomadaires et affectez l’enseignant. Le calendrier des enseignants découle des affectations aux groupes.",
    calendar: "Retour au calendrier", center: "Centre", chooseCenter: "Choisir un centre",
    course: "Cours", chooseCourse: "Choisir un cours en présentiel ou hybride",
    noCourses: "Aucun cours publié en présentiel ou hybride avec groupes n’est disponible.",
    restricted: "Accès réservé à l’administration du centre ou de la plateforme.",
    loading: "Chargement des horaires…", groupsOnly: "Cours organisés en groupes uniquement",
  },
  ar: {
    eyebrow: "إدارة مواعيد الحصص", title: "إنشاء أو تعديل جدول الحصص",
    description: "اختر دورة ثم أنشئ مجموعة أو اختر مجموعة موجودة، وحدد أوقات حصصها الأسبوعية وعيّن الأستاذ. يُستخرج جدول الأستاذ من إسناد الحصص إلى المجموعات.",
    calendar: "العودة إلى التقويم", center: "المركز", chooseCenter: "اختر مركزًا",
    course: "الدورة", chooseCourse: "اختر دورة حضورية أو هجينة",
    noCourses: "لا توجد دورات منشورة حضورية أو هجينة تعتمد المجموعات.",
    restricted: "يتطلب الوصول صلاحية مدير المركز أو مدير المنصة.",
    loading: "جار تحميل إعدادات الجدول…", groupsOnly: "للدورات المعتمدة على المجموعات فقط",
  },
};

function detectLocale(): Locale {
  const language = typeof navigator === "undefined" ? "en" : navigator.language.toLowerCase();
  return language.startsWith("ar") ? "ar" : language.startsWith("fr") ? "fr" : "en";
}

export default function ScheduleManagementPage() {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [centerSlug, setCenterSlug] = useState("");
  const [courseSlug, setCourseSlug] = useState("");
  const [locale, setLocale] = useState<Locale>("en");
  const [courses, setCourses] = useState<TrainingAssignmentCourse[]>([]);
  const [loadingUser, setLoadingUser] = useState(true);
  const [loadingCourses, setLoadingCourses] = useState(false);
  const [error, setError] = useState("");
  const text = labels[locale];

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      setLocale(detectLocale());
      const params = new URLSearchParams(window.location.search);
      const requestedCenter = params.get("center") ?? "";
      setCourseSlug(params.get("course") ?? "");
      void apiGetMe().then((current) => {
        if (!active) return;
        if (!current) {
          setError("Center Admin or Platform Admin access is required.");
          return;
        }
        setUser(current);
        const canUseRequestedCenter = current.is_platform_admin
          || current.centers.some((center) => center.slug === requestedCenter && hasCenterRole(center, "center_admin"));
        setCenterSlug(canUseRequestedCenter && requestedCenter ? requestedCenter : resolveInitialAdminCenterSlug(current));
      }).catch((cause: unknown) => {
        if (active) setError(cause instanceof Error ? cause.message : "Center Admin or Platform Admin access is required.");
      }).finally(() => { if (active) setLoadingUser(false); });
    }, 0);
    return () => { active = false; window.clearTimeout(timer); };
  }, []);

  const activeCenter = user ? resolveActiveCenter(user, centerSlug) : null;
  const authorized = Boolean(user && (user.is_platform_admin || user.centers.some((center) => hasCenterRole(center, "center_admin"))));
  const canManageCenter = Boolean(centerSlug && user && (user.is_platform_admin || hasCenterRole(activeCenter, "center_admin")));

  const loadCourses = useCallback(async () => {
    if (!centerSlug || !canManageCenter) {
      setCourses([]);
      return;
    }
    setLoadingCourses(true);
    setError("");
    try {
      const data = await apiGetTrainingAssignments(centerSlug);
      setCourses(data.courses.filter((course) => course.enrollment_mode === "cohort_based"
        && (course.study_format === "in_person" || course.study_format === "hybrid")));
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Could not load center courses.");
      setCourses([]);
    } finally { setLoadingCourses(false); }
  }, [canManageCenter, centerSlug]);

  useEffect(() => {
    const timer = window.setTimeout(() => { void loadCourses(); }, 0);
    return () => window.clearTimeout(timer);
  }, [loadCourses]);

  const selectedCourse = useMemo(() => courses.find((course) => course.slug === courseSlug) ?? null, [courseSlug, courses]);
  const centerOptions = user?.centers ?? [];

  const changeCenter = (slug: string) => {
    setCenterSlug(slug);
    setCourseSlug("");
    setCourses([]);
    const url = new URL(window.location.href);
    if (slug) url.searchParams.set("center", slug);
    else url.searchParams.delete("center");
    url.searchParams.delete("course");
    window.history.replaceState(null, "", url);
  };

  const selectCourse = (slug: string) => {
    setCourseSlug(slug);
    const url = new URL(window.location.href);
    if (slug) url.searchParams.set("course", slug);
    else url.searchParams.delete("course");
    window.history.replaceState(null, "", url);
  };

  if (loadingUser) return <div className="flex min-h-screen items-center justify-center text-sm text-slate-500">{text.loading}</div>;
  if (!user || !authorized) return <div className="p-8 text-center text-sm text-slate-600">{error || text.restricted}</div>;

  return <DashboardLayout user={user} activeCenterSlug={centerSlug} onCenterChange={changeCenter}>
    <main dir={locale === "ar" ? "rtl" : "ltr"} className="mx-auto max-w-7xl space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5">
        <div className="max-w-3xl">
          <p className="text-xs font-extrabold uppercase tracking-wider text-teal-700">{text.eyebrow}</p>
          <h1 className="mt-1 text-2xl font-black text-[#092443]">{text.title}</h1>
          <p className="mt-2 text-sm leading-6 text-slate-600">{text.description}</p>
        </div>
        <Link href={`/admin/timetable${centerSlug ? `?center=${encodeURIComponent(centerSlug)}` : ""}`} className="inline-flex min-h-10 items-center rounded-lg border border-slate-200 px-3 text-sm font-bold text-[#092443] hover:bg-slate-50">{text.calendar}</Link>
      </header>
      {centerSlug && canManageCenter && (
        <CenterTimetableAvailabilityEditor key={centerSlug} centerSlug={centerSlug} locale={locale} />
      )}
      <section className="flex min-w-0 flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4">
        {user.is_platform_admin && <label className="grid min-w-52 gap-1 text-xs font-bold text-slate-700"><span>{text.center}</span><select value={centerSlug} onChange={(event) => changeCenter(event.target.value)} className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm"><option value="">{text.chooseCenter}</option>{centerOptions.map((center) => <option key={center.id} value={center.slug}>{center.name}</option>)}</select></label>}
        <label className="grid min-w-0 w-full flex-1 gap-1 text-xs font-bold text-slate-700"><span>{text.course}</span><select value={courseSlug} onChange={(event) => selectCourse(event.target.value)} disabled={!canManageCenter || loadingCourses} className="min-h-10 w-full min-w-0 max-w-full rounded-lg border border-slate-200 bg-white px-3 text-sm disabled:bg-slate-50"><option value="">{loadingCourses ? text.loading : text.chooseCourse}</option>{courses.map((course) => <option key={course.id} value={course.slug}>{course.title} · {course.study_format === "hybrid" ? "Hybrid" : "In person"}</option>)}</select></label>
        <p className="text-xs text-slate-500">{text.groupsOnly}</p>
      </section>



      {error && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">{error}</p>}
      {!centerSlug || !canManageCenter ? <p className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">{text.chooseCenter}</p>
        : loadingCourses ? <p role="status" className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">{text.loading}</p>
          : courses.length === 0 ? <p className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">{text.noCourses}</p>
            : selectedCourse ? <div key={`${centerSlug}:${selectedCourse.slug}`} className="rounded-2xl border border-slate-200 bg-slate-50 p-3 sm:p-4"><TrainingCourseManager key={`${centerSlug}:${selectedCourse.slug}`} centerSlug={centerSlug} courseSlug={selectedCourse.slug} initialTab="groups" scheduleOnly locale={locale} /></div>
              : <p className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">{text.chooseCourse}</p>}
    </main>
  </DashboardLayout>;
}
