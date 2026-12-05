"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiEnrollCenterAdminStudent,
  apiGetCenterAdminStudents,
  type CenterAdminCourseOption,
  type CenterAdminStudentRecord,
  type CenterAdminStudentsResponse,
} from "@/lib/admin-students";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  getCohortRemainingSeats,
  getHandoffStateMeta,
  getPricingModeLabel,
  isCohortSelectable,
  requiresFinancialAuthorization,
} from "./students-helpers.mjs";

const PAGE_SIZE = 15;

function formatDate(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleDateString(undefined, { dateStyle: "medium" });
}

export default function StudentsManagementClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const preselectedStudentId = searchParams.get("student");
  const preselectedCourseId = searchParams.get("course");
  const initialStatusParam = searchParams.get("status") ?? "";
  const initialStatusFilter = ["active", "suspended", "archived"].includes(initialStatusParam)
    ? initialStatusParam
    : "";

  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminStudentsResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState(initialStatusFilter);
  const [page, setPage] = useState(1);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const requestSeq = useRef(0);

  // Enrollment panel state
  const [selectedStudent, setSelectedStudent] = useState<CenterAdminStudentRecord | null>(null);
  const [selectedCourseId, setSelectedCourseId] = useState<string>("");
  const [selectedCohortId, setSelectedCohortId] = useState<string>("");
  const [financialConfirmed, setFinancialConfirmed] = useState(false);
  const [financialNote, setFinancialNote] = useState("");
  const [enrolling, setEnrolling] = useState(false);
  const [enrollError, setEnrollError] = useState("");
  const [enrollSuccess, setEnrollSuccess] = useState("");
  const appliedPreselect = useRef(false);
  const selectedStudentIdRef = useRef<number | null>(null);

  useEffect(() => {
    selectedStudentIdRef.current = selectedStudent?.id ?? null;
  }, [selectedStudent?.id]);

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

  const openEnrollPanel = useCallback((student: CenterAdminStudentRecord, preferredCourseId?: number | null) => {
    setSelectedStudent(student);
    const defaultCourseId =
      preferredCourseId ??
      student.requested_courses.find((item) => item.course)?.course?.id ??
      null;
    setSelectedCourseId(defaultCourseId ? String(defaultCourseId) : "");
    setSelectedCohortId("");
    setFinancialConfirmed(false);
    setFinancialNote("");
    setEnrollError("");
    setEnrollSuccess("");
  }, []);

  const loadStudents = useCallback(async () => {
    const reqId = ++requestSeq.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminStudents(centerSlug, {
        search,
        status: statusFilter,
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
          openEnrollPanel(match, preselectedCourseId ? Number(preselectedCourseId) : null);
        }
      } else if (selectedStudentIdRef.current !== null) {
        const updated = response.students.data.find((s) => s.id === selectedStudentIdRef.current);
        if (updated) setSelectedStudent(updated);
      }
    } catch (reason: unknown) {
      if (reqId === requestSeq.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load center students.");
        setData(null);
      }
    } finally {
      if (reqId === requestSeq.current) setIsLoading(false);
    }
  }, [centerSlug, openEnrollPanel, page, preselectedCourseId, preselectedStudentId, search, statusFilter]);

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

  const courseOptions = useMemo(() => data?.course_options ?? [], [data]);
  const selectedCourse: CenterAdminCourseOption | null = useMemo(
    () => courseOptions.find((c) => String(c.id) === selectedCourseId) ?? null,
    [courseOptions, selectedCourseId]
  );

  async function handleEnrollSubmit(event: React.FormEvent) {
    event.preventDefault();
    if (!selectedStudent || !selectedCourse) return;
    setEnrolling(true);
    setEnrollError("");
    setEnrollSuccess("");
    try {
      const matchingLead = selectedStudent.requested_courses.find(
        (item) => item.course?.id === selectedCourse.id
      );
      const res = await apiEnrollCenterAdminStudent(centerSlug, selectedStudent.id, {
        course_id: selectedCourse.id,
        cohort_id: selectedCourse.enrollment_mode === "cohort_based" && selectedCohortId ? Number(selectedCohortId) : null,
        financial_confirmed: financialConfirmed,
        financial_authorization_note: financialNote.trim() || null,
        lead_id: matchingLead?.lead_id ?? null,
      });
      setEnrollSuccess(
        res.already_enrolled
          ? "Student is already actively enrolled in this course."
          : "Course enrollment activated."
      );
      await loadStudents();
    } catch (reason: unknown) {
      setEnrollError(reason instanceof Error ? reason.message : "Unable to activate enrollment.");
    } finally {
      setEnrolling(false);
    }
  }

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading students workspace…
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
            Only active center administrators for this center can manage student enrollments.
          </p>
        </section>
      ) : (
        <div className="space-y-6">
          <header className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <p className="text-xs font-extrabold uppercase tracking-widest text-[#0e8988]">
                {data?.center.name ?? centerSlug}
              </p>
              <h1 className="mt-1 text-2xl font-black text-[#102b4c]">Students & Course Enrollment</h1>
              <p className="mt-1 text-sm text-slate-600">
                Manage converted student identities, verify financial authorization, and activate course access.
              </p>
            </div>
            <Link
              href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
            >
              Admissions Inbox
            </Link>
          </header>

          {/* Search & Status Filter */}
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
                  <button
                    type="submit"
                    className="shrink-0 rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white"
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
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                >
                  <option value="">All statuses</option>
                  <option value="active">Active</option>
                  <option value="suspended">Suspended</option>
                  <option value="archived">Archived</option>
                </select>
              </div>
            </form>
          </section>

          {error && (
            <section role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
              {error}
            </section>
          )}

          <div className="grid gap-6 lg:grid-cols-3">
            {/* Students list */}
            <div className={selectedStudent ? "lg:col-span-2" : "lg:col-span-3"}>
              {isLoading ? (
                <div className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">
                  Loading center students…
                </div>
              ) : students.length === 0 ? (
                <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
                  <h2 className="text-base font-black text-[#102b4c]">No students found</h2>
                  <p className="mt-1 text-sm text-slate-500">
                    Students appear here after accepting their Admissions invitation.
                  </p>
                </div>
              ) : (
                <div className="space-y-4">
                  {students.map((student) => {
                    const isSelected = selectedStudent?.id === student.id;
                    return (
                      <article
                        key={student.id}
                        className={`rounded-2xl border bg-white p-5 shadow-xs transition ${
                          isSelected ? "border-[#0e8988] ring-2 ring-[#0e8988]/15" : "border-slate-200"
                        }`}
                      >
                        <div className="flex flex-wrap items-start justify-between gap-3">
                          <div>
                            <div className="flex flex-wrap items-center gap-2">
                              <h2 className="text-base font-black text-[#102b4c]">
                                {student.user?.name ?? "Student"}
                              </h2>
                              <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-bold text-slate-700">
                                {student.student_code}
                              </span>
                              <span
                                className={`rounded-full px-2.5 py-0.5 text-[11px] font-bold capitalize ${
                                  student.status === "active"
                                    ? "bg-emerald-50 text-emerald-800"
                                    : "bg-rose-50 text-rose-800"
                                }`}
                              >
                                Profile: {student.status}
                              </span>
                              <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold capitalize text-slate-600">
                                Membership: {student.membership?.status ?? "missing"}
                              </span>
                            </div>
                            <p className="mt-1 text-xs text-slate-500">{student.user?.email ?? "—"}</p>
                          </div>

                          <button
                            type="button"
                            onClick={() => openEnrollPanel(student)}
                            className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                          >
                            Enroll in course
                          </button>
                        </div>

                        {/* Requested courses from converted Leads */}
                        {student.requested_courses.length > 0 && (
                          <div className="mt-4 border-t border-slate-100 pt-3">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                              Requested courses from Admissions
                            </p>
                            <div className="mt-2 flex flex-wrap gap-2">
                              {student.requested_courses.map((req) => {
                                const meta = getHandoffStateMeta(req.handoff_state);
                                return (
                                  <div
                                    key={req.lead_id}
                                    className="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs"
                                  >
                                    <span className="font-bold text-slate-800">
                                      {req.course ? req.course.title : "General inquiry"}
                                    </span>
                                    <span className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${meta.badgeClass}`}>
                                      {meta.label}
                                    </span>
                                    {req.course && req.handoff_state !== "active_enrollment" && (
                                      <button
                                        type="button"
                                        onClick={() => openEnrollPanel(student, req.course?.id)}
                                        className="font-bold text-[#0e8988] hover:underline"
                                      >
                                        Select →
                                      </button>
                                    )}
                                  </div>
                                );
                              })}
                            </div>
                          </div>
                        )}

                        {/* Current enrollments */}
                        <div className="mt-4 border-t border-slate-100 pt-3">
                          <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            Course enrollments ({student.enrollments.length})
                          </p>
                          {student.enrollments.length === 0 ? (
                            <p className="mt-1 text-xs text-slate-400">
                              Not enrolled in any course yet. Identity creation alone does not grant learning access.
                            </p>
                          ) : (
                            <ul className="mt-2 space-y-2">
                              {student.enrollments.map((enr) => (
                                <li
                                  key={enr.id}
                                  className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-100 bg-slate-50 px-3 py-2 text-xs"
                                >
                                  <div>
                                    <span className="font-bold text-[#102b4c]">
                                      {enr.course?.title ?? "Course"}
                                    </span>
                                    {enr.cohort && (
                                      <span className="ml-2 text-slate-500">· Group: {enr.cohort.name}</span>
                                    )}
                                    <p className="mt-0.5 text-[11px] text-slate-500">
                                      Enrolled {formatDate(enr.start_at)}
                                      {enr.financial_authorization_note ? ` · ${enr.financial_authorization_note}` : ""}
                                    </p>
                                  </div>
                                  <div className="flex items-center gap-2">
                                    <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold capitalize text-slate-700">
                                      {enr.status}
                                    </span>
                                    <span
                                      className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                        enr.learning_access_active
                                          ? "bg-emerald-50 text-emerald-800"
                                          : "bg-slate-200 text-slate-700"
                                      }`}
                                    >
                                      {enr.learning_access_active ? "Learning access active" : "No learning access"}
                                    </span>
                                  </div>
                                </li>
                              ))}
                            </ul>
                          )}
                        </div>
                      </article>
                    );
                  })}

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

            {/* Enrollment Handoff Panel */}
            {selectedStudent && (
              <aside className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs lg:sticky lg:top-6 lg:self-start">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="text-[10px] font-extrabold uppercase tracking-wider text-[#0e8988]">
                      Enrollment handoff
                    </p>
                    <h2 className="mt-1 text-lg font-black text-[#102b4c]">
                      {selectedStudent.user?.name ?? selectedStudent.student_code}
                    </h2>
                  </div>
                  <button
                    type="button"
                    onClick={() => setSelectedStudent(null)}
                    className="rounded-lg p-1 text-xs font-bold text-slate-400 hover:text-slate-700"
                  >
                    Close
                  </button>
                </div>

                <form onSubmit={(event) => void handleEnrollSubmit(event)} className="mt-4 space-y-4">
                  <div>
                    <label htmlFor="handoff-course" className="block text-xs font-bold text-slate-600">
                      Course
                    </label>
                    <select
                      id="handoff-course"
                      value={selectedCourseId}
                      onChange={(event) => {
                        setSelectedCourseId(event.target.value);
                        setSelectedCohortId("");
                        setFinancialConfirmed(false);
                        setEnrollError("");
                        setEnrollSuccess("");
                      }}
                      className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">Select a course…</option>
                      {courseOptions.map((course) => (
                        <option key={course.id} value={String(course.id)}>
                          {course.title} ({course.status})
                        </option>
                      ))}
                    </select>
                  </div>

                  {selectedCourse && (
                    <>
                      <div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
                        <p>
                          Mode: <span className="font-bold capitalize text-slate-800">{selectedCourse.enrollment_mode.replace("_", " ")}</span>
                        </p>
                        <p className="mt-1">
                          Pricing: <span className="font-bold text-slate-800">{getPricingModeLabel(selectedCourse.pricing_mode, selectedCourse.price, selectedCourse.currency)}</span>
                        </p>
                        {selectedCourse.teachers.length > 0 && (
                          <p className="mt-1">
                            Teachers: <span className="font-semibold text-slate-800">{selectedCourse.teachers.map((t) => t.name).join(", ")}</span>
                          </p>
                        )}
                        {selectedCourse.status !== "published" && (
                          <p className="mt-2 font-bold text-rose-700">
                            This course is {selectedCourse.status} and cannot be activated for learning access until published.
                          </p>
                        )}
                      </div>

                      {selectedCourse.enrollment_mode === "cohort_based" ? (
                        <div>
                          <label htmlFor="handoff-cohort" className="block text-xs font-bold text-slate-600">
                            Class group (Cohort)
                          </label>
                          <select
                            id="handoff-cohort"
                            value={selectedCohortId}
                            onChange={(event) => setSelectedCohortId(event.target.value)}
                            className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                          >
                            <option value="">Select an eligible group…</option>
                            {selectedCourse.cohorts.map((cohort) => {
                              const selectable = isCohortSelectable(cohort);
                              const seats = getCohortRemainingSeats(cohort);
                              return (
                                <option key={cohort.id} value={String(cohort.id)} disabled={!selectable}>
                                  {cohort.name} · {cohort.active_enrollment_count}/{cohort.capacity} ({seats} left) · {cohort.status}
                                  {cohort.teacher ? ` · ${cohort.teacher.name}` : ""}
                                </option>
                              );
                            })}
                          </select>
                        </div>
                      ) : (
                        <p className="text-xs text-slate-500">
                          Individual enrollment — no class group required.
                        </p>
                      )}

                      {requiresFinancialAuthorization(selectedCourse.pricing_mode) && (
                        <div className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-3.5">
                          <p className="text-xs font-bold text-amber-900">
                            Financial authorization required
                          </p>
                          <label className="flex cursor-pointer items-start gap-2 text-xs text-amber-900">
                            <input
                              type="checkbox"
                              checked={financialConfirmed}
                              onChange={(event) => setFinancialConfirmed(event.target.checked)}
                              className="mt-0.5 rounded border-amber-400"
                            />
                            <span>
                              I confirm payment / financial clearance has been verified for this student.
                            </span>
                          </label>
                          <div>
                            <label htmlFor="financial-note" className="block text-[11px] font-bold text-amber-900">
                              Authorization reference / receipt note *
                            </label>
                            <input
                              id="financial-note"
                              type="text"
                              value={financialNote}
                              onChange={(event) => setFinancialNote(event.target.value)}
                              placeholder="e.g. Receipt #2045 or Bank transfer verified"
                              className="mt-1 w-full rounded-xl border border-amber-200 bg-white px-3 py-2 text-xs"
                            />
                          </div>
                        </div>
                      )}
                    </>
                  )}

                  {enrollError && (
                    <p role="alert" className="rounded-xl bg-rose-50 p-3 text-xs font-semibold text-rose-800">
                      {enrollError}
                    </p>
                  )}
                  {enrollSuccess && (
                    <p role="status" className="rounded-xl bg-emerald-50 p-3 text-xs font-semibold text-emerald-800">
                      {enrollSuccess}
                    </p>
                  )}

                  <button
                    type="submit"
                    disabled={enrolling || !selectedCourse || selectedCourse.status !== "published"}
                    className="w-full rounded-xl bg-[#0e8988] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#0b7271] disabled:opacity-50"
                  >
                    {enrolling ? "Activating enrollment…" : "Activate Course Enrollment"}
                  </button>
                </form>
              </aside>
            )}
          </div>
        </div>
      )}
    </DashboardLayout>
  );
}
