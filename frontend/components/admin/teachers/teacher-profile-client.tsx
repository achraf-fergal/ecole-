"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import { formatCenterDateTime } from "@/components/admin/students/students-helpers.mjs";
import {
  apiGetCenterAdminTeacher,
  type CenterAdminTeacherDetailResponse,
  type TeacherAssignmentRecord,
} from "@/lib/admin-teachers";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  formatEffectiveWindow,
  getAssignmentRoleLabel,
  getAssignmentStatusMeta,
  getMembershipStatusMeta,
} from "./teachers-helpers.mjs";

type TeacherSection = "overview" | "current" | "scheduled" | "history";

const SECTIONS: Array<{ id: TeacherSection; label: string }> = [
  { id: "overview", label: "Overview" },
  { id: "current", label: "Current Assignments" },
  { id: "scheduled", label: "Scheduled Future" },
  { id: "history", label: "Assignment History" },
];

function AssignmentCard({
  assignment,
  centerSlug,
  centerTimezone,
}: {
  assignment: TeacherAssignmentRecord;
  centerSlug: string;
  centerTimezone: string;
}) {
  const statusMeta = getAssignmentStatusMeta(assignment.effective_state);
  const roleLabel = getAssignmentRoleLabel(assignment.role);
  const windowLabel = formatEffectiveWindow(assignment.effective_from, assignment.effective_until);

  return (
    <article className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            {assignment.course ? (
              <Link
                href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(assignment.course.slug)}`}
                className="text-sm font-bold text-[#102b4c] hover:text-[#0e8988] hover:underline"
              >
                {assignment.course.title}
              </Link>
            ) : (
              <span className="text-sm font-bold text-[#102b4c]">Course</span>
            )}
            <span className="rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-[11px] font-bold text-slate-700">
              {roleLabel}
            </span>
            <span
              className={`rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${statusMeta.badgeClass}`}
            >
              Assignment: {statusMeta.label}
            </span>
          </div>

          {assignment.cohort && (
            <p className="mt-1 font-semibold text-slate-700">
              Group: {assignment.cohort.name}
              {assignment.cohort.code ? ` (${assignment.cohort.code})` : ""}
              <span className="ml-1.5 font-normal capitalize text-slate-500">
                · {assignment.cohort.status.replaceAll("_", " ")}
              </span>
            </p>
          )}
        </div>

        <span className="rounded-lg border border-slate-200 bg-white px-2.5 py-1 font-semibold text-slate-600">
          {windowLabel}
        </span>
      </div>

      <dl className="mt-3 grid gap-2 border-t border-slate-200/80 pt-3 text-[11px] text-slate-600 sm:grid-cols-2">
        <div>
          <dt className="font-bold text-slate-500">Assigned by</dt>
          <dd className="mt-0.5">
            {assignment.assigned_by
              ? `${assignment.assigned_by.name} (${assignment.assigned_by.email})`
              : "System / Backfilled"}
          </dd>
        </div>

        {(assignment.ended_at || assignment.ended_by || assignment.end_reason) && (
          <div>
            <dt className="font-bold text-slate-500">Ended / Cancelled</dt>
            <dd className="mt-0.5">
              {assignment.ended_at
                ? formatCenterDateTime(assignment.ended_at, centerTimezone)
                : "Recorded"}
              {assignment.ended_by ? ` · by ${assignment.ended_by.name}` : ""}
            </dd>
          </div>
        )}
      </dl>

      {assignment.end_reason && (
        <p className="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-[11px] text-slate-700">
          <strong className="text-slate-900">End reason:</strong> {assignment.end_reason}
        </p>
      )}

      {assignment.notes && (
        <p className="mt-2 text-[11px] text-slate-600">
          <strong className="text-slate-700">Notes:</strong> {assignment.notes}
        </p>
      )}
    </article>
  );
}

export default function TeacherProfileClient({
  centerSlug,
  teacherId,
}: {
  centerSlug: string;
  teacherId: string;
}) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [detail, setDetail] = useState<CenterAdminTeacherDetailResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const [activeSection, setActiveSection] = useState<TeacherSection>("overview");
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

  const loadTeacher = useCallback(async () => {
    const reqId = ++requestSeq.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminTeacher(centerSlug, teacherId);
      if (reqId !== requestSeq.current) return;
      setDetail(response);
      setError("");
    } catch (reason: unknown) {
      if (reqId === requestSeq.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load teacher profile.");
        setDetail(null);
      }
    } finally {
      if (reqId === requestSeq.current) setIsLoading(false);
    }
  }, [centerSlug, teacherId]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) return;
    const timer = window.setTimeout(() => {
      void loadTeacher();
    }, 0);
    return () => {
      window.clearTimeout(timer);
      requestSeq.current += 1;
    };
  }, [authResolved, canManage, loadTeacher, user]);

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading teacher profile…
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

  const directoryHref = `/admin/centers/${encodeURIComponent(centerSlug)}/teachers`;
  const teacher = detail?.teacher ?? null;
  const centerInfo = detail?.center ?? null;
  const centerTimezone = centerInfo?.timezone || "Africa/Casablanca";
  const membershipMeta = getMembershipStatusMeta(teacher?.membership.status);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/teachers`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Teacher profile access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">
            Only active center administrators for this center can view teacher profiles.
          </p>
        </section>
      ) : (
        <div className="space-y-6">
          {/* Breadcrumb */}
          <nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <Link href={directoryHref} className="font-bold text-[#0e8988] hover:underline">
              Teacher Directory
            </Link>
            <span aria-hidden="true">/</span>
            <span className="font-semibold text-slate-700">
              {teacher?.user?.name ?? `Teacher #${teacherId}`}
            </span>
          </nav>

          {isLoading ? (
            <div className="space-y-4">
              <div className="h-36 animate-pulse rounded-2xl border border-slate-200 bg-white p-6" />
              <div className="h-64 animate-pulse rounded-2xl border border-slate-200 bg-white p-6" />
            </div>
          ) : error || !teacher ? (
            <section
              role="alert"
              className="rounded-2xl border border-rose-200 bg-white p-8 text-center shadow-xs"
            >
              <h1 className="text-lg font-black text-[#102b4c]">Unable to load teacher profile</h1>
              <p className="mt-2 text-sm text-rose-700">{error || "Teacher record not found."}</p>
              <div className="mt-5 flex flex-wrap justify-center gap-3">
                <button
                  type="button"
                  onClick={() => void loadTeacher()}
                  className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                >
                  Retry
                </button>
                <Link
                  href={directoryHref}
                  className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                >
                  Back to Teacher Directory
                </Link>
              </div>
            </section>
          ) : (
            <>
              {/* Profile Header */}
              <header className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                  <div>
                    <p className="text-xs font-extrabold tracking-widest text-[#0e8988] uppercase">
                      {centerInfo?.name ?? centerSlug}
                      {centerInfo?.effective_date ? ` · Effective date ${centerInfo.effective_date}` : ""}
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-2.5">
                      <h1 className="text-2xl font-black text-[#102b4c]">
                        {teacher.user?.name ?? "Teacher"}
                      </h1>
                      <span
                        className={`rounded-full border px-2.5 py-0.5 text-xs font-bold ${membershipMeta.badgeClass}`}
                      >
                        Membership: {membershipMeta.label}
                      </span>
                      <span className="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-xs font-semibold text-slate-600">
                        Account: {teacher.user?.status ?? "unknown"}
                      </span>
                    </div>
                    <p className="mt-2 text-sm text-slate-600">
                      {teacher.user?.email ?? "No email"}
                      {teacher.membership.joined_at
                        ? ` · Member since ${formatCenterDateTime(teacher.membership.joined_at, centerTimezone)}`
                        : ""}
                    </p>
                  </div>

                  <div className="flex flex-wrap items-center gap-2">
                    {teacher.user?.email && (
                      <a
                        href={`mailto:${teacher.user.email}`}
                        className="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-[#102b4c] hover:border-[#0e8988]"
                      >
                        Email
                      </a>
                    )}
                    <Link
                      href={trainingAssignmentsHref}
                      className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                    >
                      Manage Assignments
                    </Link>
                  </div>
                </div>

                {/* Section Tabs */}
                <div
                  role="tablist"
                  aria-label="Teacher profile sections"
                  className="mt-6 flex flex-wrap gap-2 border-t border-slate-100 pt-4"
                >
                  {SECTIONS.map((section) => {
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
                        {section.label}
                      </button>
                    );
                  })}
                </div>
              </header>

              {/* Summary Strip */}
              <section aria-label="Assignment summary" className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                  <p className="text-xs font-bold text-slate-500">Assigned Courses</p>
                  <p className="mt-1 text-2xl font-black text-[#0e8988]">
                    {teacher.summary.assigned_courses}
                  </p>
                </div>
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                  <p className="text-xs font-bold text-slate-500">Course Assignments</p>
                  <p className="mt-1 text-2xl font-black text-[#092443]">
                    {teacher.summary.current_course_assignments}
                  </p>
                </div>
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                  <p className="text-xs font-bold text-slate-500">Cohort Assignments</p>
                  <p className="mt-1 text-2xl font-black text-[#092443]">
                    {teacher.summary.current_cohort_assignments}
                  </p>
                </div>
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                  <p className="text-xs font-bold text-slate-500">Scheduled Future</p>
                  <p className="mt-1 text-2xl font-black text-sky-700">
                    {teacher.summary.scheduled_assignments}
                  </p>
                </div>
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                  <p className="text-xs font-bold text-slate-500">Historical</p>
                  <p className="mt-1 text-2xl font-black text-slate-700">
                    {teacher.summary.historical_assignments}
                  </p>
                </div>
              </section>

              {/* Section 1: Overview */}
              {activeSection === "overview" && (
                <section
                  id="panel-overview"
                  role="tabpanel"
                  aria-labelledby="tab-overview"
                  className="grid gap-6 lg:grid-cols-2"
                >
                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <h2 className="text-base font-black text-[#102b4c]">Teacher Identity</h2>
                    <dl className="mt-4 space-y-3 text-sm">
                      <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt className="text-slate-500">Full name</dt>
                        <dd className="font-semibold text-slate-800">{teacher.user?.name ?? "—"}</dd>
                      </div>
                      <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt className="text-slate-500">Email</dt>
                        <dd className="font-semibold text-slate-800">{teacher.user?.email ?? "—"}</dd>
                      </div>
                      <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt className="text-slate-500">User account status</dt>
                        <dd className="font-semibold capitalize text-slate-800">
                          {teacher.user?.status ?? "—"}
                        </dd>
                      </div>
                      <div className="flex justify-between gap-4">
                        <dt className="text-slate-500">Account created</dt>
                        <dd className="font-semibold text-slate-800">
                          {formatCenterDateTime(teacher.user?.created_at ?? null, centerTimezone)}
                        </dd>
                      </div>
                    </dl>
                  </div>

                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <h2 className="text-base font-black text-[#102b4c]">Center Membership &amp; Access</h2>
                    <dl className="mt-4 space-y-3 text-sm">
                      <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt className="text-slate-500">Membership status</dt>
                        <dd>
                          <span
                            className={`rounded-full border px-2.5 py-0.5 text-xs font-bold ${membershipMeta.badgeClass}`}
                          >
                            {membershipMeta.label}
                          </span>
                        </dd>
                      </div>
                      <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt className="text-slate-500">Center roles</dt>
                        <dd className="font-semibold text-slate-800">
                          {teacher.membership.roles.join(", ")}
                        </dd>
                      </div>
                      <div className="flex justify-between gap-4">
                        <dt className="text-slate-500">Joined center</dt>
                        <dd className="font-semibold text-slate-800">
                          {formatCenterDateTime(teacher.membership.joined_at, centerTimezone)}
                        </dd>
                      </div>
                    </dl>
                    <p className="mt-4 rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
                      {teacher.membership.status !== "active"
                        ? "This membership is not active; teaching access is suspended even if assignment records remain."
                        : teacher.summary.assigned_courses === 0
                          ? "Membership is active, with no courses or cohorts currently assigned. Assign this teacher from Training Assignments."
                          : "Teaching permissions are governed by active course and cohort assignments below."}
                    </p>
                  </div>
                </section>
              )}

              {/* Section 2: Current Assignments */}
              {activeSection === "current" && (
                <section
                  id="panel-current"
                  role="tabpanel"
                  aria-labelledby="tab-current"
                  className="space-y-6"
                >
                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <h2 className="text-base font-black text-[#102b4c]">
                      Current Course Assignments ({teacher.current_course_assignments.length})
                    </h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                      Course-level instructor assignments active on {centerInfo?.effective_date ?? "today"}.
                    </p>
                    {teacher.current_course_assignments.length === 0 ? (
                      <p className="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-sm text-slate-500">
                        No active course-level assignments. A teacher membership alone does not grant course teaching access.
                      </p>
                    ) : (
                      <div className="mt-4 space-y-3">
                        {teacher.current_course_assignments.map((assignment) => (
                          <AssignmentCard
                            key={assignment.id}
                            assignment={assignment}
                            centerSlug={centerSlug}
                            centerTimezone={centerTimezone}
                          />
                        ))}
                      </div>
                    )}
                  </div>

                  <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                    <h2 className="text-base font-black text-[#102b4c]">
                      Current Cohort Assignments ({teacher.current_cohort_assignments.length})
                    </h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                      Group-level assignments (Lead Teacher, Co-Teacher, or Assistant) active on{" "}
                      {centerInfo?.effective_date ?? "today"}.
                    </p>
                    {teacher.current_cohort_assignments.length === 0 ? (
                      <p className="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-sm text-slate-500">
                        No active cohort assignments for this teacher.
                      </p>
                    ) : (
                      <div className="mt-4 space-y-3">
                        {teacher.current_cohort_assignments.map((assignment) => (
                          <AssignmentCard
                            key={assignment.id}
                            assignment={assignment}
                            centerSlug={centerSlug}
                            centerTimezone={centerTimezone}
                          />
                        ))}
                      </div>
                    )}
                  </div>
                </section>
              )}

              {/* Section 3: Scheduled Future Assignments */}
              {activeSection === "scheduled" && (
                <section
                  id="panel-scheduled"
                  role="tabpanel"
                  aria-labelledby="tab-scheduled"
                  className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
                >
                  <h2 className="text-base font-black text-[#102b4c]">
                    Scheduled Future Assignments ({teacher.scheduled_assignments.length})
                  </h2>
                  <p className="mt-0.5 text-xs text-slate-500">
                    Assignments whose effective start date is after {centerInfo?.effective_date ?? "today"}.
                  </p>
                  {teacher.scheduled_assignments.length === 0 ? (
                    <p className="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-sm text-slate-500">
                      No scheduled future assignments for this teacher.
                    </p>
                  ) : (
                    <div className="mt-4 space-y-3">
                      {teacher.scheduled_assignments.map((assignment) => (
                        <AssignmentCard
                          key={assignment.id}
                          assignment={assignment}
                          centerSlug={centerSlug}
                          centerTimezone={centerTimezone}
                        />
                      ))}
                    </div>
                  )}
                </section>
              )}

              {/* Section 4: Historical Assignments */}
              {activeSection === "history" && (
                <section
                  id="panel-history"
                  role="tabpanel"
                  aria-labelledby="tab-history"
                  className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
                >
                  <h2 className="text-base font-black text-[#102b4c]">
                    Assignment History ({teacher.historical_assignments.length})
                  </h2>
                  <p className="mt-0.5 text-xs text-slate-500">
                    Ended, cancelled, or date-expired teaching assignments preserved for auditability.
                  </p>
                  {teacher.historical_assignments.length === 0 ? (
                    <p className="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-sm text-slate-500">
                      No ended or cancelled assignment history recorded yet.
                    </p>
                  ) : (
                    <div className="mt-4 space-y-3">
                      {teacher.historical_assignments.map((assignment) => (
                        <AssignmentCard
                          key={assignment.id}
                          assignment={assignment}
                          centerSlug={centerSlug}
                          centerTimezone={centerTimezone}
                        />
                      ))}
                    </div>
                  )}
                </section>
              )}
            </>
          )}
        </div>
      )}
    </DashboardLayout>
  );
}
