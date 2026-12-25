"use client";

import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useMemo, useState } from "react";
import { getMyLearning, LearningApiError, type MyLearningCourse } from "@/lib/learning";
import PlacementTestsClient from "./placement-tests-client";

export default function MyLearningClient() {
  const router = useRouter();
  const [courses, setCourses] = useState<MyLearningCourse[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [sort, setSort] = useState<"recent" | "title">("recent");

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

  const visibleCourses = useMemo(() => {
    const query = search.trim().toLocaleLowerCase();
    return courses.filter(({ center, course }) => !query || course.title.toLocaleLowerCase().includes(query) || center.name.toLocaleLowerCase().includes(query))
      .sort((a, b) => sort === "title"
        ? a.course.title.localeCompare(b.course.title)
        : (b.progress.last_accessed_at ?? "").localeCompare(a.progress.last_accessed_at ?? ""));
  }, [courses, search, sort]);

  return <main className="mx-auto min-h-screen max-w-7xl px-4 py-10 sm:px-6">
    <nav className="mb-8 flex flex-wrap gap-4 text-sm font-bold"><Link href="/my-learning/schedule" className="text-teal-800 underline">Weekly schedule</Link><Link href="/teacher/courses" className="text-teal-800 underline">Teaching Courses</Link><Link href="/courses" className="text-teal-800 underline">Course catalogue</Link></nav>
    <header className="mb-8"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Student portal</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">My Learning</h1><p className="mt-2 text-sm text-slate-600">Continue your enrolled courses across your learning centers.</p></header>
    {!loading && !error && courses.length > 0 && <div className="mb-5 flex flex-col gap-3 sm:flex-row"><label className="flex-1"><span className="sr-only">Search courses or centers</span><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search courses or centers" className="min-h-11 w-full rounded-xl border border-slate-300 bg-white px-4 text-sm outline-none focus-visible:ring-2 focus-visible:ring-teal-700" /></label><label className="text-sm font-semibold text-slate-700"><span className="sr-only">Sort courses</span><select value={sort} onChange={(event) => setSort(event.target.value as "recent" | "title")} className="min-h-11 rounded-xl border border-slate-300 bg-white px-3 focus-visible:ring-2 focus-visible:ring-teal-700"><option value="recent">Recently accessed</option><option value="title">Course title</option></select></label></div>}
    {loading ? <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading your courses…</div> : error ? <section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6"><p className="text-sm text-rose-800">{error}</p><button onClick={() => void load()} className="mt-4 min-h-10 rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Try again</button></section> : courses.length === 0 ? <section className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center"><h2 className="text-xl font-black text-[#102b4c]">No active courses yet</h2><p className="mt-2 text-sm text-slate-600">Courses assigned to your student profile will appear here.</p><Link href="/courses" className="mt-5 inline-flex min-h-11 items-center rounded-lg bg-[#0e8988] px-5 py-3 text-sm font-bold text-white">Browse courses</Link></section> : visibleCourses.length === 0 ? <p className="rounded-2xl border border-dashed bg-white p-8 text-center text-sm text-slate-600">No courses match that search.</p> : <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">{visibleCourses.map(({ center, course, progress }) => <article key={`${center.id}:${course.id}`} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div className="relative aspect-[16/8] bg-slate-100">{course.cover_image_url ? <Image src={course.cover_image_url} alt="" fill sizes="(max-width: 768px) 100vw, (max-width: 1280px) 50vw, 33vw" className="object-cover" /> : <div className="flex h-full items-center justify-center text-sm font-semibold text-slate-400">Course cover</div>}</div><div className="p-5"><p className="text-xs font-bold text-teal-800">{center.name}</p><h2 className="mt-1 text-xl font-black text-[#102b4c]">{course.title}</h2><p className="mt-2 text-xs text-slate-500">{[course.language, course.level, course.study_format].filter(Boolean).join(" · ")}</p><div className="mt-5 flex items-center justify-between text-xs"><span className="font-bold text-slate-600">Lesson progress · {progress.completed_lessons} of {progress.total_lessons}</span><span className="font-black text-teal-800">{progress.percentage}%</span></div><div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label={`${course.title} lesson progress`} aria-valuenow={progress.percentage} aria-valuemin={0} aria-valuemax={100}><div className="h-full bg-teal-600" style={{ width: `${progress.percentage}%` }} /></div>{progress.total_assessments > 0 && <p className="mt-3 text-xs text-slate-600">Module assessments: {progress.completed_assessments} of {progress.total_assessments} passed</p>}{progress.last_accessed_at && <p className="mt-3 text-[11px] text-slate-500">Last accessed {new Date(progress.last_accessed_at).toLocaleDateString()}</p>}<Link href={`/learn/centers/${encodeURIComponent(center.slug)}/courses/${encodeURIComponent(course.slug)}`} className="mt-5 flex min-h-11 items-center justify-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Continue Learning</Link></div></article>)}</div>}
    <PlacementTestsClient />
  </main>;
}
