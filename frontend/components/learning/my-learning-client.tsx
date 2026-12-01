"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { getMyLearning, LearningApiError, type MyLearningCourse } from "@/lib/learning";

export default function MyLearningClient() {
  const router = useRouter();
  const [courses, setCourses] = useState<MyLearningCourse[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      setCourses(await getMyLearning());
    } catch (cause) {
      if (cause instanceof LearningApiError && cause.status === 401) {
        router.replace(`/login?redirect=${encodeURIComponent("/my-learning")}`);
        return;
      }
      setError(cause instanceof Error ? cause.message : "Could not load your courses.");
    } finally {
      setLoading(false);
    }
  }, [router]);

  useEffect(() => { const timer = window.setTimeout(() => { void load(); }, 0); return () => window.clearTimeout(timer); }, [load]);

  return <main className="mx-auto min-h-screen max-w-7xl px-4 py-10 sm:px-6">
    <header className="mb-8"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Student portal</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">My Learning</h1><p className="mt-2 text-sm text-slate-600">Continue your courses across your learning centers.</p></header>
    {loading ? <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading your courses…</div> : error ? <section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6"><p className="text-sm text-rose-800">{error}</p><button onClick={() => void load()} className="mt-4 rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white">Try again</button></section> : courses.length === 0 ? <section className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center"><h2 className="text-xl font-black text-[#102b4c]">No active courses yet</h2><p className="mt-2 text-sm text-slate-600">Courses assigned to your student profile will appear here.</p><Link href="/courses" className="mt-5 inline-flex rounded-lg bg-[#0e8988] px-5 py-3 text-sm font-bold text-white">Browse courses</Link></section> : <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">{courses.map(({ center, course, progress }) => <article key={`${center.id}:${course.id}`} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div className="aspect-[16/8] bg-slate-100">{course.cover_image_url && <img src={course.cover_image_url} alt="" className="h-full w-full object-cover"/>}</div><div className="p-5"><p className="text-xs font-bold text-teal-800">{center.name}</p><h2 className="mt-1 text-xl font-black text-[#102b4c]">{course.title}</h2><p className="mt-2 text-xs text-slate-500">{[course.language, course.level, course.study_format].filter(Boolean).join(" · ")}</p><div className="mt-5 flex items-center justify-between text-xs"><span className="font-bold text-slate-600">{progress.completed_lessons} of {progress.total_lessons} lessons</span><span className="font-black text-teal-800">{progress.percentage}%</span></div><div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"><div className="h-full bg-teal-600" style={{ width: `${progress.percentage}%` }}/></div>{progress.last_accessed_at && <p className="mt-3 text-[11px] text-slate-500">Last accessed {new Date(progress.last_accessed_at).toLocaleDateString()}</p>}<Link href={`/learn/centers/${encodeURIComponent(center.slug)}/courses/${encodeURIComponent(course.slug)}`} className="mt-5 flex min-h-11 items-center justify-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white">Continue Learning</Link></div></article>)}</div>}
  </main>;
}
