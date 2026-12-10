"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiGetCenterAdminTeachers,
  type CenterAdminTeachersResponse,
} from "@/lib/admin-teachers";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { getMembershipStatusMeta } from "./teachers-helpers.mjs";

const PAGE_SIZE = 15;

const STATUS_OPTIONS = [
  { value: "", label: "All statuses" },
  { value: "active", label: "Active" },
  { value: "suspended", label: "Suspended" },
  { value: "inactive", label: "Inactive" },
] as const;

export default function TeachersDirectoryClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const initialStatusParam = searchParams.get("status") ?? "";
  const initialStatusFilter = ["active", "suspended", "inactive"].includes(initialStatusParam)
    ? initialStatusParam
    : "";

  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminTeachersResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState(initialStatusFilter);
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const requestSeq = useRef(0);

  useEffect(() => {
    let active = true;
    void apiGetMe()
      .then((currentUser) => {
        if (active) setUser(currentUser);
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Authentication required.");
      })
      .finally(() => {
        if (active) setAuthResolved(true);
      });
    return () => {
      active = false;
    };
  }, []);

  const canManage = Boolean(
    user && hasCenterRole(user.centers.find((center) => center.slug === centerSlug), "center_admin")
  );
  const trainingAssignmentsHref = `/admin/training-assignments?center=${encodeURIComponent(centerSlug)}`;

  // Debounce searchInput changes (300ms) while preserving explicit form submit
  useEffect(() => {
    const trimmed = searchInput.trim();
    if (trimmed === search) return;
    const timer = window.setTimeout(() => {
      setSearch(trimmed);
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [search, searchInput]);

  const loadTeachers = useCallback(async () => {
    const reqId = ++requestSeq.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminTeachers(centerSlug, {
        search,
        status: statusFilter,
        page,
        perPage: PAGE_SIZE,
      });
      if (reqId !== requestSeq.current) return;
      setData(response);
      setError("");
    } catch (reason: unknown) {
      if (reqId === requestSeq.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load center teachers.");
        setData(null);
      }
    } finally {
      if (reqId === requestSeq.current) setIsLoading(false);
    }
  }, [centerSlug, page, search, statusFilter]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) return;
    const timer = window.setTimeout(() => {
      void loadTeachers();
    }, 0);
    return () => {
      window.clearTimeout(timer);
      requestSeq.current += 1;
    };
  }, [authResolved, canManage, loadTeachers, user]);

  function handleClearFilters() {
    setSearchInput("");
    setSearch("");
    setStatusFilter("");
    setPage(1);
  }

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading teacher directory…
      </div>
    );
  }

  if (!user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-slate-50 p-6">
        <div className="max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-lg font-black text-[#102b4c]">Sign in required</h1>
          <Link
            href="/login"
            className="mt-5 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white"
          >
            Go to login
          </Link>
        </div>
      </main>
    );
  }

  const teachers = data?.teachers.data ?? [];
  const totalPages = data?.teachers.last_page ?? 1;
  const totalTeachers = data?.teachers.total ?? 0;
  const hasActiveFilters = Boolean(search || statusFilter);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/teachers`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Teachers access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">
            Only active center administrators for this center can view the teacher directory.
          </p>
        </section>
      ) : (
        <div className="space-y-6">
          {/* Header */}
          <header className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <p className="text-xs font-extrabold tracking-widest text-[#0e8988] uppercase">
                {data?.center.name ?? centerSlug}
              </p>
              <h1 className="mt-1 text-2xl font-black text-[#102b4c]">Teacher Directory</h1>
              <p className="mt-1 text-sm text-slate-600">
                Inspect center teacher memberships, active course and cohort assignments, scheduled future assignments, and assignment history.
              </p>
            </div>
            <Link
              href={trainingAssignmentsHref}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
            >
              Training Assignments
            </Link>
          </header>

          {/* Search & Membership Status Filter */}
          <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
            <form
              onSubmit={(event) => {
                event.preventDefault();
                setSearch(searchInput.trim());
                setPage(1);
              }}
              className="grid gap-3 md:grid-cols-3"
            >
              <div className="md:col-span-2">
                <label htmlFor="teachers-search" className="block text-[11px] font-bold text-slate-500">
                  Search name or email
                </label>
                <div className="mt-1 flex gap-2">
                  <input
                    id="teachers-search"
                    type="search"
                    value={searchInput}
                    onChange={(event) => setSearchInput(event.target.value)}
                    placeholder="Search teachers…"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-[#0e8988] focus:outline-none"
                  />
                  {searchInput && (
                    <button
                      type="button"
                      onClick={() => {
                        setSearchInput("");
                        setSearch("");
                        setPage(1);
                      }}
                      className="shrink-0 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
                    >
                      Clear
                    </button>
                  )}
                  <button
                    type="submit"
                    className="shrink-0 rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                  >
                    Search
                  </button>
                </div>
              </div>

              <div>
                <label htmlFor="teachers-status" className="block text-[11px] font-bold text-slate-500">
                  Membership status
                </label>
                <select
                  id="teachers-status"
                  value={statusFilter}
                  onChange={(event) => {
                    setStatusFilter(event.target.value);
                    setPage(1);
                  }}
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm focus:border-[#0e8988] focus:outline-none"
                >
                  {STATUS_OPTIONS.map((opt) => (
                    <option key={opt.value || "all"} value={opt.value}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </div>
            </form>

            <div className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
              <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Quick membership filters">
                {STATUS_OPTIONS.map((opt) => {
                  const active = statusFilter === opt.value;
                  return (
                    <button
                      key={opt.value || "all"}
                      type="button"
                      onClick={() => {
                        setStatusFilter(opt.value);
                        setPage(1);
                      }}
                      className={`rounded-full px-3 py-1 text-xs font-bold transition ${
                        active
                          ? "bg-[#092443] text-white"
                          : "border border-slate-200 bg-slate-50 text-slate-600 hover:border-[#0e8988] hover:text-[#102b4c]"
                      }`}
                    >
                      {opt.label}
                    </button>
                  );
                })}
              </div>

              {!isLoading && !error && (
                <p className="text-xs font-semibold text-slate-500">
                  {totalTeachers} {totalTeachers === 1 ? "teacher" : "teachers"} found
                  {data?.center.effective_date ? ` · As of ${data.center.effective_date}` : ""}
                </p>
              )}
            </div>
          </section>

          {error && (
            <section
              role="alert"
              className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"
            >
              <span>{error}</span>
              <button
                type="button"
                onClick={() => void loadTeachers()}
                className="rounded-xl border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-bold text-rose-800 hover:bg-rose-100"
              >
                Retry
              </button>
            </section>
          )}

          {/* Directory Listing */}
          {isLoading ? (
            <div className="space-y-3" aria-label="Loading teachers">
              {[1, 2, 3].map((item) => (
                <div
                  key={item}
                  className="h-24 animate-pulse rounded-2xl border border-slate-200 bg-white p-5"
                />
              ))}
            </div>
          ) : teachers.length === 0 ? (
            <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
              <h2 className="text-base font-black text-[#102b4c]">
                {hasActiveFilters ? "No matching teachers found" : "No teachers in this center yet"}
              </h2>
              <p className="mt-1 text-sm text-slate-500">
                {hasActiveFilters
                  ? "Try adjusting your search query or membership status filter."
                  : "Assign the teacher role to a center member to include them in this directory."}
              </p>
              {hasActiveFilters && (
                <div className="mt-4 flex justify-center">
                  <button
                    type="button"
                    onClick={handleClearFilters}
                    className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                  >
                    Clear filters
                  </button>
                </div>
              )}
            </div>
          ) : (
            <div className="space-y-4">
              {/* Desktop Table */}
              <div className="hidden overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs md:block">
                <table className="w-full border-collapse text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-200 bg-slate-50 text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">
                      <th className="px-5 py-3.5">Teacher</th>
                      <th className="px-4 py-3.5">Membership</th>
                      <th className="px-4 py-3.5">Course Assignments</th>
                      <th className="px-4 py-3.5">Cohort Assignments</th>
                      <th className="px-4 py-3.5">Assigned Courses</th>
                      <th className="px-4 py-3.5">Scheduled / History</th>
                      <th className="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {teachers.map((item) => {
                      const teacherId = item.user?.id ?? item.membership.id;
                      const profileHref = `/admin/centers/${encodeURIComponent(centerSlug)}/teachers/${teacherId}`;
                      const membershipMeta = getMembershipStatusMeta(item.membership.status);
                      return (
                        <tr
                          key={item.membership.id}
                          onClick={() => router.push(profileHref)}
                          className="cursor-pointer hover:bg-slate-50/70"
                        >
                          <td className="px-5 py-4">
                            <Link
                              href={profileHref}
                              onClick={(event) => event.stopPropagation()}
                              className="font-black text-[#102b4c] hover:text-[#0e8988] hover:underline"
                            >
                              {item.user?.name ?? "Teacher"}
                            </Link>
                            <p className="mt-0.5 text-xs text-slate-500">
                              {item.user?.email ?? "—"}
                            </p>
                          </td>
                          <td className="px-4 py-4">
                            <span
                              className={`inline-flex rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${membershipMeta.badgeClass}`}
                            >
                              {membershipMeta.label}
                            </span>
                          </td>
                          <td className="px-4 py-4 text-xs font-bold text-[#102b4c]">
                            {item.assignment_counts.current_course_assignments}
                          </td>
                          <td className="px-4 py-4 text-xs font-bold text-[#102b4c]">
                            {item.assignment_counts.current_cohort_assignments}
                          </td>
                          <td className="px-4 py-4 text-xs font-bold text-[#0e8988]">
                            {item.assignment_counts.assigned_courses}
                          </td>
                          <td className="px-4 py-4 text-xs text-slate-600">
                            <span>{item.assignment_counts.scheduled_assignments} scheduled</span>
                            <span className="mx-1.5 text-slate-300">·</span>
                            <span>{item.assignment_counts.historical_assignments} history</span>
                          </td>
                          <td className="px-5 py-4 text-right">
                            <Link
                              href={profileHref}
                              onClick={(event) => event.stopPropagation()}
                              className="inline-flex rounded-xl bg-[#092443] px-3.5 py-1.5 text-xs font-bold text-white hover:bg-[#123b64]"
                            >
                              View profile
                            </Link>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Mobile Cards */}
              <div className="space-y-3 md:hidden">
                {teachers.map((item) => {
                  const teacherId = item.user?.id ?? item.membership.id;
                  const profileHref = `/admin/centers/${encodeURIComponent(centerSlug)}/teachers/${teacherId}`;
                  const membershipMeta = getMembershipStatusMeta(item.membership.status);
                  return (
                    <article
                      key={item.membership.id}
                      className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs"
                    >
                      <div className="flex items-start justify-between gap-3">
                        <div>
                          <Link
                            href={profileHref}
                            className="text-base font-black text-[#102b4c] hover:text-[#0e8988]"
                          >
                            {item.user?.name ?? "Teacher"}
                          </Link>
                          <p className="mt-0.5 text-xs text-slate-500">
                            {item.user?.email ?? "—"}
                          </p>
                        </div>
                        <span
                          className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${membershipMeta.badgeClass}`}
                        >
                          {membershipMeta.label}
                        </span>
                      </div>

                      <div className="mt-3 grid grid-cols-2 gap-2 text-xs text-slate-600">
                        <span>
                          <strong>{item.assignment_counts.current_course_assignments}</strong> course assignments
                        </span>
                        <span>
                          <strong>{item.assignment_counts.current_cohort_assignments}</strong> cohort assignments
                        </span>
                        <span>
                          <strong>{item.assignment_counts.assigned_courses}</strong> assigned courses
                        </span>
                        <span>
                          <strong>{item.assignment_counts.scheduled_assignments}</strong> scheduled ·{" "}
                          <strong>{item.assignment_counts.historical_assignments}</strong> history
                        </span>
                      </div>

                      <div className="mt-4">
                        <Link
                          href={profileHref}
                          className="block w-full rounded-xl bg-[#092443] px-3 py-2 text-center text-xs font-bold text-white"
                        >
                          View profile
                        </Link>
                      </div>
                    </article>
                  );
                })}
              </div>

              {totalPages > 1 && (
                <div className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600">
                  <span>
                    Page {data?.teachers.current_page ?? page} of {totalPages}
                  </span>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      disabled={page <= 1}
                      onClick={() => setPage((p) => Math.max(1, p - 1))}
                      className="rounded-lg border border-slate-200 px-3 py-1.5 font-bold disabled:opacity-40"
                    >
                      Previous
                    </button>
                    <button
                      type="button"
                      disabled={page >= totalPages}
                      onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                      className="rounded-lg border border-slate-200 px-3 py-1.5 font-bold disabled:opacity-40"
                    >
                      Next
                    </button>
                  </div>
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </DashboardLayout>
  );
}
