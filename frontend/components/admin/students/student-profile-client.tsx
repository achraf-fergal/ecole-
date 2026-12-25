"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiGetCenterAdminStudent,
  type CenterAdminStudentDetailResponse,
} from "@/lib/admin-students";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import StudentEnrollmentModal from "./student-enrollment-modal";
import StudentEnrollmentBillingPanel from "./student-enrollment-billing-panel";
import { chooseBillingHistoryOwners } from "./student-billing-helpers.mjs";
import {
  buildStudentHistoryEvents,
  formatCenterDateTime,
  getEnrollmentStatusMeta,
  getHandoffStateMeta,
  getPricingModeLabel,
  getStudentStatusMeta,
  summarizeStudentRecord,
} from "./students-helpers.mjs";

type ProfileSection = "overview" | "academic" | "payments" | "learning" | "history";

const PROFILE_SECTIONS: Array<{ id: ProfileSection; label: string }> = [
  { id: "overview", label: "Overview" },
  { id: "academic", label: "Academic" },
  { id: "payments", label: "Payments" },
  { id: "learning", label: "Learning" },
  { id: "history", label: "History" },
];

function toSafeTelHref(value: string | null): string | null {
  if (!value) return null;
  const normalized = value.trim().replace(/[^\d+]/g, "");
  if (!/^\+?\d{7,15}$/.test(normalized)) return null;
  return `tel:${normalized}`;
}

function toWhatsAppHref(value: string | null): string | null {
  if (!value) return null;
  const trimmed = value.trim();
  if (!trimmed.startsWith("+")) return null;
  const digits = trimmed.replace(/\D/g, "");
  if (!/^[1-9]\d{7,14}$/.test(digits)) return null;
  return `https://wa.me/${digits}`;
}

