"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiGetCenterAdminCourses,
  type CenterAdminCourse,
  type CenterAdminCourseListResponse,
} from "@/lib/admin";
import { apiGetMe, type AuthUser } from "@/lib/auth";

const PAGE_SIZE = 12;
const STATUS_FILTERS = [
  { label: "All", value: "" },
  { label: "Draft", value: "draft" },
  { label: "Published", value: "published" },
  { label: "Archived", value: "archived" },
];

function statusLabel(status: CenterAdminCourse["status"]): string {
  return status.charAt(0).toUpperCase() + status.slice(1);
}

function formatLabel(format: CenterAdminCourse["study_format"]): string {
  return { online: "Online", in_person: "In person", hybrid: "Hybrid" }[format];
}

export default function CourseListClient({ centerSlug }: { centerSlug: string }) {
  const searchParams = useSearchParams();
  const initialStatusParam = searchParams.get("status") ?? "";
  const initialStatus = ["draft", "published", "archived"].includes(initialStatusParam)
    ? initialStatusParam
    : "";

  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminCourseListResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState(initialStatus);
  const [page, setPage] = useState(1);
  const [retryKey, setRetryKey] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const requestSequence = useRef(0);

  useEffect(() => {
    let active = true;
    void apiGetMe()
      .then((currentUser) => { if (active) setUser(currentUser); })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Authentication required.");
      })
      .finally(() => { if (active) setAuthResolved(true); });
    return () => { active = false; };
  }, []);

  const canManage = Boolean(user && hasCenterRole(
    user.centers.find((center) => center.slug === centerSlug),
    "center_admin"
  ));

  const loadCourses = useCallback(async () => {
    const requestId = ++requestSequence.current;
    try {
      const response = await apiGetCenterAdminCourses(centerSlug, {
        search,
        status,
        page,
        perPage: PAGE_SIZE,
      });
      if (requestId === requestSequence.current) {
        setData(response);
        setError("");
      }
    } catch (reason: unknown) {
      if (requestId === requestSequence.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load courses.");
        setData(null);
      }
    } finally {
      if (requestId === requestSequence.current) setIsLoading(false);
    }
  }, [centerSlug, page, search, status]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) {
      return;
    }
    const requestId = window.setTimeout(() => { void loadCourses(); }, 0);
    return () => {
      window.clearTimeout(requestId);
      requestSequence.current += 1;
    };
  }, [authResolved, canManage, loadCourses, retryKey, user]);

  const courses = data?.courses.data ?? [];
  const pagination = data?.courses;
  const clearFilters = () => {
    if (!search && !status) {
      setSearchInput("");
      return;
    }
    setIsLoading(true);
    setError("");
    setSearchInput("");
    setSearch("");
    setStatus("");
    setPage(1);
  };

  if (!authResolved || (isLoading && !data && !error && canManage)) {
    return <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">Loading courses…</div>;
  }

  if (!user) {
    return <div className="mx-auto max-w-xl p-8 text-center text-sm text-rose-700">{error || "Authentication required."}</div>;
  }

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug} showCenterSwitcher={false}>
      <main className="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        <header className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <p className="text-sm font-semibold text-slate-500">{data?.center.name ?? centerSlug}</p>
            <h1 className="mt-1 text-3xl font-extrabold tracking-tight text-[#092443]">My Courses</h1>
            <p className="mt-2 text-sm text-slate-600">Manage courses for your active learning center.</p>
          </div>
          {canManage && <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/new`} className="inline-flex min-h-11 items-center rounded-xl bg-[#092443] px-5 text-sm font-bold text-white hover:bg-[#12385f]">Create Course</Link>}
        </header>

        {!canManage ? (
          <section role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-sm text-rose-800">This center is unavailable or you do not have center administrator access.</section>
        ) : (
          <>
            <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
              <form className="flex flex-col gap-3 sm:flex-row" onSubmit={(event) => { event.preventDefault(); const nextSearch = searchInput.trim(); setIsLoading(true); setError(""); setPage(1); if (search === nextSearch && page === 1) setRetryKey((value) => value + 1); else setSearch(nextSearch); }}>
                <label className="sr-only" htmlFor="course-search">Search by course title or slug</label>
                <input id="course-search" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} placeholder="Search courses by title or slug" className="min-h-11 min-w-0 flex-1 rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-[#0e8988] focus:ring-2 focus:ring-[#0e8988]/15" />
                <button type="submit" className="min-h-11 rounded-xl bg-[#0e8988] px-5 text-sm font-bold text-white hover:bg-[#0b7372]">Search</button>
              </form>
              <div className="mt-4 flex flex-wrap gap-2" aria-label="Course status filters">
                {STATUS_FILTERS.map((filter) => (
                  <button key={filter.value || "all"} type="button" aria-pressed={status === filter.value} onClick={() => { if (status === filter.value && page === 1) return; setIsLoading(true); setError(""); setStatus(filter.value); setPage(1); }} className={`rounded-full px-4 py-2 text-xs font-bold ${status === filter.value ? "bg-[#092443] text-white" : "bg-slate-100 text-slate-600 hover:bg-slate-200"}`}>
                    {filter.label}
                  </button>
                ))}
              </div>
            </section>

            {error && <section role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"><span>{error}</span><button type="button" onClick={() => { setIsLoading(true); setRetryKey((value) => value + 1); }} className="rounded-lg border border-rose-300 px-4 py-2 font-bold hover:bg-rose-100">Retry</button></section>}

            {isLoading ? (
              <p role="status" className="py-10 text-center text-sm font-semibold text-slate-500">Loading courses…</p>
            ) : !error && courses.length === 0 ? (
              <section className="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center">
                <h2 className="text-xl font-bold text-[#092443]">{search || status ? "No courses match these filters" : "Your course workspace is ready"}</h2>
                <p className="mx-auto mt-2 max-w-lg text-sm text-slate-600">{search || status ? "Try a different search or clear the filters to see all courses." : "Create a draft course to start building your center’s learning catalog."}</p>
                {search || status ? <button type="button" onClick={clearFilters} className="mt-5 rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-50">Clear filters</button> : <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/new`} className="mt-5 inline-flex min-h-11 items-center rounded-xl bg-[#0e8988] px-5 text-sm font-bold text-white hover:bg-[#0b7372]">Create First Course</Link>}
              </section>
            ) : (
              <>
                <section className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                  {courses.map((course) => (
                    <Link key={course.id} href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(course.slug)}`} className="group rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:border-[#0e8988]/50 hover:shadow-md">
                      <div className="flex items-start justify-between gap-3">
                        <h2 className="text-lg font-bold text-[#092443] group-hover:text-[#0e8988]">{course.title}</h2>
                        <span className={`shrink-0 rounded-full px-3 py-1 text-xs font-bold ${course.status === "published" ? "bg-emerald-100 text-emerald-800" : course.status === "archived" ? "bg-slate-200 text-slate-700" : "bg-amber-100 text-amber-800"}`}>{statusLabel(course.status)}</span>
                      </div>
                      <p className="mt-1 text-xs text-slate-500">/{course.slug}</p>
                      <dl className="mt-5 grid grid-cols-2 gap-x-3 gap-y-4 text-sm">
                        <div><dt className="text-xs font-semibold text-slate-500">Language</dt><dd className="mt-1 font-semibold text-slate-800">{course.language?.name ?? "—"}</dd></div>
                        <div><dt className="text-xs font-semibold text-slate-500">Level</dt><dd className="mt-1 font-semibold text-slate-800">{course.level?.name ?? "—"}</dd></div>
                        <div><dt className="text-xs font-semibold text-slate-500">Format</dt><dd className="mt-1 font-semibold text-slate-800">{formatLabel(course.study_format)}</dd></div>
                        <div><dt className="text-xs font-semibold text-slate-500">Modules</dt><dd className="mt-1 font-semibold text-slate-800">{course.modules_count}</dd></div>
                      </dl>
                    </Link>
                  ))}
                </section>
                {pagination && pagination.last_page > 1 && <nav aria-label="Course pages" className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white p-4"><span className="text-sm text-slate-600">Page {pagination.current_page} of {pagination.last_page} · {pagination.total} courses</span><div className="flex gap-2"><button type="button" disabled={pagination.current_page <= 1 || isLoading} onClick={() => { setIsLoading(true); setPage((value) => Math.max(1, value - 1)); }} className="min-h-10 rounded-lg border border-slate-300 px-4 text-sm font-bold disabled:opacity-40">Previous</button><button type="button" disabled={pagination.current_page >= pagination.last_page || isLoading} onClick={() => { setIsLoading(true); setPage((value) => value + 1); }} className="min-h-10 rounded-lg border border-slate-300 px-4 text-sm font-bold disabled:opacity-40">Next</button></div></nav>}
              </>
            )}
          </>
        )}
      </main>
    </DashboardLayout>
  );
}
