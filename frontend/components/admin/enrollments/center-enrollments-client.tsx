"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useEffect, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  apiGetCenterAdminEnrollments,
  type CenterAdminEnrollmentsResponse,
} from "@/lib/admin-enrollments";

export default function CenterEnrollmentsClient({ centerSlug }: { centerSlug: string }) {
  const searchParams = useSearchParams();
  const courseFromUrl = Number(searchParams.get("course_id") || 0);
  const cohortFromUrl = Number(searchParams.get("cohort_id") || 0);

  const [user, setUser] = useState<AuthUser | null>(null);
  const [ready, setReady] = useState(false);
  const [data, setData] = useState<CenterAdminEnrollmentsResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [query, setQuery] = useState("");
  const [activeAt, setActiveAt] = useState(searchParams.get("active_at") === "1");
  const [courseId, setCourseId] = useState(Number.isSafeInteger(courseFromUrl) && courseFromUrl > 0 ? courseFromUrl : 0);
  const [cohortId, setCohortId] = useState(Number.isSafeInteger(cohortFromUrl) && cohortFromUrl > 0 ? cohortFromUrl : 0);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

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
    if (!ready || !allowed) return;
    let alive = true;
    void apiGetCenterAdminEnrollments(centerSlug, {
      search: query,
      activeAt,
      courseId: courseId || undefined,
      cohortId: cohortId || undefined,
      page,
      perPage: 20,
    })
      .then((value) => {
        if (alive) {
          setData(value);
          setError("");
        }
      })
      .catch((reason: unknown) => {
        if (alive) setError(reason instanceof Error ? reason.message : "Failed to load enrollments.");
      })
      .finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [activeAt, allowed, centerSlug, cohortId, courseId, page, query, ready]);

  if (!ready) return <div className="p-10 text-center">Loading enrollments…</div>;
  if (!user) return <div className="p-10 text-center">Sign in required. <Link href="/login">Login</Link></div>;

  const rows = data?.enrollments.data ?? [];
  const lastPage = data?.enrollments.last_page ?? 1;
  const hasFilters = activeAt || courseId > 0 || cohortId > 0 || query.length > 0;

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug}>
      <main className="mx-auto max-w-7xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        <header>
          <p className="text-xs font-bold uppercase text-teal-700">{data?.center.name ?? centerSlug}</p>
          <h1 className="mt-1 text-2xl font-black text-[#092443]">Course Enrollments</h1>
          <p className="mt-1 text-sm text-slate-600">Each row is one student-to-course enrollment. A student in two courses appears twice.</p>
        </header>

        {!allowed ? (
          <p className="rounded-xl border p-5">Center administrator access required.</p>
        ) : (
          <>
            <form className="flex flex-wrap items-end gap-3 rounded-xl border bg-white p-4" onSubmit={(event) => { event.preventDefault(); setLoading(true); setQuery(searchInput.trim()); setPage(1); }}>
              <label className="min-w-[220px] flex-1 text-xs font-bold">
                Search student or course
                <input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} className="mt-1 w-full rounded-lg border px-3 py-2 text-sm font-normal" placeholder="Name, email, code, course…" />
              </label>
              <button className="rounded-lg bg-[#092443] px-4 py-2 text-sm font-bold text-white">Search</button>
              <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={activeAt} onChange={(event) => { setLoading(true); setActiveAt(event.target.checked); setPage(1); }} />
                Active now
              </label>
              {hasFilters && (
                <button type="button" onClick={() => { setLoading(true); setSearchInput(""); setQuery(""); setActiveAt(false); setCourseId(0); setCohortId(0); setPage(1); }} className="rounded-lg border px-3 py-2 text-xs font-bold text-slate-600">
                  Clear filters
                </button>
              )}
            </form>

            {(courseId > 0 || cohortId > 0 || activeAt) && (
              <p className="rounded-xl border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-900">
                Showing {activeAt ? "currently active" : "all"} enrollments
                {courseId > 0 ? ` for course #${courseId}` : ""}
                {cohortId > 0 ? ` for group #${cohortId}` : ""}.
              </p>
            )}
            {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}

            <section className="overflow-hidden rounded-xl border bg-white">
              {loading ? <p className="p-8 text-center">Loading…</p> : rows.length === 0 ? <p className="p-8 text-center">No enrollment records match these filters.</p> : (
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[760px] text-left text-sm">
                    <thead className="bg-slate-50 text-xs uppercase">
                      <tr><th className="px-4 py-3">Student</th><th className="px-4 py-3">Course</th><th className="px-4 py-3">Group</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Start</th></tr>
                    </thead>
                    <tbody className="divide-y">
                      {rows.map((record) => (
                        <tr key={record.id}>
                          <td className="px-4 py-3">
                            <Link className="font-bold hover:underline" href={record.student ? `/admin/centers/${encodeURIComponent(centerSlug)}/students/${record.student.id}` : "#"}>
                              {record.student?.name ?? "Student"}
                            </Link>
                            <p className="text-xs text-slate-500">{record.student?.student_code ?? "—"} · {record.student?.email ?? "—"}</p>
                          </td>
                          <td className="px-4 py-3">{record.course?.title ?? "Course"}</td>
                          <td className="px-4 py-3">{record.cohort?.name ?? "Individual"}</td>
                          <td className="px-4 py-3 capitalize">{record.status.replaceAll("_", " ")}</td>
                          <td className="px-4 py-3">{record.start_at ? new Date(record.start_at).toLocaleDateString() : "—"}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <div className="flex items-center justify-between border-t px-4 py-3 text-xs">
                <span>{data?.enrollments.total ?? 0} records</span>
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
