"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { apiGetMe, type AuthUser } from "@/lib/auth";

export default function TeacherCenterSelectionClient() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;
    apiGetMe().then((current) => {
      if (!active) return;
      if (!current) {
        router.replace("/login?redirect=%2Fteacher%2Fcourses");
        return;
      }
      setUser(current);
      setLoading(false);
    });
    return () => { active = false; };
  }, [router]);

  const centers = user?.centers.filter((center) => center.status === "active" && center.center_status === "active" && center.roles.some((role) => role.key === "teacher")) ?? [];

  return <main className="mx-auto min-h-screen max-w-6xl px-4 py-10 sm:px-6">
    <nav className="mb-8 flex flex-wrap gap-4 text-sm font-bold"><Link className="text-teal-800 underline" href="/my-learning">My Learning</Link><Link className="text-teal-800 underline" href="/courses">Course catalogue</Link></nav>
    <header><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Teacher portal</p><h1 className="mt-2 text-3xl font-black text-[#102b4c]">Choose a teaching center</h1><p className="mt-2 text-sm text-slate-600">Your assigned courses are kept separate by center.</p></header>
    {loading ? <p className="mt-8 rounded-2xl border bg-white p-6 text-sm text-slate-500">Loading your centers…</p> : centers.length === 0 ? <section className="mt-8 rounded-2xl border border-dashed bg-white p-8 text-center"><h2 className="font-black text-[#102b4c]">No active teaching centers</h2><p className="mt-2 text-sm text-slate-600">Ask a center administrator to activate your Teacher membership.</p></section> : <div className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{centers.map((center) => <Link key={center.id} href={`/teacher/centers/${encodeURIComponent(center.slug)}/courses`} className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:border-teal-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"><h2 className="text-lg font-black text-[#102b4c]">{center.name}</h2><p className="mt-2 text-sm text-slate-600">View assigned teaching courses</p></Link>)}</div>}
  </main>;
}
