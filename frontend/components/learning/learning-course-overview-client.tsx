"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { getLearningOverview, getTeacherCohorts, getTeacherCourseWorkspace, LearningApiError, type LearningAccessMode, type LearningOverview, type TeacherCohort, type TeacherCourseWorkspace } from "@/lib/learning";

export default function LearningCourseOverviewClient({ centerSlug, courseSlug, accessMode }: { centerSlug: string; courseSlug: string; accessMode: Extract<LearningAccessMode, "student" | "teacher"> }) {
  const router = useRouter();
  const [overview, setOverview] = useState<LearningOverview | null>(null);
  const [workspace, setWorkspace] = useState<TeacherCourseWorkspace | null>(null);
  const [cohorts, setCohorts] = useState<TeacherCohort[]>([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const base = `/${accessMode === "teacher" ? "teacher" : "learn"}/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`;

  useEffect(() => {
    let alive = true;
    Promise.all([
      getLearningOverview(centerSlug, courseSlug, undefined, accessMode),
      ...(accessMode === "teacher" ? [getTeacherCourseWorkspace(centerSlug, courseSlug), getTeacherCohorts(centerSlug)] : []),
    ]).then((results) => {
      if (!alive) return;
      setOverview(results[0] as LearningOverview);
      if (accessMode === "teacher") {
        setWorkspace(results[1] as TeacherCourseWorkspace);
        setCohorts((results[2] as TeacherCohort[]).filter((cohort) => cohort.course.slug === courseSlug));
      }
    }).catch((cause: unknown) => {
      if (!alive) return;
      if (cause instanceof LearningApiError && cause.status === 401) {
        router.replace(`/login?redirect=${encodeURIComponent(base)}`);
        return;
      }
      setError(cause instanceof Error ? cause.message : "Could not load course curriculum.");
    }).finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [accessMode, base, centerSlug, courseSlug, router]);

  if (loading) return <main className="mx-auto max-w-6xl p-6"><div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading course…</div></main>;
  if (error || !overview) return <main className="mx-auto max-w-6xl p-6"><section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6 text-sm text-rose-800">{error || "Course not found."}</section></main>;

  const course = overview.course;
  const isTeacher = overview.access_mode === "teacher";
  const pct = overview.progress_summary.completion_percentage;
  const firstLesson = overview.modules.flatMap((module) => module.lessons).find((lesson) => lesson.progression.status !== "locked");
  return <main className="mx-auto min-h-screen max-w-6xl px-4 py-8 sm:px-6">
    <Link href={isTeacher ? `/teacher/centers/${encodeURIComponent(centerSlug)}/courses` : "/my-learning"} className="text-sm font-bold text-teal-800">← {isTeacher ? "Teaching courses" : "My Learning"}</Link>
    <header className="mt-5 overflow-hidden rounded-3xl border border-slate-200 bg-white">
      {course.cover_image_url && <img src={course.cover_image_url} alt="" className="max-h-72 w-full object-cover"/>}
      <div className="p-6 sm:p-8"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">{isTeacher ? "Teacher workspace" : "Course overview"}</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">{course.title}</h1>{workspace && <p className="mt-3 max-w-3xl text-sm leading-6 text-slate-600">{workspace.course.description || workspace.course.short_description}</p>}
        {isTeacher && workspace && <p className="mt-3 text-xs text-slate-500">{[workspace.course.language, workspace.course.level, workspace.course.study_format, workspace.course.enrollment_mode.replaceAll("_", " ")].filter(Boolean).join(" · ")}</p>}
        {isTeacher ? <div className="mt-5 flex flex-wrap gap-2"><span className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold capitalize">{course.status}</span><span className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold">{cohorts.length} assigned cohorts</span></div> : <div className="mt-5 max-w-xl"><div className="flex justify-between text-xs font-bold"><span>Your progress</span><span>{pct}%</span></div><div className="mt-2 h-2 rounded-full bg-slate-100"><div className="h-2 rounded-full bg-teal-600" style={{ width: `${pct}%` }}/></div><p className="mt-2 text-xs text-slate-500">{overview.progress_summary.completed_lessons} of {overview.progress_summary.total_lessons} lessons complete</p></div>}
        {!isTeacher && firstLesson && <Link href={`${base}/lessons/${firstLesson.id}`} className="mt-5 inline-flex rounded-lg bg-[#092443] px-5 py-3 text-sm font-bold text-white">Continue Learning</Link>}
      </div>
    </header>
    {isTeacher && cohorts.length > 0 && <section className="mt-6 rounded-2xl border border-slate-200 bg-white p-5"><h2 className="font-black text-[#102b4c]">Assigned cohorts</h2><ul className="mt-3 flex flex-wrap gap-2">{cohorts.map((cohort) => <li key={cohort.id} className="rounded-lg bg-slate-50 px-3 py-2 text-xs"><b>{cohort.name}</b> · {cohort.active_student_count} students · {cohort.status}</li>)}</ul></section>}
    <section className="mt-8 space-y-5"><div><h2 className="text-2xl font-black text-[#102b4c]">Course curriculum</h2><p className="mt-1 text-sm text-slate-600">{isTeacher ? "Published modules and lessons assigned to your teaching account." : "Lessons and assessments unlock according to the course progression."}</p></div>
      {overview.modules.map((module, index) => <article key={module.id} className="rounded-2xl border border-slate-200 bg-white p-5"><div className="flex flex-wrap items-start justify-between gap-3"><div><p className="text-[10px] font-extrabold uppercase tracking-widest text-teal-800">Module {index + 1}</p><h3 className="mt-1 text-xl font-black text-[#102b4c]">{module.title}</h3>{module.description && <p className="mt-2 text-sm text-slate-600">{module.description}</p>}</div>{isTeacher && <span className="text-xs font-bold text-slate-500">{module.lessons.length} lessons</span>}</div>
        <ol className="mt-4 divide-y divide-slate-100">{module.lessons.map((lesson) => { const locked = !isTeacher && course.progression_mode === "sequential" && lesson.progression.status === "locked"; const state = course.progression_mode === "sequential" ? lesson.progression.status : lesson.progress.status; return <li key={lesson.id} className="flex items-center justify-between gap-3 py-3"><div><p className="text-sm font-bold text-slate-800">{lesson.title}</p><p className="mt-1 text-xs text-slate-500">{lesson.content_type}{lesson.duration_minutes ? ` · ${lesson.duration_minutes} min` : ""}{!isTeacher ? ` · ${state.replaceAll("_", " ")}` : ""}</p></div>{locked ? <span className="text-xs font-bold text-slate-400">Locked</span> : <Link href={`${base}/lessons/${lesson.id}`} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-teal-800">{isTeacher ? "View lesson" : "Open lesson"}</Link>}</li>; })}</ol>
        {isTeacher ? <Link href={`${base}/modules/${module.id}/assessment`} className="mt-3 inline-block text-xs font-bold text-indigo-700">Manage module assessment →</Link> : module.assessment && (module.assessment.status === "locked" ? <p className="mt-3 text-xs font-bold text-slate-500">Final assessment · Locked</p> : <Link href={`${base}/modules/${module.id}/assessment`} className="mt-3 inline-block text-xs font-bold text-teal-800">{module.assessment.title} · {module.assessment.status.replaceAll("_", " ")} →</Link>)}
      </article>)}
      {overview.modules.length === 0 && <p className="rounded-xl border border-dashed bg-white p-8 text-center text-sm text-slate-500">No published course content is available yet.</p>}
    </section>
  </main>;
}
