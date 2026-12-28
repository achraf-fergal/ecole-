"use client";

import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { getTeacherCourses, LearningApiError, type TeacherCourse } from "@/lib/learning";

export default function TeacherCoursesClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const [courses, setCourses] = useState<TeacherCourse[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      setCourses(await getTeacherCourses(centerSlug));
    } catch (cause) {
      if (cause instanceof LearningApiError && cause.status === 401) {
        router.replace(`/login?redirect=${encodeURIComponent(`/teacher/centers/${centerSlug}/courses`)}`);
        return;
      }
      setError(cause instanceof Error ? cause.message : "Could not load assigned courses.");
    } finally {
      setLoading(false);
    }
  }, [centerSlug, router]);
  useEffect(() => { const timer = window.setTimeout(() => { void load(); }, 0); return () => window.clearTimeout(timer); }, [load]);

  return <main className="mx-auto min-h-screen max-w-7xl px-4 py-10 sm:px-6">
    <nav className="mb-8 flex flex-wrap gap-4 text-sm font-bold"><Link href={`/teacher/centers/${encodeURIComponent(centerSlug)}/schedule`} className="text-teal-800 underline">Weekly schedule</Link><Link href="/teacher/courses" className="text-teal-800 underline">Choose teaching center</Link><Link href="/my-learning" className="text-teal-800 underline">My Learning</Link><Link href="/courses" className="text-teal-800 underline">Course catalogue</Link></nav>
    <header className="mb-8"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Teacher portal</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">Teaching Courses</h1><p className="mt-2 text-sm text-slate-600">Published courses assigned to you in this center.</p></header>
    {loading ? <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading assigned courses…</div> : error ? <section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6"><p className="text-sm text-rose-800">{error}</p><button onClick={() => void load()} className="mt-4 min-h-10 rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white">Try again</button></section> : courses.length === 0 ? <p className="rounded-2xl border border-dashed bg-white p-10 text-center text-sm text-slate-600">No published courses are assigned to you in this center.</p> : <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">{courses.map((course) => <article key={course.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div className="relative aspect-[16/8] bg-slate-100">{course.cover_image_url && <Image src={course.cover_image_url} alt="" fill sizes="(max-width: 768px) 100vw, (max-width: 1280px) 50vw, 33vw" className="object-cover" />}</div><div className="p-5"><p className="text-xs text-slate-500">{[course.language, course.level].filter(Boolean).join(" · ")}</p><h2 className="mt-2 text-xl font-black text-[#102b4c]">{course.title}</h2><p className="mt-2 text-xs capitalize text-slate-600">{course.study_format} · {course.enrollment_mode.replaceAll("_", " ")}</p><p className="mt-2 text-xs text-slate-500">{course.assigned_cohort_count} assigned cohorts</p><Link href={`/teacher/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(course.slug)}`} className="mt-5 flex min-h-11 items-center justify-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white">Open Course</Link></div></article>)}</div>}
  </main>;
}