export default function StudentProfileClient({
  centerSlug,
  studentId,
}: {
  centerSlug: string;
  studentId: string;
}) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [detail, setDetail] = useState<CenterAdminStudentDetailResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const [activeSection, setActiveSection] = useState<ProfileSection>("overview");
  const [enrollModalOpen, setEnrollModalOpen] = useState(false);
  const [preferredCourseId, setPreferredCourseId] = useState<number | null>(null);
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

  const activeCenter = useMemo(
    () => (user ? resolveActiveCenter(user, centerSlug) : null),
    [centerSlug, user]
  );

  const canManage = Boolean(user && (user.is_platform_admin || hasCenterRole(activeCenter, "center_admin")));

  const loadStudent = useCallback(async () => {
    const reqId = ++requestSeq.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminStudent(centerSlug, studentId);
      if (reqId !== requestSeq.current) return;
      setDetail(response);
      setError("");
    } catch (reason: unknown) {
      if (reqId === requestSeq.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load student profile.");
        setDetail(null);
      }
    } finally {
      if (reqId === requestSeq.current) setIsLoading(false);
    }
  }, [centerSlug, studentId]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) return;
    const timer = window.setTimeout(() => {
      void loadStudent();
    }, 0);
    return () => {
      window.clearTimeout(timer);
      requestSeq.current += 1;
    };
  }, [authResolved, canManage, loadStudent, user]);

  const student = detail?.student ?? null;
  const courseOptions = detail?.course_options ?? [];
  const centerName = activeCenter?.name ?? centerSlug;
  const localeParam = searchParams.get("locale");
  const billingLocale: "en" | "fr" | "ar" = localeParam === "fr" || localeParam === "ar" ? localeParam : "en";
  const summary = useMemo(() => summarizeStudentRecord(student), [student]);
  const historyEvents = useMemo(() => buildStudentHistoryEvents(student), [student]);
  const billingHistoryOwners = useMemo(
    () => chooseBillingHistoryOwners(student?.enrollments ?? []),
    [student?.enrollments]
  );

  const openEnrollModal = (courseId: number | null = null) => {
    setPreferredCourseId(courseId);
    setEnrollModalOpen(true);
  };

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading student profile…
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

  const directoryHref = `/admin/centers/${encodeURIComponent(centerSlug)}/students`;
  const studentStatusMeta = getStudentStatusMeta(student?.status);
  const telHref = toSafeTelHref(student?.phone ?? null);
  const whatsAppHref = toWhatsAppHref(student?.phone ?? null);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/students`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Student profile access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">
            Only active center administrators for this center can view student profiles.
          </p>
        </section>
      ) : (
        <div className="space-y-6">
          {/* Breadcrumb */}
          <nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <Link href={directoryHref} className="font-bold text-[#0e8988] hover:underline">
              Student Directory
            </Link>
            <span aria-hidden="true">/</span>
            <span className="font-semibold text-slate-700">
              {student ? student.user?.name ?? student.student_code : `Student #${studentId}`}
            </span>
          </nav>
          {student && <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/students/${student.id}/placement-tests`} className="inline-flex min-h-10 items-center rounded-lg border border-teal-700 px-4 text-sm font-bold text-teal-800">Placement tests and assignment</Link>}

          {isLoading ? (
            <div className="space-y-4">
              <div className="h-36 animate-pulse rounded-2xl border border-slate-200 bg-white p-6" />
              <div className="h-64 animate-pulse rounded-2xl border border-slate-200 bg-white p-6" />
            </div>
          ) : error || !student ? (
            <section
              role="alert"
              className="rounded-2xl border border-rose-200 bg-white p-8 text-center shadow-xs"
            >
              <h1 className="text-lg font-black text-[#102b4c]">Unable to load student profile</h1>
              <p className="mt-2 text-sm text-rose-700">{error || "Student record not found."}</p>
              <div className="mt-5 flex flex-wrap justify-center gap-3">
                <button
                  type="button"
                  onClick={() => void loadStudent()}
                  className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                >
                  Retry
                </button>
                <Link
                  href={directoryHref}
                  className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                >
                  Back to Student Directory
                </Link>
              </div>
            </section>
          ) : (
            <>
              {student.schedule_conflicts?.length ? <section role="status" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950"><h2 className="font-bold">Weekly schedule conflicts</h2><p className="mt-1">This student has overlapping published classes. Enrollment remains active; review the timetable with the student.</p><ul className="mt-2 list-inside list-disc space-y-1">{student.schedule_conflicts.map((conflict, index) => <li key={`${conflict.date}:${index}`}>{conflict.date}: {conflict.first_course} ({conflict.first_start_time}–{conflict.first_end_time}) overlaps {conflict.second_course} ({conflict.second_start_time}–{conflict.second_end_time}).</li>)}</ul></section> : null}
              {/* Profile Header */}
              <header className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                  <div>
                    <p className="text-xs font-extrabold tracking-widest text-[#0e8988] uppercase">
                      {centerName}
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-2.5">
                      <h1 className="text-2xl font-black text-[#102b4c]">
                        {student.user?.name ?? "Student"}
                      </h1>
                      <span className="rounded-full bg-slate-100 px-3 py-0.5 text-xs font-bold text-slate-700">
                        {student.student_code}
                      </span>
                      <span
                        className={`rounded-full border px-2.5 py-0.5 text-xs font-bold ${studentStatusMeta.badgeClass}`}
                      >
                        Profile: {studentStatusMeta.label}
                      </span>
                      <span className="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-xs font-semibold capitalize text-slate-600">
                        Membership: {student.membership?.status ?? "missing"}
                      </span>
                    </div>
                    <p className="mt-2 text-sm text-slate-600">
                      {student.user?.email ?? "No email on record"}
                      {student.phone ? ` · ${student.phone}` : ""}
                      {" · Joined "}
                      {formatCenterDateTime(student.created_at)}
                    </p>
                  </div>

                  <div className="flex flex-wrap items-center gap-2">
                    {student.user?.email && (
                      <a
                        href={`mailto:${student.user.email}`}
                        className="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                      >
                        Email
                      </a>
                    )}
                    {telHref && (
                      <a
                        href={telHref}
                        className="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                      >
                        Call
                      </a>
                    )}
                    {whatsAppHref && (
                      <a
                        href={whatsAppHref}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                      >
                        WhatsApp
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={() => openEnrollModal(null)}
                      className="rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-bold text-white hover:bg-[#0b7271]"
                    >
                      Activate Enrollment
                    </button>
                  </div>
                </div>

                {/* Section Tabs */}
                <div
                  role="tablist"
                  aria-label="Student profile sections"
                  className="mt-6 flex flex-wrap gap-2 border-t border-slate-100 pt-4"
                >
                  {PROFILE_SECTIONS.map((section) => {
                    const isActive = activeSection === section.id;
                    return (
                      <button
                        key={section.id}
                        type="button"
                        role="tab"
                        id={`tab-${section.id}`}
                        aria-selected={isActive}
                        aria-controls={`panel-${section.id}`}
                        onClick={() => setActiveSection(section.id)}
                        className={`rounded-xl px-4 py-2 text-xs font-bold transition ${
                          isActive
                            ? "bg-[#092443] text-white"
                            : "border border-slate-200 bg-white text-slate-600 hover:border-[#0e8988] hover:text-[#102b4c]"
                        }`}
                      >
                        {section.id === "payments"
                          ? billingLocale === "fr" ? "Paiements" : billingLocale === "ar" ? "المدفوعات" : section.label
                          : section.label}
                      </button>
                    );
                  })}
                </div>
              </header>

              {/* Section 1: Overview */}
              {activeSection === "overview" && (
                <section
                  id="panel-overview"
                  role="tabpanel"
                  aria-labelledby="tab-overview"
                  className="space-y-6"
                >
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                      <p className="text-xs font-bold text-slate-500">Active Enrollments</p>
                      <p className="mt-1 text-2xl font-black text-[#092443]">
                        {summary.activeEnrollmentsCount}
                      </p>
                    </div>
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                      <p className="text-xs font-bold text-slate-500">Active Learning Access</p>
                      <p className="mt-1 text-2xl font-black text-[#0e8988]">
                        {summary.activeLearningCount}
                      </p>
                    </div>
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                      <p className="text-xs font-bold text-slate-500">Pending Admissions Handoffs</p>
                      <p className="mt-1 text-2xl font-black text-amber-700">
                        {summary.pendingHandoffsCount}
                      </p>
                    </div>
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                      <p className="text-xs font-bold text-slate-500">Total Enrollments</p>
                      <p className="mt-1 text-2xl font-black text-slate-700">
                        {summary.totalEnrollmentsCount}
                      </p>
                    </div>
                  </div>

                  <div className="grid gap-6 lg:grid-cols-2">
                    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                      <h2 className="text-base font-black text-[#102b4c]">Student Identity</h2>
                      <dl className="mt-4 space-y-3 text-sm">
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Full name</dt>
                          <dd className="font-semibold text-slate-800">{student.user?.name ?? "—"}</dd>
                        </div>
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Student ID</dt>
                          <dd className="font-semibold text-slate-800">{student.student_code}</dd>
                        </div>
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Email</dt>
                          <dd className="font-semibold text-slate-800">{student.user?.email ?? "—"}</dd>
                        </div>
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Phone</dt>
                          <dd className="font-semibold text-slate-800">{student.phone ?? "Not provided"}</dd>
                        </div>
                        <div className="flex justify-between gap-4">
                          <dt className="text-slate-500">Created at</dt>
                          <dd className="font-semibold text-slate-800">
                            {formatCenterDateTime(student.created_at)}
                          </dd>
                        </div>
                      </dl>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                      <h2 className="text-base font-black text-[#102b4c]">Center Membership</h2>
                      <dl className="mt-4 space-y-3 text-sm">
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Center</dt>
                          <dd className="font-semibold text-slate-800">{centerName}</dd>
                        </div>
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">Membership status</dt>
                          <dd className="font-semibold capitalize text-slate-800">
                            {student.membership?.status ?? "missing"}
                          </dd>
                        </div>
                        <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                          <dt className="text-slate-500">User account status</dt>
                          <dd className="font-semibold capitalize text-slate-800">
                            {student.user?.status ?? "—"}
                          </dd>
                        </div>
                        <div className="flex justify-between gap-4">
                          <dt className="text-slate-500">Center roles</dt>
                          <dd className="font-semibold text-slate-800">
                            {student.membership?.roles?.length
                              ? student.membership.roles.join(", ")
                              : "None"}
                          </dd>
                        </div>
                      </dl>
                    </div>
                  </div>
                </section>
              )}

              {/* Section 2: Academic */}
              {activeSection === "academic" && (
                <section
                  id="panel-academic"
                  role="tabpanel"
                  aria-labelledby="tab-academic"
                  className="space-y-6"
                >
                  {/* Converted Admissions Requests */}
                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                      <div>
                        <h2 className="text-base font-black text-[#102b4c]">
                          Admissions Handoffs ({student.requested_courses.length})
                        </h2>
                        <p className="mt-0.5 text-xs text-slate-500">
                          Course requests converted from Admissions leads.
                        </p>
                      </div>
                    </div>

                    {student.requested_courses.length === 0 ? (
                      <p className="mt-4 text-sm text-slate-500">
                        No converted Admissions requests linked to this student profile.
                      </p>
                    ) : (
                      <div className="mt-4 space-y-3">
                        {student.requested_courses.map((req) => {
                          const meta = getHandoffStateMeta(req.handoff_state);
                          return (
                            <div
                              key={req.lead_id}
                              className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs"
                            >
                              <div>
                                <div className="flex flex-wrap items-center gap-2">
                                  <span className="text-sm font-bold text-[#102b4c]">
                                    {req.course ? req.course.title : "General inquiry"}
                                  </span>
                                  <span
                                    className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${meta.badgeClass}`}
                                  >
                                    {meta.label}
                                  </span>
                                </div>
                                <p className="mt-1 text-slate-500">
                                  Lead #{req.lead_id} · Converted {formatCenterDateTime(req.converted_at)}
                                  {req.course
                                    ? ` · ${req.course.enrollment_mode.replace("_", " ")} · ${getPricingModeLabel(req.course.pricing_mode)}`
                                    : ""}
                                </p>
                              </div>

                              <div className="flex flex-wrap items-center gap-2">
                                <Link
                                  href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions/${req.lead_id}`}
                                  className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-bold text-slate-700 hover:border-[#0e8988]"
                                >
                                  View Lead
                                </Link>
                                {req.course && req.handoff_state !== "active_enrollment" && (
                                  <button
                                    type="button"
                                    onClick={() => openEnrollModal(req.course?.id ?? null)}
                                    className="rounded-lg bg-[#0e8988] px-3 py-1.5 font-bold text-white hover:bg-[#0b7271]"
                                  >
                                    Activate Enrollment
                                  </button>
                                )}
                              </div>
                            </div>
                          );
                        })}
                      </div>
                    )}
                  </div>

                  {/* Course Enrollments */}
                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                      <div>
                        <h2 className="text-base font-black text-[#102b4c]">
                          Course Enrollments ({student.enrollments.length})
                        </h2>
                        <p className="mt-0.5 text-xs text-slate-500">
                          Enrollment records and financial authorization notes.
                        </p>
                      </div>
                      <button
                        type="button"
                        onClick={() => openEnrollModal(null)}
                        className="rounded-xl bg-[#092443] px-3.5 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                      >
                        New Enrollment
                      </button>
                    </div>

                    {student.enrollments.length === 0 ? (
                      <p className="mt-4 text-sm text-slate-500">
                        Not enrolled in any course yet. Identity creation alone does not grant learning access.
                      </p>
                    ) : (
                      <div className="mt-4 space-y-3">
                        {student.enrollments.map((enr) => {
                          const enrMeta = getEnrollmentStatusMeta(enr.status);
                          return (
                            <div
                              key={enr.id}
                              className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs"
                            >
                              <div className="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                  <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-sm font-bold text-[#102b4c]">
                                      {enr.course?.title ?? "Course"}
                                    </span>
                                    <span
                                      className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${enrMeta.badgeClass}`}
                                    >
                                      {enrMeta.label}
                                    </span>
                                    {enr.cohort && (
                                      <span className="rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-[11px] font-semibold text-slate-700">
                                        Group: {enr.cohort.name} ({enr.cohort.status})
                                      </span>
                                    )}
                                  </div>
                                  <p className="mt-1.5 text-slate-600">
                                    Started: {formatCenterDateTime(enr.start_at)}
                                    {enr.end_at ? ` · Ends: ${formatCenterDateTime(enr.end_at)}` : ""}
                                  </p>
                                  {enr.financial_confirmed_at && (
                                    <p className="mt-1 text-slate-600">
                                      Financial authorization: {formatCenterDateTime(enr.financial_confirmed_at)}
                                      {enr.financial_authorization_note
                                        ? ` · ${enr.financial_authorization_note}`
                                        : ""}
                                    </p>
                                  )}
                                </div>
                              </div>
                            </div>
                          );
                        })}
                      </div>
                    )}
                  </div>
                </section>
              )}

              {activeSection === "payments" && (
                <section
                  id="panel-payments"
                  role="tabpanel"
                  aria-labelledby="tab-payments"
                  className="space-y-4"
                >
                  <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div>
                        <h2 className="text-base font-black text-[#102b4c]">
                          {billingLocale === "fr" ? "Paiements par inscription" : billingLocale === "ar" ? "المدفوعات حسب التسجيل" : "Payments by Enrollment"}
                        </h2>
                        <p className="mt-1 text-xs text-slate-500">
                          {billingLocale === "fr"
                            ? "Chaque cours conserve son propre historique de paiement. Les transferts de groupe partagent une seule continuité de facturation."
                            : billingLocale === "ar"
                              ? "لكل دورة سجل مدفوعات مستقل. وتحتفظ التحويلات بين المجموعات بسجل فوترة مشترك واحد."
                              : "Each course keeps its own payment history. Cohort transfers share one continuous billing history."}
                        </p>
                      </div>
                      <label className="flex items-center gap-2 text-[11px] font-semibold text-slate-600">
                        <span>{billingLocale === "fr" ? "Langue" : billingLocale === "ar" ? "اللغة" : "Language"}</span>
                        <select
                          value={billingLocale}
                          onChange={(event) => {
                            const query = new URLSearchParams(searchParams.toString());
                            query.set("locale", event.target.value);
                            router.replace(`${window.location.pathname}?${query.toString()}`, { scroll: false });
                          }}
                          className="min-h-9 rounded-lg border border-slate-200 bg-white px-2 text-xs font-bold text-slate-700"
                        >
                          <option value="en">English</option>
                          <option value="fr">Français</option>
                          <option value="ar">العربية</option>
                        </select>
                      </label>
                    </div>
                  </div>
                  {student.enrollments.length === 0 ? (
                    <p className="rounded-2xl border border-dashed border-slate-200 bg-white p-6 text-sm text-slate-500">
                      {billingLocale === "fr" ? "Aucune inscription." : billingLocale === "ar" ? "لا توجد تسجيلات." : "No Enrollments."}
                    </p>
                  ) : (
                    <div className="space-y-3">
                      {student.enrollments.map((enrollment) => {
                        const lineageId = enrollment.billing_lineage_id ?? enrollment.id;
                        const ownerId = billingHistoryOwners.get(lineageId);
                        if (ownerId !== enrollment.id) {
                          return (
                            <div key={enrollment.id} className="rounded-xl border border-slate-200 bg-white p-4 text-xs">
                              <h3 className="font-bold text-[#102b4c]">{enrollment.course?.title ?? "Course"}{enrollment.cohort ? ` · ${enrollment.cohort.name}` : ""}</h3>
                              <p className="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-slate-600">
                                {billingLocale === "fr"
                                  ? "Cet Enrollment fait partie d'un transfert de groupe. Son historique partagé apparaît une seule fois sur l'inscription la plus récente."
                                  : billingLocale === "ar"
                                    ? "هذا التسجيل جزء من تحويل مجموعة. يظهر سجل الدفع المشترك مرة واحدة ضمن أحدث تسجيل."
                                    : "This Enrollment is part of a Cohort transfer. Its shared payment history appears once on the most recent Enrollment."}
                              </p>
                            </div>
                          );
                        }
                        return (
                          <StudentEnrollmentBillingPanel
                            key={enrollment.id}
                            centerSlug={centerSlug}
                            centerTimezone={detail?.center_timezone ?? ""}
                            enrollment={enrollment}
                            locale={billingLocale}
                          />
                        );
                      })}
                    </div>
                  )}
                </section>
              )}

              {/* Section 3: Learning */}
              {activeSection === "learning" && (
                <section
                  id="panel-learning"
                  role="tabpanel"
                  aria-labelledby="tab-learning"
                  className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
                >
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                      <h2 className="text-base font-black text-[#102b4c]">Learning Access, Progress, Exams &amp; Certificates</h2>
                      <p className="mt-0.5 text-xs text-slate-500">
                        Live course access, required lesson step completion, assessment attempts, and issued certificates.
                      </p>
                    </div>
                  </div>

                  {student.enrollments.length === 0 ? (
                    <div className="mt-4 rounded-xl border border-dashed border-slate-300 p-6 text-center">
                      <p className="text-sm font-semibold text-slate-700">No active learning access</p>
                      <p className="mt-1 text-xs text-slate-500">
                        Activate a course enrollment to grant the student access to course lessons.
                      </p>
                      <button
                        type="button"
                        onClick={() => openEnrollModal(null)}
                        className="mt-4 rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-bold text-white hover:bg-[#0b7271]"
                      >
                        Activate Enrollment
                      </button>
                    </div>
                  ) : (
                    <div className="mt-4 space-y-3">
                      {student.enrollments.map((enr) => {
                        const progress = (student.course_progress ?? []).find(
                          (item) => item.course_id === enr.course?.id
                        );
                        return (
                          <div
                            key={enr.id}
                            className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs"
                          >
                            <div className="min-w-0 flex-1">
                              <p className="text-sm font-bold text-[#102b4c]">
                                {enr.course?.title ?? "Course"}
                              </p>
                              <p className="mt-1 text-slate-500">
                                Mode: {enr.course?.enrollment_mode.replace("_", " ") ?? "—"}
                                {enr.cohort ? ` · Group: ${enr.cohort.name}` : ""}
                              </p>
                              {progress && (
                                <div className="mt-2 max-w-xs">
                                  <div className="flex items-center justify-between text-[11px] font-semibold text-slate-600">
                                    <span>
                                      Progress: {progress.completed_required_steps}/{progress.total_required_steps} required steps
                                    </span>
                                    <span>
                                      {progress.percentage !== null ? `${progress.percentage}%` : "No required steps"}
                                    </span>
                                  </div>
                                  {progress.percentage !== null && (
                                    <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-slate-200">
                                      <div
                                        className="h-full rounded-full bg-[#0e8988]"
                                        style={{ width: `${Math.min(100, Math.max(0, progress.percentage))}%` }}
                                      />
                                    </div>
                                  )}
                                </div>
                              )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                              <span
                                className={`rounded-full px-3 py-1 text-[11px] font-bold ${
                                  enr.learning_access_active
                                    ? "bg-emerald-50 text-emerald-800"
                                    : "bg-slate-200 text-slate-700"
                                }`}
                              >
                                {enr.learning_access_active ? "Learning access active" : "No learning access"}
                              </span>
                              {enr.course?.slug && (
                                <Link
                                  href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(enr.course.slug)}`}
                                  className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-bold text-[#102b4c] hover:border-[#0e8988]"
                                >
                                  Manage Course
                                </Link>
                              )}
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  )}

                  {/* Exam Attempts */}
                  <div className="mt-6 border-t border-slate-200 pt-5">
                    <h3 className="text-sm font-black text-[#102b4c]">
                      Exam &amp; Assessment Attempts ({(student.exam_attempts ?? []).length})
                    </h3>
                    {(student.exam_attempts ?? []).length === 0 ? (
                      <p className="mt-2 text-xs text-slate-500">No assessment or final exam attempts recorded yet.</p>
                    ) : (
                      <div className="mt-3 space-y-2">
                        {(student.exam_attempts ?? []).map((attempt) => (
                          <div
                            key={attempt.id}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs"
                          >
                            <div>
                              <p className="font-bold text-[#102b4c]">
                                {attempt.exercise_title} · Attempt #{attempt.attempt_number}
                              </p>
                              <p className="mt-0.5 text-slate-500">
                                {attempt.course_title ?? "Course"}
                                {attempt.submitted_at ? ` · Submitted ${formatCenterDateTime(attempt.submitted_at)}` : ""}
                              </p>
                            </div>
                            <div className="flex items-center gap-2">
                              {attempt.percentage !== null && (
                                <span className="font-bold text-[#102b4c]">
                                  {attempt.percentage}%
                                </span>
                              )}
                              <span
                                className={`rounded-full px-2.5 py-0.5 text-[11px] font-bold ${
                                  attempt.passed === true
                                    ? "bg-emerald-50 text-emerald-800"
                                    : attempt.passed === false
                                      ? "bg-rose-50 text-rose-700"
                                      : "bg-slate-200 text-slate-700"
                                }`}
                              >
                                {attempt.passed === true ? "Passed" : attempt.passed === false ? "Not passed" : attempt.status}
                              </span>
                            </div>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>

                  {/* Certificates */}
                  <div className="mt-6 border-t border-slate-200 pt-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <h3 className="text-sm font-black text-[#102b4c]">
                        Certificates ({(student.certificates ?? []).length})
                      </h3>
                      <Link
                        href={`/admin/centers/${encodeURIComponent(centerSlug)}/certificates?search=${encodeURIComponent(student.student_code)}`}
                        className="text-xs font-bold text-[#0e8988] hover:underline"
                      >
                        Open Certificates Directory →
                      </Link>
                    </div>
                    {(student.certificates ?? []).length === 0 ? (
                      <p className="mt-2 text-xs text-slate-500">No certificates issued to this student yet.</p>
                    ) : (
                      <div className="mt-3 space-y-2">
                        {(student.certificates ?? []).map((cert) => (
                          <div
                            key={cert.id}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs"
                          >
                            <div>
                              <p className="font-bold text-[#102b4c]">
                                {cert.course_title} · <span className="font-mono">{cert.certificate_number}</span>
                              </p>
                              <p className="mt-0.5 text-slate-500">
                                Issued {formatCenterDateTime(cert.issued_at)}
                                {cert.revoked_at ? ` · Revoked ${formatCenterDateTime(cert.revoked_at)}` : ""}
                              </p>
                            </div>
                            <span
                              className={`rounded-full px-2.5 py-0.5 text-[11px] font-bold capitalize ${
                                cert.status === "issued"
                                  ? "bg-emerald-50 text-emerald-800"
                                  : "bg-rose-50 text-rose-700"
                              }`}
                            >
                              {cert.status}
                            </span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </section>
              )}

              {/* Section 4: History */}
              {activeSection === "history" && (
                <section
                  id="panel-history"
                  role="tabpanel"
                  aria-labelledby="tab-history"
                  className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
                >
                  <h2 className="text-base font-black text-[#102b4c]">Student Timeline</h2>
                  <p className="mt-0.5 text-xs text-slate-500">
                    Chronological events recorded from profile creation, Admissions conversion, and enrollments.
                  </p>

                  {historyEvents.length === 0 ? (
                    <p className="mt-4 text-sm text-slate-500">No recorded timeline events yet.</p>
                  ) : (
                    <ol className="mt-4 space-y-3">
                      {historyEvents.map((event) => (
                        <li
                          key={event.id}
                          className="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs"
                        >
                          <div>
                            <p className="text-sm font-bold text-[#102b4c]">{event.title}</p>
                            <p className="mt-1 text-slate-600">{event.detail}</p>
                            {event.leadId && (
                              <Link
                                href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions/${event.leadId}`}
                                className="mt-1.5 inline-block font-bold text-[#0e8988] hover:underline"
                              >
                                View Admissions Lead #{event.leadId} →
                              </Link>
                            )}
                          </div>
                          <time className="shrink-0 font-semibold text-slate-500">
                            {formatCenterDateTime(event.timestamp)}
                          </time>
                        </li>
                      ))}
                    </ol>
                  )}
                </section>
              )}
            </>
          )}
        </div>
      )}

      {enrollModalOpen && student && (
        <StudentEnrollmentModal
          centerSlug={centerSlug}
          student={student}
          courseOptions={courseOptions}
          preferredCourseId={preferredCourseId}
          onClose={() => setEnrollModalOpen(false)}
          onEnrolled={loadStudent}
        />
      )}
    </DashboardLayout>
  );
}
