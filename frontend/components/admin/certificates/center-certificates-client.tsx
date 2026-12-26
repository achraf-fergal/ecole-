"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  apiGetCenterAdminCertificates,
  apiRevokeCenterAdminCertificate,
  type CenterAdminCertificatesResponse,
  type CertificatePeriod,
} from "@/lib/admin-certificates";

const VALID_PERIODS: CertificatePeriod[] = ["7d", "30d", "90d"];

export default function CenterCertificatesClient({ centerSlug }: { centerSlug: string }) {
  const searchParams = useSearchParams();
  const requestedPeriod = searchParams.get("period");
  const requestedCourseId = Number(searchParams.get("course_id") || 0);
  const requestedStatus = searchParams.get("status");

  const [user, setUser] = useState<AuthUser | null>(null);
  const [ready, setReady] = useState(false);
  const [data, setData] = useState<CenterAdminCertificatesResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"issued" | "revoked">(
    requestedStatus === "revoked" ? "revoked" : "issued"
  );
  const [period, setPeriod] = useState<CertificatePeriod | "">(
    VALID_PERIODS.includes(requestedPeriod as CertificatePeriod) ? requestedPeriod as CertificatePeriod : ""
  );
  const [courseId] = useState(Number.isSafeInteger(requestedCourseId) && requestedCourseId > 0 ? requestedCourseId : 0);
  const [page, setPage] = useState(1);
  const [refreshVersion, setRefreshVersion] = useState(0);
  const [loading, setLoading] = useState(true);
  const [revokingId, setRevokingId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const requestSequence = useRef(0);

  useEffect(() => {
    let alive = true;
    void apiGetMe()
      .then((value) => { if (alive) setUser(value); })
      .catch((reason: unknown) => { if (alive) setError(reason instanceof Error ? reason.message : "Authentication required."); })
      .finally(() => { if (alive) setReady(true); });
    return () => { alive = false; };
  }, []);

  const allowed = Boolean(user && hasCenterRole(
    user.centers.find((center) => center.slug === centerSlug),
    "center_admin"
  ));

  useEffect(() => {
    if (!ready || !user || !allowed) return;
    let alive = true;
    const requestId = ++requestSequence.current;

    void apiGetCenterAdminCertificates(centerSlug, {
      search,
      status,
      period: period || undefined,
      courseId: courseId || undefined,
      page,
      perPage: 20,
    })
      .then((response) => {
        if (alive && requestId === requestSequence.current) {
          setData(response);
          setError("");
        }
      })
      .catch((reason: unknown) => {
        if (alive && requestId === requestSequence.current) {
          setError(reason instanceof Error ? reason.message : "Failed to load certificates.");
          setData(null);
        }
      })
      .finally(() => {
        if (alive && requestId === requestSequence.current) setLoading(false);
      });

    return () => {
      alive = false;
      requestSequence.current += 1;
    };
  }, [allowed, centerSlug, courseId, page, period, ready, refreshVersion, search, status, user]);

  async function revokeCertificate(certificateId: number): Promise<void> {
    const reason = window.prompt("Reason for revocation (optional):");
    if (reason === null) return;
    if (!window.confirm("Revoke this certificate? Public verification will show it as revoked.")) return;

    setRevokingId(certificateId);
    setError("");
    try {
      await apiRevokeCenterAdminCertificate(centerSlug, certificateId, reason);
      setLoading(true);
      setRefreshVersion((current) => current + 1);
    } catch (cause: unknown) {
      setError(cause instanceof Error ? cause.message : "Failed to revoke certificate.");
    } finally {
      setRevokingId(null);
    }
  }

  if (!ready) return <div className="p-10 text-center">Loading certificates…</div>;
  if (!user) return <div className="p-10 text-center">Sign in required. <Link href="/login">Login</Link></div>;

  const rows = data?.certificates.data ?? [];
  const lastPage = data?.certificates.last_page ?? 1;

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug}>
      <main className="mx-auto max-w-7xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        <header>
          <p className="text-xs font-bold uppercase text-teal-700">{data?.center.name ?? centerSlug}</p>
          <h1 className="mt-1 text-2xl font-black text-[#092443]">Certificates</h1>
          <p className="mt-1 text-sm text-slate-600">Center-wide issued and revoked records across every course.</p>
        </header>

        {!allowed ? <p className="rounded-xl border p-5">Center administrator access required.</p> : (
          <>
            <form className="flex flex-wrap items-end gap-3 rounded-xl border bg-white p-4" onSubmit={(event) => { event.preventDefault(); setSearch(searchInput.trim()); setLoading(true); setPage(1); }}>
              <label className="min-w-[220px] flex-1 text-xs font-bold">
                Search student, course or certificate
                <input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} className="mt-1 w-full rounded-lg border px-3 py-2 text-sm font-normal" placeholder="Name, course, certificate number…" />
              </label>
              <button className="rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white">Search</button>
              <label className="text-xs font-bold">Status
                <select value={status} onChange={(event) => { setStatus(event.target.value as "issued" | "revoked"); setLoading(true); setPage(1); }} className="mt-1 block rounded-lg border bg-white px-3 py-2 text-sm">
                  <option value="issued">Valid / issued</option>
                  <option value="revoked">Revoked</option>
                </select>
              </label>
              <label className="text-xs font-bold">Period
                <select value={period} onChange={(event) => { setPeriod(event.target.value as CertificatePeriod | ""); setLoading(true); setPage(1); }} className="mt-1 block rounded-lg border bg-white px-3 py-2 text-sm">
                  <option value="">All time</option>
                  <option value="7d">Last 7 days</option>
                  <option value="30d">Last 30 days</option>
                  <option value="90d">Last 90 days</option>
                </select>
              </label>
              {courseId > 0 && <span className="rounded-lg bg-teal-50 px-3 py-2 text-xs font-semibold text-teal-800">Course filter #{courseId}</span>}
            </form>

            {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}

            <section className="overflow-hidden rounded-xl border bg-white">
              {loading ? <p className="p-8 text-center">Loading…</p> : rows.length === 0 ? <p className="p-8 text-center">No certificates match these filters.</p> : (
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[850px] text-left text-sm">
                    <thead className="bg-slate-50 text-xs uppercase">
                      <tr><th className="px-4 py-3">Certificate</th><th className="px-4 py-3">Student</th><th className="px-4 py-3">Course</th><th className="px-4 py-3">Issued</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Action</th></tr>
                    </thead>
                    <tbody className="divide-y">
                      {rows.map((record) => (
                        <tr key={record.id}>
                          <td className="px-4 py-3 font-bold">{record.certificate_number}</td>
                          <td className="px-4 py-3">
                            <Link className="font-semibold hover:underline" href={record.student_id ? `/admin/centers/${encodeURIComponent(centerSlug)}/students/${record.student_id}` : "#"}>{record.student_name}</Link>
                            <p className="text-xs text-slate-500">{record.student_code ?? "—"}</p>
                          </td>
                          <td className="px-4 py-3">{record.course_slug ? <Link className="hover:underline" href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(record.course_slug)}?section=certificates`}>{record.course_title}</Link> : record.course_title}</td>
                          <td className="px-4 py-3">{record.issued_at ? new Date(record.issued_at).toLocaleDateString() : "—"}</td>
                          <td className="px-4 py-3 capitalize">{record.status}</td>
                          <td className="px-4 py-3">
                            {record.status === "issued" ? (
                              <button type="button" disabled={revokingId === record.id} onClick={() => void revokeCertificate(record.id)} className="rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-bold text-rose-700 disabled:opacity-50">
                                {revokingId === record.id ? "Revoking…" : "Revoke"}
                              </button>
                            ) : <span className="text-xs text-slate-400">No action</span>}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <div className="flex items-center justify-between border-t px-4 py-3 text-xs">
                <span>{data?.certificates.total ?? 0} certificates</span>
                <div className="flex gap-2">
                  <button disabled={page <= 1 || loading} onClick={() => { setLoading(true); setPage((current) => current - 1); }} className="rounded border px-3 py-1 disabled:opacity-40">Previous</button>
                  <span>Page {page}/{lastPage}</span>
                  <button disabled={page >= lastPage || loading} onClick={() => { setLoading(true); setPage((current) => current + 1); }} className="rounded border px-3 py-1 disabled:opacity-40">Next</button>
                </div>
              </div>
            </section>
          </>
        )}
      </main>
    </DashboardLayout>
  );
}
