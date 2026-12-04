"use client";

import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { getCourseFinalExamStatus, startCourseFinalExam, getLearningOverview, getTeacherCourseWorkspace, LearningApiError, type CourseFinalExamStatus, type LearningAccessMode, type LearningOverview, type TeacherCourseWorkspace } from "@/lib/learning";

export default function LearningCourseOverviewClient({ centerSlug, courseSlug, accessMode }: { centerSlug: string; courseSlug: string; accessMode: Extract<LearningAccessMode, "student" | "teacher"> }) {
  const router = useRouter();
  const [overview, setOverview] = useState<LearningOverview | null>(null);
  const [workspace, setWorkspace] = useState<TeacherCourseWorkspace | null>(null);
  const [finalExam, setFinalExam] = useState<CourseFinalExamStatus | null>(null);
  const [finalExamLoading, setFinalExamLoading] = useState(false);
  const [finalExamStatusError, setFinalExamStatusError] = useState("");
  const [startingFinalExam, setStartingFinalExam] = useState(false);
  const [finalExamError, setFinalExamError] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const base = `/${accessMode === "teacher" ? "teacher" : "learn"}/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`;

  const loadFinalExamStatus = useCallback(async () => {
    setFinalExamLoading(true);
    setFinalExamStatusError("");
    try {
      const status = await getCourseFinalExamStatus({ centerSlug, courseSlug });
      setFinalExam(status);
    } catch (cause: unknown) {
      setFinalExam(null);
      setFinalExamStatusError(cause instanceof Error ? cause.message : "Could not load final exam status.");
    } finally {
      setFinalExamLoading(false);
    }
  }, [centerSlug, courseSlug]);

  useEffect(() => {
    let alive = true;
    const load = async () => {
      try {
        const data = await getLearningOverview(centerSlug, courseSlug, undefined, accessMode);
        if (!alive) return;
        setOverview(data);
        if (accessMode === "student") {
          setFinalExamLoading(true);
          setFinalExamStatusError("");
          try {
            const status = await getCourseFinalExamStatus({ centerSlug, courseSlug });
            if (alive) setFinalExam(status);
          } catch (cause: unknown) {
            if (alive) {
              setFinalExam(null);
              setFinalExamStatusError(cause instanceof Error ? cause.message : "Could not load final exam status.");
            }
          } finally {
            if (alive) setFinalExamLoading(false);
          }
        }
        if (accessMode === "teacher") {
          const teacherWorkspace = await getTeacherCourseWorkspace(centerSlug, courseSlug).catch(() => null);
          if (alive) setWorkspace(teacherWorkspace);
        }
      } catch (cause: unknown) {
        if (!alive) return;
        if (cause instanceof LearningApiError && cause.status === 401) {
          router.replace(`/login?redirect=${encodeURIComponent(base)}`);
          return;
        }
        setError(cause instanceof Error ? cause.message : "Could not load course curriculum.");
      } finally {
        if (alive) setLoading(false);
      }
    };
    void load();
    return () => { alive = false; };
  }, [accessMode, base, centerSlug, courseSlug, router]);

  if (loading) return <main className="mx-auto max-w-6xl p-6"><div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading course…</div></main>;
  if (error || !overview) return <main className="mx-auto max-w-6xl p-6"><section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6 text-sm text-rose-800">{error || "Course not found."}</section></main>;

  const course = overview.course;
  const isTeacher = overview.access_mode === "teacher";
  const cohorts = workspace?.cohorts ?? [];
  const target = overview.continue_target;
  const targetHref = target?.type === "lesson"
    ? `${base}/lessons/${target.lesson_id}`
    : target?.type === "assessment"
      ? `${base}/modules/${target.module_id}/assessment`
      : target?.type === "final_exam"
        ? `${base}/final-exam`
        : null;
  const firstReviewLesson = overview.modules.flatMap((module) => module.lessons)[0];
  const openFinalExam = async () => {
    setStartingFinalExam(true); setFinalExamError("");
    try {
      await startCourseFinalExam({ centerSlug, courseSlug });
      router.push(`${base}/final-exam`);
    } catch (cause) { setFinalExamError(cause instanceof Error ? cause.message : "Could not start the final exam."); }
    finally { setStartingFinalExam(false); }
  };

  return <main className="mx-auto min-h-screen max-w-6xl px-4 py-8 sm:px-6">
    <nav className="mb-5 flex flex-wrap gap-4 text-sm font-bold">
      <Link href={isTeacher ? `/teacher/centers/${encodeURIComponent(centerSlug)}/courses` : "/my-learning"} className="text-teal-800 underline">← {isTeacher ? "Teaching courses" : "My Learning"}</Link>
      {isTeacher && <Link href="/my-learning" className="text-teal-800 underline">My Learning</Link>}
      <Link href="/courses" className="text-teal-800 underline">Course catalogue</Link>
    </nav>
    <header className="overflow-hidden rounded-3xl border border-slate-200 bg-white">
      {course.cover_image_url && (
        <div className="relative h-72 w-full">
          <Image
            src={course.cover_image_url}
            alt=""
            fill
            sizes="100vw"
            className="object-cover"
          />
        </div>
      )}
      <div className="p-6 sm:p-8">
        <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">{isTeacher ? "Teacher workspace · read-only lessons" : "Course overview"}</p>
        <h1 className="mt-2 text-3xl font-black text-[#102b4c]">{course.title}</h1>
        {(course.short_description || workspace?.course.description) && <p className="mt-3 max-w-3xl text-sm leading-6 text-slate-600">{workspace?.course.description || course.short_description}</p>}
        <p className="mt-3 text-xs text-slate-500">{[course.language, course.level, course.study_format, workspace?.course.enrollment_mode.replaceAll("_", " ")].filter(Boolean).join(" · ")}</p>
        {isTeacher ? <div className="mt-5 flex flex-wrap gap-2"><span className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold">Published course</span><span className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold">{workspace?.course.assigned_cohort_count ?? 0} assigned cohorts</span></div> : overview.progress_available && <div className="mt-5 max-w-xl"><div className="flex justify-between text-xs font-bold"><span>Lesson progress</span><span>{overview.progress_summary.completion_percentage}%</span></div><div className="mt-2 h-2 rounded-full bg-slate-100"><div className="h-2 rounded-full bg-teal-600" style={{ width: `${overview.progress_summary.completion_percentage}%` }} /></div><p className="mt-2 text-xs text-slate-500">{overview.progress_summary.completed_lessons} of {overview.progress_summary.total_lessons} lessons complete</p></div>}
        {isTeacher && <p className="mt-4 text-sm text-slate-600">Published lesson content is available for inspection. Student progress and attempts are not shown.</p>}
        {isTeacher && <Link href={`${base}/final-exam`} className="mt-4 inline-flex rounded-lg border border-teal-300 px-4 py-2.5 text-sm font-bold text-teal-900">Manage course final exam</Link>}
        {!isTeacher && targetHref && <Link href={targetHref} className="mt-5 inline-flex min-h-11 items-center rounded-lg bg-[#092443] px-5 py-3 text-sm font-bold text-white">{target?.type === "assessment" ? "Continue to final assessment" : target?.type === "final_exam" ? "Continue to final exam" : "Continue Learning"}</Link>}
        {!isTeacher && target?.type === "completed" && <div className="mt-5"><p className="text-sm font-bold text-emerald-800">All lessons and published final assessments are complete.</p>{firstReviewLesson && <Link href={`${base}/lessons/${firstReviewLesson.id}`} className="mt-3 inline-flex rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold text-[#102b4c]">Review a lesson</Link>}</div>}
        {!isTeacher && target?.type === "final_exam_locked" && <p className="mt-5 text-sm font-semibold text-amber-800">Course final exam is locked · {target.reasons[0] ?? "Complete all required course work first."}</p>}
        {!isTeacher && !target && <p className="mt-5 text-sm font-semibold text-amber-800">No further action is available. Check any exhausted or unavailable assessment with your Teacher.</p>}
        {!isTeacher && (() => {
          const summary = finalExam ?? overview.final_exam ?? null;
          if (!finalExamLoading && !finalExamStatusError && !summary) return null;
          const status = summary?.status ?? "unavailable";
          const reasons = summary?.reasons ?? [];
          const unavailableReason = reasons[0] ?? (finalExam
            ? (!finalExam.availability.published ? "The course final exam is not published yet." : !finalExam.availability.enabled ? "The course final exam is currently disabled by an administrator." : "No final exam is configured for this course.")
            : "No final exam is currently available.");

          return (
            <section className="mt-5 rounded-2xl border border-teal-200 bg-white p-5 shadow-sm">
              <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Course Final Exam</p>
              <h2 className="mt-1 text-xl font-black text-[#102b4c]">{finalExam?.exam?.title ?? overview.final_exam?.title ?? "Final Exam"}</h2>
              {finalExamLoading && <p className="mt-2 text-sm text-slate-500">Loading final exam status…</p>}
              {finalExamStatusError && (
                <div role="alert" className="mt-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
                  <p>Could not load detailed final exam status: {finalExamStatusError}</p>
                  <button type="button" onClick={() => void loadFinalExamStatus()} className="mt-2 rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-xs font-bold text-rose-800">Retry</button>
                </div>
              )}
              {summary && (
                <>
                  {status === "locked" && (
                    <div className="mt-2 text-sm text-amber-800">
                      <p className="font-semibold">Locked · {reasons[0] ?? "Complete required course work first."}</p>
                      {reasons.length > 1 && <ul className="mt-1 list-disc pl-5 text-xs">{reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul>}
                    </div>
                  )}
                  {status === "unavailable" && <p className="mt-2 text-sm text-slate-600">Unavailable · {unavailableReason}</p>}
                  {status === "available" && <p className="mt-2 text-sm text-slate-600">Available · {summary.attempts_remaining === null ? "Unlimited attempts" : `${summary.attempts_remaining} attempts remaining`}</p>}
                  {status === "in_progress" && <p className="mt-2 text-sm text-teal-800">An attempt is in progress.</p>}
                  {status === "attempts_exhausted" && <p className="mt-2 text-sm text-amber-800">No attempts remain.</p>}
                  {status === "passed" && <p className="mt-2 text-sm font-bold text-emerald-800">Final exam passed.</p>}
                  {finalExam?.latest_attempt?.result_visibility?.show_score && finalExam.latest_attempt.score !== null && <p className="mt-1 text-xs text-slate-600">Latest score: {finalExam.latest_attempt.score} / {finalExam.latest_attempt.max_score}</p>}
                  {status === "passed" && finalExam && finalExam.certificate?.status !== "issued" && <p className="mt-1 text-xs text-slate-500">Certificate is not issued yet.</p>}
                  {finalExamError && <p role="alert" className="mt-2 text-sm text-rose-700">{finalExamError}</p>}
                  {!finalExamStatusError && (
                    <div className="mt-4 flex flex-wrap gap-2">
                      {status === "available" && <button type="button" disabled={startingFinalExam} onClick={() => void openFinalExam()} className="rounded-lg bg-[#092443] px-4 py-2.5 text-sm font-bold text-white">{startingFinalExam ? "Starting…" : "Start Final Exam"}</button>}
                      {status === "in_progress" && <Link href={`${base}/final-exam`} className="rounded-lg bg-[#092443] px-4 py-2.5 text-sm font-bold text-white">Resume Exam</Link>}
                      {status === "passed" && finalExam?.certificate?.status === "issued" && <a href={finalExam.certificate.download_url} className="rounded-lg bg-[#0e8988] px-4 py-2.5 text-sm font-bold text-white">Download Certificate</a>}
                    </div>
                  )}
                </>
              )}
            </section>
          );
        })()}
      </div>
    </header>

    {isTeacher && cohorts.length > 0 && <section className="mt-6 rounded-2xl border border-slate-200 bg-white p-5"><h2 className="font-black text-[#102b4c]">Assigned cohorts</h2><ul className="mt-3 flex flex-wrap gap-2">{cohorts.map((cohort) => <li key={cohort.id} className="rounded-lg bg-slate-50 px-3 py-2 text-xs"><b>{cohort.name}</b> · {cohort.active_student_count} students · {cohort.status}</li>)}</ul></section>}

    <section className="mt-8 space-y-5"><div><h2 className="text-2xl font-black text-[#102b4c]">Course curriculum</h2><p className="mt-1 text-sm text-slate-600">{isTeacher ? "Published modules and lessons assigned to your teaching account." : "Lesson and assessment availability follows the course progression."}</p></div>
      {overview.modules.map((module, index) => <article key={module.id} className="rounded-2xl border border-slate-200 bg-white p-5"><div className="flex flex-wrap items-start justify-between gap-3"><div><p className="text-[10px] font-extrabold uppercase tracking-widest text-teal-800">Module {index + 1}</p><h3 className="mt-1 text-xl font-black text-[#102b4c]">{module.title}</h3>{module.description && <p className="mt-2 text-sm text-slate-600">{module.description}</p>}</div>{isTeacher && <span className="text-xs font-bold text-slate-500">{module.lessons.length} lessons</span>}</div>
        <ol className="mt-4 divide-y divide-slate-100">{module.lessons.map((lesson) => { const state = lesson.progression?.status ?? lesson.progress?.status; const locked = !isTeacher && course.progression_mode === "sequential" && lesson.progression?.status === "locked"; return <li key={lesson.id} className="flex items-center justify-between gap-3 py-3"><div><p className="text-sm font-bold text-slate-800">{lesson.title}</p><p className="mt-1 text-xs capitalize text-slate-500">{lesson.content_type}{lesson.duration_minutes ? ` · ${lesson.duration_minutes} min` : ""}{!isTeacher && state ? ` · ${state.replaceAll("_", " ")}` : ""}</p></div>{locked ? <span className="text-xs font-bold text-slate-400">Locked</span> : <Link href={`${base}/lessons/${lesson.id}`} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-teal-800">{isTeacher ? "View lesson" : "Open lesson"}</Link>}</li>; })}</ol>
        {isTeacher ? <Link href={`${base}/modules/${module.id}/assessment`} className="mt-3 inline-block text-xs font-bold text-indigo-700">Manage module assessment →</Link> : module.assessment && (module.assessment.status === "locked" ? <p className="mt-3 text-xs font-bold text-slate-500">Final assessment · Locked</p> : <Link href={`${base}/modules/${module.id}/assessment`} className="mt-3 inline-block text-xs font-bold text-teal-800">{module.assessment.title} · {module.assessment.status.replaceAll("_", " ")} →</Link>)}
      </article>)}
      {overview.modules.length === 0 && <p className="rounded-xl border border-dashed bg-white p-8 text-center text-sm text-slate-500">No published course content is available yet.</p>}
    </section>
  </main>;
}
