"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetCenterAdminCertificates, type CertificatePeriod, type CertificateStatus, type CenterAdminCertificatesResponse } from "@/lib/admin-certificates";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { useCallback, useEffect, useRef, useState } from "react";
const PAGE_SIZE = 15;

export default function CertificateDirectoryClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const rawPeriod = searchParams.get("period") ?? "30d";

  const initialPeriod: CertificatePeriod =
    ["7d", "30d", "90d", "all"].includes(rawPeriod)
      ? rawPeriod as CertificatePeriod
      : "30d";
  
  const rawStatus = searchParams.get("status") ?? "all";
  
  const initialStatus: CertificateStatus =
    ["all", "issued", "revoked"].includes(rawStatus)
      ? rawStatus as CertificateStatus
      : "all";
  const [user, setUser] = useState<AuthUser | null>(null);
  const requestSequence = useRef(0);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminCertificatesResponse | null>(null);
  const [period, setPeriod] = useState<CertificatePeriod>(initialPeriod);
  const [status, setStatus] = useState<CertificateStatus>(initialStatus);
    const [courseId, setCourseId] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    apiGetMe().then((me) => {
      if (!active) return;
      if (!me) { router.replace(`/login?redirect=${encodeURIComponent(`/admin/centers/${centerSlug}/certificates`)}`); return; }
      setUser(me);
      const center = resolveActiveCenter(me, centerSlug);
      if (!hasCenterRole(center, "center_admin")) { router.replace(me.is_platform_admin ? "/admin/learning" : "/my-learning"); return; }
      setAuthResolved(true);
    }).catch(() => router.replace("/login"));
    return () => { active = false; };
  }, [centerSlug, router]);

  const load = useCallback(async () => {
    const requestId = ++requestSequence.current;
  
    setLoading(true);
  
    try {
      const result = await apiGetCenterAdminCertificates(
        centerSlug,
        {
          search,
          status,
          period,
          courseId: courseId ? Number(courseId) : undefined,
          page,
          perPage: PAGE_SIZE,
        }
      );
  
      if (requestId !== requestSequence.current) {
        return;
      }
  
      setData(result);
      setError("");
    } catch (reason) {
      if (requestId !== requestSequence.current) {
        return;
      }
  
      setError(
        reason instanceof Error
          ? reason.message
          : "Unable to load center certificates."
      );
  
      setData(null);
    } finally {
      if (requestId === requestSequence.current) {
        setLoading(false);
      }
    }
  }, [centerSlug, courseId, page, period, search, status]);
  useEffect(() => {
    if (!authResolved) return;
    const sequenceRef = requestSequence;
    const timer = window.setTimeout(() => { void load(); }, 0);

    return () => {
      window.clearTimeout(timer);
      sequenceRef.current++;
    };
  }, [authResolved, load]);

  if (!authResolved || !user) return <div className="flex min-h-screen items-center justify-center text-sm text-slate-600">Loading certificates…</div>;
  const rows = data?.certificates.data ?? [];
  return <DashboardLayout user={user} activeCenterSlug={centerSlug} onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/dashboard`)}>
    <main className="space-y-6">
      <header><Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/dashboard`} className="text-sm font-semibold text-teal-700 hover:underline">← Center dashboard</Link><h1 className="mt-3 text-2xl font-extrabold text-[#092443]">Certificates</h1><p className="mt-1 text-sm text-slate-600">Center-wide issued and revoked certificate records.</p></header>
      <section className="flex flex-wrap gap-3 rounded-2xl border border-slate-200 bg-white p-4">
        <input aria-label="Search certificates" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} onKeyDown={(event) => { if (event.key === "Enter") { setPage(1); setSearch(searchInput); } }} placeholder="Search number, student, course" className="min-w-64 rounded-lg border px-3 py-2 text-sm" />
        <button onClick={() => { setPage(1); setSearch(searchInput); }} className="rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white">Search</button>
        <select aria-label="Certificate period" value={period} onChange={(event) => { setPeriod(event.target.value as CertificatePeriod); setPage(1); }} className="rounded-lg border px-3 py-2 text-sm"><option value="7d">Last 7 days</option><option value="30d">Last 30 days</option><option value="90d">Last 90 days</option><option value="all">All time</option></select>
        <select aria-label="Certificate status" value={status} onChange={(event) => { setStatus(event.target.value as CertificateStatus); setPage(1); }} className="rounded-lg border px-3 py-2 text-sm"><option value="all">All statuses</option><option value="issued">Issued</option><option value="revoked">Revoked</option></select>
        <select aria-label="Course filter" value={courseId} onChange={(event) => { setCourseId(event.target.value); setPage(1); }} className="rounded-lg border px-3 py-2 text-sm"><option value="">All courses</option>{data?.filter_options.courses.map((course) => <option key={course.id} value={course.id}>{course.title}</option>)}</select>
      </section>
      {error && <p role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">{error}</p>}
      <section className="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
        {loading ? <p className="p-6 text-sm text-slate-500">Loading certificate records…</p> : rows.length === 0 ? <p className="p-6 text-sm text-slate-500">No certificates match these filters.</p> : <table className="w-full min-w-[800px] text-left text-sm"><thead><tr className="border-b text-xs uppercase text-slate-500"><th className="p-4">Certificate</th><th className="p-4">Student</th><th className="p-4">Course</th><th className="p-4">Issued</th><th className="p-4">Status</th><th className="p-4">Revocation</th></tr></thead><tbody className="divide-y divide-slate-100">{rows.map((item) => <tr key={item.id}><td className="p-4 font-bold text-[#092443]">{item.certificate_number}</td><td className="p-4"><div className="font-semibold">{item.student.name ?? "—"}</div><div className="text-xs text-slate-500">{item.student.student_code ?? item.student.email ?? ""}</div></td><td className="p-4">{item.course.slug ? <Link className="hover:underline" href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(item.course.slug)}`}>{item.course.title}</Link> : item.course.title}</td><td className="p-4">{item.issued_at ? new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeZone: data?.center.timezone || "UTC" }).format(new Date(item.issued_at)) : "—"}</td><td className="p-4"><span className={item.status === "issued" ? "rounded-full bg-emerald-50 px-2 py-1 text-xs font-bold text-emerald-800" : "rounded-full bg-rose-50 px-2 py-1 text-xs font-bold text-rose-800"}>{item.status}</span></td><td className="p-4 text-slate-600">{item.revocation_reason ?? "—"}</td></tr>)}</tbody></table>}
        {data && data.certificates.last_page > 1 && <div className="flex items-center justify-between border-t p-4 text-sm"><span>Page {data.certificates.current_page} of {data.certificates.last_page} · {data.certificates.total} records</span><div className="flex gap-2"><button disabled={page <= 1} onClick={() => setPage((value) => value - 1)} className="rounded border px-3 py-1 disabled:opacity-40">Previous</button><button disabled={page >= data.certificates.last_page} onClick={() => setPage((value) => value + 1)} className="rounded border px-3 py-1 disabled:opacity-40">Next</button></div></div>}
      </section>
    </main>
  </DashboardLayout>;
}
