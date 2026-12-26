"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiGetCenterAdminStudents,
  type CenterAdminStudentRecord,
  type CenterAdminStudentsResponse,
} from "@/lib/admin-students";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import StudentEnrollmentModal from "./student-enrollment-modal";
import {
  formatCenterDateTime,
  getStudentStatusMeta,
  summarizeStudentRecord,
} from "./students-helpers.mjs";

const PAGE_SIZE = 15;

const STATUS_OPTIONS = [
  { value: "", label: "All statuses" },
  { value: "active", label: "Active" },
  { value: "suspended", label: "Suspended" },
  { value: "archived", label: "Archived" },
] as const;

export default function StudentsManagementClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const preselectedStudentId = searchParams.get("student");
  const preselectedCourseId = searchParams.get("course");
  const initialStatusParam = searchParams.get("status") ?? "";
  const initialStatusFilter = ["active", "suspended", "archived"].includes(initialStatusParam)
    ? initialStatusParam
    : "";
  const initialEnrolled = searchParams.get("enrolled") === "1";
  const initialEligible = searchParams.get("eligible") === "1";
  const initialInactiveDays = Number(searchParams.get("inactive_days") || 0);

  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminStudentsResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState(initialStatusFilter);
  const [enrolledOnly, setEnrolledOnly] = useState(initialEnrolled);
  const [eligibleOnly, setEligibleOnly] = useState(initialEligible);
  const [inactiveDays, setInactiveDays] = useState(
    Number.isInteger(initialInactiveDays) && initialInactiveDays >= 1 && initialInactiveDays <= 365 ? initialInactiveDays : 0
  );
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const requestSeq = useRef(0);

  // Separate enrollment modal state (opened only on explicit action or Admissions deep link)
  const [enrollStudent, setEnrollStudent] = useState<CenterAdminStudentRecord | null>(null);
  const [preferredCourseId, setPreferredCourseId] = useState<number | null>(null);
  const appliedPreselect = useRef(false);
  const enrollStudentIdRef = useRef<number | null>(null);

  useEffect(() => {
    enrollStudentIdRef.current = enrollStudent?.id ?? null;
  }, [enrollStudent?.id]);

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
    user && (user.is_platform_admin || hasCenterRole(user.centers.find((center) => center.slug === centerSlug), "center_admin"))
  );

  const openEnrollModal = useCallback(
    (student: CenterAdminStudentRecord, courseId: number | null = null) => {
      setEnrollStudent(student);
      setPreferredCourseId(courseId);
    },
    []
  );

  const loadStudents = useCallback(async () => {
    const reqId = ++requestSeq.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminStudents(centerSlug, {
        search,
        status: statusFilter,
        enrolled: enrolledOnly,
        eligible: eligibleOnly,
        inactiveDays: inactiveDays || undefined,
        page,
        perPage: PAGE_SIZE,
      });
      if (reqId !== requestSeq.current) return;
      setData(response);
      setError("");

      if (!appliedPreselect.current && preselectedStudentId) {
        const match = response.students.data.find((s) => String(s.id) === preselectedStudentId);
        if (match) {
          appliedPreselect.current = true;
          openEnrollModal(match, preselectedCourseId ? Number(preselectedCourseId) : null);
        }
      } else if (enrollStudentIdRef.current !== null) {
        const updated = response.students.data.find((s) => s.id === enrollStudentIdRef.current);
        if (updated) setEnrollStudent(updated);
      }
    } catch (reason: unknown) {
      if (reqId === requestSeq.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load center students.");
        setData(null);
      }
    } finally {
      if (reqId === requestSeq.current) setIsLoading(false);
    }
  }, [centerSlug, enrolledOnly, eligibleOnly, inactiveDays, openEnrollModal, page, preselectedCourseId, preselectedStudentId, search, statusFilter]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) return;
    const timer = window.setTimeout(() => {
      void loadStudents();
    }, 0);
    return () => {
      window.clearTimeout(timer);
      requestSeq.current += 1;
    };
  }, [authResolved, canManage, loadStudents, user]);

  function handleClearFilters() {
    setSearchInput("");
    setSearch("");
    setStatusFilter("");
    setEnrolledOnly(false);
    setEligibleOnly(false);
    setInactiveDays(0);
    setPage(1);
  }

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading student directory…
      </div>
    );
  }

  if (!user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-slate-50 p-6">
        <div className="max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-lg font-black text-[#102b4c]">Sign in required</h1>
          <Link href="/login" className="mt-5 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white">
            Go to login
          </Link>
        </div>
      </main>
    );
  }

  const students = data?.students.data ?? [];
  const totalPages = data?.students.last_page ?? 1;
  const totalStudents = data?.students.total ?? 0;
  const hasActiveFilters = Boolean(search || statusFilter || enrolledOnly || eligibleOnly || inactiveDays);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/students`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Students access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">
            Only active center administrators for this center can manage students.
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
              <h1 className="mt-1 text-2xl font-black text-[#102b4c]">Student Directory</h1>
              <p className="mt-1 text-sm text-slate-600">
                Browse registered student profiles, inspect academic &amp; learning records, and activate course enrollments.
              </p>
            </div>
            <Link
              href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
            >
              Admissions Inbox
            </Link>
          </header>

          {(inactiveDays > 0 || enrolledOnly || eligibleOnly) && (
            <section className="rounded-xl border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-900">
              {inactiveDays > 0
                ? "Showing active enrollments with no recorded lesson or step activity for " + inactiveDays + "+ days."
                : enrolledOnly
                  ? "Showing students with at least one currently active enrollment."
                  : "Showing active profiles with an active center membership."}
            </section>
          )}

          {/* Search & Status Filters */}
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
                <label htmlFor="students-search" className="block text-[11px] font-bold text-slate-500">
                  Search name, email, or student ID
                </label>
                <div className="mt-1 flex gap-2">
                  <input
                    id="students-search"
                    type="search"
                    value={searchInput}
                    onChange={(event) => setSearchInput(event.target.value)}
                    placeholder="Search students…"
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
                <label htmlFor="students-status" className="block text-[11px] font-bold text-slate-500">
                  Profile status
                </label>
                <select
                  id="students-status"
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
              <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Quick status filters">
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
                  {totalStudents} {totalStudents === 1 ? "student" : "students"} found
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
                onClick={() => void loadStudents()}
                className="rounded-xl border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-bold text-rose-800 hover:bg-rose-100"
              >
                Retry
              </button>
            </section>
          )}

          {/* Directory Listing */}
          {isLoading ? (
            <div className="space-y-3" aria-label="Loading students">
              {[1, 2, 3].map((item) => (
                <div
                  key={item}
                  className="h-24 animate-pulse rounded-2xl border border-slate-200 bg-white p-5"
                />
              ))}
            </div>
          ) : students.length === 0 ? (
            <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
              <h2 className="text-base font-black text-[#102b4c]">
                {hasActiveFilters ? "No matching students found" : "No students registered yet"}
              </h2>
              <p className="mt-1 text-sm text-slate-500">
                {hasActiveFilters
                  ? "Try adjusting your search query or status filter."
                  : "Students appear here after accepting their Admissions invitation."}
              </p>
              <div className="mt-4 flex justify-center gap-3">
                {hasActiveFilters ? (
                  <button
                    type="button"
                    onClick={handleClearFilters}
                    className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                  >
                    Clear filters
                  </button>
                ) : (
                  <Link
                    href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`}
                    className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                  >
                    Go to Admissions Inbox
                  </Link>
                )}
              </div>
            </div>
          ) : (
            <div className="space-y-4">
              {/* Desktop Table */}
              <div className="hidden overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs md:block">
                <table className="w-full border-collapse text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-200 bg-slate-50 text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">
                      <th className="px-5 py-3.5">Student</th>
                      <th className="px-4 py-3.5">Status</th>
                      <th className="px-4 py-3.5">Enrollments</th>
                      <th className="px-4 py-3.5">Admissions Handoff</th>
                      <th className="px-4 py-3.5">Joined</th>
                      <th className="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {students.map((student) => {
                      const statusMeta = getStudentStatusMeta(student.status);
                      const summary = summarizeStudentRecord(student);
                      const profileHref = `/admin/centers/${encodeURIComponent(centerSlug)}/students/${student.id}`;
                      return (
                        <tr key={student.id} className="hover:bg-slate-50/70">
                          <td className="px-5 py-4">
                            <Link
                              href={profileHref}
                              className="font-black text-[#102b4c] hover:text-[#0e8988] hover:underline"
                            >
                              {student.user?.name ?? "Student"}
                            </Link>
                            <div className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                              <span className="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700">
                                {student.student_code}
                              </span>
                              <span>{student.user?.email ?? "—"}</span>
                              {student.phone && <span>· {student.phone}</span>}
                            </div>
                            {student.schedule_conflicts?.length ? <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-xs font-semibold text-amber-900">Schedule conflict {student.schedule_conflicts[0].date}: {student.schedule_conflicts[0].first_course} ({student.schedule_conflicts[0].first_start_time}–{student.schedule_conflicts[0].first_end_time}) overlaps {student.schedule_conflicts[0].second_course} ({student.schedule_conflicts[0].second_start_time}–{student.schedule_conflicts[0].second_end_time}){student.schedule_conflicts.length > 1 ? ` · +${student.schedule_conflicts.length - 1} more` : ""}</p> : null}
                          </td>
                          <td className="px-4 py-4">
                            <div className="flex flex-col items-start gap-1">
                              <span
                                className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${statusMeta.badgeClass}`}
                              >
                                {statusMeta.label}
                              </span>
                              <span className="text-[11px] capitalize text-slate-500">
                                Membership: {student.membership?.status ?? "missing"}
                              </span>
                            </div>
                          </td>
                          <td className="px-4 py-4 text-xs text-slate-700">
                            <p className="font-bold text-[#102b4c]">
                              {summary.activeEnrollmentsCount} active
                            </p>
                            <p className="text-slate-500">{summary.totalEnrollmentsCount} total</p>
                          </td>
                          <td className="px-4 py-4 text-xs">
                            {summary.pendingHandoffsCount > 0 ? (
                              <span className="inline-flex rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-800">
                                {summary.pendingHandoffsCount} pending
                              </span>
                            ) : (
                              <span className="text-slate-400">Up to date</span>
                            )}
                          </td>
                          <td className="px-4 py-4 text-xs text-slate-500">
                            {formatCenterDateTime(student.created_at)}
                          </td>
                          <td className="px-5 py-4 text-right">
                            <div className="inline-flex items-center gap-2">
                              <button
                                type="button"
                                onClick={() => openEnrollModal(student)}
                                className="rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                              >
                                Enroll
                              </button>
                              <Link
                                href={profileHref}
                                className="rounded-xl bg-[#092443] px-3.5 py-1.5 text-xs font-bold text-white hover:bg-[#123b64]"
                              >
                                View profile
                              </Link>
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Mobile Cards */}
              <div className="space-y-3 md:hidden">
                {students.map((student) => {
                  const statusMeta = getStudentStatusMeta(student.status);
                  const summary = summarizeStudentRecord(student);
                  const profileHref = `/admin/centers/${encodeURIComponent(centerSlug)}/students/${student.id}`;
                  return (
                    <article
                      key={student.id}
                      className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs"
                    >
                      <div className="flex items-start justify-between gap-3">
                        <div>
                          <Link
                            href={profileHref}
                            className="text-base font-black text-[#102b4c] hover:text-[#0e8988]"
                          >
                            {student.user?.name ?? "Student"}
                          </Link>
                          <p className="mt-0.5 text-xs text-slate-500">
                            {student.student_code} · {student.user?.email ?? "—"}
                          </p>
                        </div>
                        <span
                          className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${statusMeta.badgeClass}`}
                        >
                          {statusMeta.label}
                        </span>
                      </div>

                      <div className="mt-3 flex flex-wrap gap-3 text-xs text-slate-600">
                        <span>
                          <strong>{summary.activeEnrollmentsCount}</strong> active enrollments
                        </span>
                        {summary.pendingHandoffsCount > 0 && (
                          <span className="font-bold text-amber-700">
                            {summary.pendingHandoffsCount} pending handoff
                          </span>
                        )}
                      </div>
                      {student.schedule_conflicts?.length ? <div className="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950"><p className="font-bold">Schedule overlap this week</p>{student.schedule_conflicts.map((conflict, index) => <p key={`${conflict.date}:${index}`} className="mt-1">{conflict.date}: {conflict.first_course} ({conflict.first_start_time}–{conflict.first_end_time}) overlaps {conflict.second_course} ({conflict.second_start_time}–{conflict.second_end_time}).</p>)}</div> : null}

                      <div className="mt-4 flex flex-wrap gap-2">
                        <Link
                          href={profileHref}
                          className="flex-1 rounded-xl bg-[#092443] px-3 py-2 text-center text-xs font-bold text-white"
                        >
                          View profile
                        </Link>
                        <button
                          type="button"
                          onClick={() => openEnrollModal(student)}
                          className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-[#102b4c]"
                        >
                          Enroll
                        </button>
                      </div>
                    </article>
                  );
                })}
              </div>

              {totalPages > 1 && (
                <div className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600">
                  <span>
                    Page {data?.students.current_page ?? page} of {totalPages}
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

      {enrollStudent && data && (
        <StudentEnrollmentModal
          centerSlug={centerSlug}
          student={enrollStudent}
          courseOptions={data.course_options}
          preferredCourseId={preferredCourseId}
          onClose={() => setEnrollStudent(null)}
          onEnrolled={loadStudents}
        />
      )}
    </DashboardLayout>
  );
}
