"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { apiGetMe, type AuthUser } from "@/lib/auth";

export default function LearningPortalChoiceClient() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;
    apiGetMe().then((current) => {
      if (!active) return;
      if (!current) {
        router.replace("/login?redirect=%2Flearning-portal");
        return;
      }
      setUser(current);
      setLoading(false);
    });
    return () => { active = false; };
  }, [router]);

  const centers = user?.centers.filter((center) => center.status === "active" && center.center_status === "active") ?? [];
  const hasStudent = centers.some((center) => center.roles.some((role) => role.key === "student"));
  const hasTeacher = centers.some((center) => center.roles.some((role) => role.key === "teacher"));
  const teacherHref = centers.filter((center) => center.roles.some((role) => role.key === "teacher")).length === 1
    ? `/teacher/centers/${encodeURIComponent(centers.find((center) => center.roles.some((role) => role.key === "teacher"))!.slug)}/courses`
    : "/teacher/courses";

  return <main className="mx-auto min-h-screen max-w-4xl px-4 py-12 sm:px-6">
    <p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Learning portal</p>
    <h1 className="mt-2 text-3xl font-black text-[#102b4c]">Choose where to go</h1>
    <p className="mt-2 text-sm text-slate-600">Your account has access to learning and teaching areas.</p>
    {loading ? <p className="mt-8 rounded-2xl border bg-white p-6 text-sm text-slate-500">Loading your account…</p> : <div className="mt-8 grid gap-4 sm:grid-cols-2">
      {hasStudent && <Link href="/my-learning" className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:border-teal-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"><h2 className="text-xl font-black text-[#102b4c]">My Learning</h2><p className="mt-2 text-sm text-slate-600">Continue your enrolled courses as a student.</p></Link>}
      {hasTeacher && <Link href={teacherHref} className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:border-teal-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"><h2 className="text-xl font-black text-[#102b4c]">Teaching Courses</h2><p className="mt-2 text-sm text-slate-600">Open your assigned courses and teaching centers.</p></Link>}
      {!hasStudent && !hasTeacher && <p className="rounded-2xl border border-dashed p-6 text-sm text-slate-600">No active learning or teaching access is available. <Link className="font-bold text-teal-800 underline" href="/courses">Browse the course catalogue</Link>.</p>}
    </div>}
  </main>;
}
