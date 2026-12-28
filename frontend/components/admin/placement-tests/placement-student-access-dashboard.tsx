"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { apiGetCenterAdminStudents, type CenterAdminStudentRecord } from "@/lib/admin-students";
import {
  assignPlacementTestToStudents,
  getPlacementAssignmentManagement,
  type PlacementAssignment,
  type PlacementAssignmentPolicy,
} from "@/lib/placement-tests";

function formatDateTime(value: string | null | undefined, timezone: string): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  try {
    return new Intl.DateTimeFormat("en-GB", {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone: timezone,
    }).format(date);
  } catch {
    return date.toLocaleString();
  }
}

function formatAvailability(policy: PlacementAssignmentPolicy, timezone: string): string {
  if (policy.availability_mode === "always") return "Available after assignment";
  if (policy.availability_mode === "single_date") return policy.availability_date ?? "Date not configured";
  if (policy.availability_mode === "date_range") {
    return `${policy.availability_start_date ?? "—"} → ${policy.availability_end_date ?? "—"}`;
  }
  const duration = policy.availability_duration_minutes ?? 0;
  const hours = duration / 60;
  const durationLabel = Number.isInteger(hours) ? `${hours} h` : `${duration} min`;
  return `${formatDateTime(policy.availability_starts_at, timezone)} · ${durationLabel}`;
}

function formatAssignmentAvailability(assignment: PlacementAssignment, timezone: string): string {
  const mode = assignment.availability_mode ?? "always";
  if (mode === "always") return "No scheduled window";
  if (mode === "single_date") return assignment.availability_date ?? "Date not configured";
  if (mode === "date_range") {
    return `${assignment.availability_start_date ?? "—"} → ${assignment.availability_end_date ?? "—"}`;
  }
  const duration = assignment.availability_duration_minutes ?? 0;
  const hours = duration / 60;
  const durationLabel = Number.isInteger(hours) ? `${hours} h` : `${duration} min`;
  return `${formatDateTime(assignment.availability_starts_at, timezone)} · ${durationLabel}`;
}

const statusLabels: Record<string, string> = {
  scheduled: "Scheduled",
  not_started: "Not started",
  in_progress: "In progress",
  time_expired: "Time expired",
  attempts_exhausted: "Attempts exhausted",
  retake_available: "Retake available",
  availability_closed: "Availability closed",
  availability_expired: "Availability expired",
};

export default function PlacementStudentAccessDashboard({
  centerSlug,
  placementTestId,
}: {
  centerSlug: string;
  placementTestId: number;
}) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [policy, setPolicy] = useState<PlacementAssignmentPolicy | null>(null);
  const [timezone, setTimezone] = useState("UTC");
  const [assignments, setAssignments] = useState<PlacementAssignment[]>([]);
  const [students, setStudents] = useState<CenterAdminStudentRecord[]>([]);
  const [studentTotal, setStudentTotal] = useState(0);
  const [studentPage, setStudentPage] = useState(1);
  const [studentLastPage, setStudentLastPage] = useState(1);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [loadingRoster, setLoadingRoster] = useState(true);
  const [loadingStudents, setLoadingStudents] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const center = user ? resolveActiveCenter(user, centerSlug) : null;
  const canManage = Boolean(user && center && hasCenterRole(center, "center_admin"));
  const assignedIds = useMemo(() => new Set(assignments.map(item => item.student_profile_id)), [assignments]);
  const selectableOnPage = students.filter(student =>
    student.status === "active" && student.user?.status === "active" && !assignedIds.has(student.id)
  );
  const selectedOnPageCount = selectableOnPage.filter(student => selectedIds.includes(student.id)).length;

  const refreshAssignments = useCallback(async () => {
    const response = await getPlacementAssignmentManagement(centerSlug, placementTestId);
    setAssignments(response.assignments);
    setPolicy(response.policy);
    setTimezone(response.centerTimezone || "UTC");
  }, [centerSlug, placementTestId]);

  useEffect(() => {
    let active = true;
    apiGetMe()
      .then(currentUser => { if (active) setUser(currentUser); })
      .catch(reason => { if (active) setError(reason instanceof Error ? reason.message : "Authentication required."); })
      .finally(() => { if (active) setAuthResolved(true); });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    if (!authResolved || !canManage) return;
    let active = true;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setLoadingRoster(true);
    refreshAssignments()
      .catch(reason => { if (active) setError(reason instanceof Error ? reason.message : "Could not load assignment records."); })
      .finally(() => { if (active) setLoadingRoster(false); });
    return () => { active = false; };
  }, [authResolved, canManage, refreshAssignments]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSearch(searchInput.trim());
      setStudentPage(1);
    }, 200);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    if (!authResolved || !canManage) return;
    let active = true;
    const timer = window.setTimeout(() => {
      setLoadingStudents(true);
      apiGetCenterAdminStudents(centerSlug, {
        search,
        status: "active",
        eligible: true,
        page: studentPage,
        perPage: 50,
      })
        .then(response => {
          if (!active) return;
          setStudents(response.students.data);
          setStudentTotal(response.students.total);
          setStudentLastPage(response.students.last_page);
        })
        .catch(reason => { if (active) setError(reason instanceof Error ? reason.message : "Could not load eligible students."); })
        .finally(() => { if (active) setLoadingStudents(false); });
    }, 200);
    return () => { active = false; window.clearTimeout(timer); };
  }, [authResolved, canManage, centerSlug, search, studentPage]);

  const toggleStudent = (id: number, checked: boolean) => {
    setSelectedIds(previous => checked
      ? previous.includes(id) ? previous : [...previous, id]
      : previous.filter(value => value !== id));
  };

  const assignSelected = async () => {
    if (!selectedIds.length || busy) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await assignPlacementTestToStudents(centerSlug, placementTestId, selectedIds);
      setSelectedIds([]);
      setNotice(`${result.created_count} student(s) added. ${result.already_assigned_count} were already assigned.`);
      await refreshAssignments();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "The bulk assignment failed.");
    } finally {
      setBusy(false);
    }
  };

  const toggleCurrentPage = (checked: boolean) => {
    const ids = selectableOnPage.map(student => student.id);
    setSelectedIds(previous => checked
      ? [...new Set([...previous, ...ids])]
      : previous.filter(id => !ids.includes(id)));
  };

  if (!authResolved) return <main className="p-8" aria-live="polite">Loading student access…</main>;
  if (!user) return <main className="p-8" role="alert">{error || "Authentication required."}</main>;
  if (!canManage) return <main className="p-8">Center administrator access required.</main>;

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug}>
      <main className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-8">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Assessment · access control</p>
            <h1 className="mt-1 text-3xl font-black text-[#102b4c]">Student exam access</h1>
            <p className="mt-2 text-sm text-slate-600">Choose eligible students and track each assignment, attempt count and deadline.</p>
          </div>
          <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/placement-tests`} className="min-h-10 rounded-lg border px-3 py-2 text-sm font-bold text-slate-700">
            ← Placement tests
          </Link>
        </header>

        {error && <section role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">{error}</section>}
        {notice && <p role="status" className="rounded-xl bg-teal-50 p-4 text-sm text-teal-900">{notice}</p>}

        <section aria-labelledby="exam-policy-heading" className="rounded-2xl border bg-white p-5">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p className="text-xs font-bold uppercase tracking-widest text-teal-800">Published revision</p>
              <h2 id="exam-policy-heading" className="mt-1 text-xl font-black text-[#102b4c]">{policy?.title ?? `Placement test #${placementTestId}`}</h2>
              <p className="mt-1 text-xs text-slate-500">New assignments inherit the current published revision. Existing assignments keep their pinned revision rules; per-student overrides are not enabled.</p>
            </div>
            {policy?.revision_version !== null && policy?.revision_version !== undefined && <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold">Revision v{policy.revision_version}</span>}
          </div>
          {loadingRoster && !policy ? <p className="mt-4 text-sm text-slate-500">Loading exam rules…</p> : policy && <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div className="rounded-xl border bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500">Total attempts per student</p><p className="mt-1 text-2xl font-black text-[#102b4c]">{policy.max_attempts}</p><p className="text-xs text-slate-500">{Math.max(0, policy.max_attempts - 1)} retake(s) after first attempt</p></div>
            <div className="rounded-xl border bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500">Time allowed per attempt</p><p className="mt-1 text-2xl font-black text-[#102b4c]">{policy.time_limit_minutes} min</p><p className="text-xs text-slate-500">Countdown starts on attempt start</p></div>
            <div className="rounded-xl border bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500">Availability window</p><p className="mt-1 text-sm font-black text-[#102b4c]">{formatAvailability(policy, timezone)}</p><p className="text-xs text-slate-500">Centre time: {timezone}</p></div>
            <div className="rounded-xl border bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500">Current availability</p><p className="mt-1 text-lg font-black text-[#102b4c]">{policy.availability_status === "available" ? "Open" : policy.availability_status === "scheduled" ? "Scheduled" : "Closed"}</p><p className="text-xs text-slate-500">New attempts follow this window</p></div>
          </div>}
        </section>

        <section aria-labelledby="eligible-students-heading" className="space-y-4 rounded-2xl border bg-white p-5">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <p className="text-xs font-bold uppercase tracking-widest text-teal-800">Grant access</p>
              <h2 id="eligible-students-heading" className="mt-1 text-xl font-black text-[#102b4c]">Eligible students</h2>
              <p className="mt-1 text-sm text-slate-600">Only active student accounts in this centre can be assigned. Up to 100 students per action.</p>
            </div>
            <span className="rounded-full bg-slate-100 px-3 py-1 text-sm font-bold">{studentTotal} eligible</span>
          </div>

          <div className="flex flex-wrap gap-3">
            <label className="min-w-0 flex-1 text-sm font-semibold">Search name, email or student code
              <input value={searchInput} onChange={event => { setSearchInput(event.target.value); setStudentPage(1); }} placeholder="Search students…" className="mt-1 min-h-11 w-full rounded-lg border px-3" />
            </label>
            <button type="button" disabled={busy || loadingStudents || selectableOnPage.length === 0} onClick={() => toggleCurrentPage(selectedOnPageCount !== selectableOnPage.length)} className="min-h-11 self-end rounded-lg border px-3 text-sm font-bold disabled:opacity-50">
              {selectedOnPageCount === selectableOnPage.length && selectableOnPage.length > 0 ? "Clear page selection" : "Select current page"}
            </button>
          </div>

          <div className="overflow-x-auto rounded-xl border">
            <table className="w-full min-w-[620px] text-left text-sm">
              <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <tr><th className="w-12 p-3"><span className="sr-only">Select</span></th><th className="p-3">Student</th><th className="p-3">Student code</th><th className="p-3">Access</th></tr>
              </thead>
              <tbody className="divide-y">
                {loadingStudents ? <tr><td colSpan={4} className="p-5 text-center text-slate-500">Loading eligible students…</td></tr>
                  : students.length === 0 ? <tr><td colSpan={4} className="p-5 text-center text-slate-500">No eligible students match this search.</td></tr>
                  : students.map(student => {
                    const assigned = assignedIds.has(student.id);
                    return <tr key={student.id} data-testid="placement-eligible-student-row">
                      <td className="p-3"><input data-student-profile-id={student.id} aria-label={`Select ${student.user?.name ?? student.student_code}`} type="checkbox" checked={selectedIds.includes(student.id)} disabled={assigned || busy} onChange={event => toggleStudent(student.id, event.target.checked)} /></td>
                      <td className="p-3"><p className="font-bold text-[#102b4c]">{student.user?.name ?? "Unnamed student"}</p><p className="text-xs text-slate-500">{student.user?.email ?? "No email"}</p></td>
                      <td className="p-3 font-mono text-xs">{student.student_code}</td>
                      <td className="p-3">{assigned ? <span className="rounded-full bg-teal-50 px-2 py-1 text-xs font-bold text-teal-800">Already assigned</span> : <span className="text-xs text-slate-500">Eligible</span>}</td>
                    </tr>;
                  })}
              </tbody>
            </table>
          </div>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-xs text-slate-500">Page {studentPage} of {Math.max(1, studentLastPage)}</p>
            <div className="flex gap-2">
              <button type="button" disabled={studentPage <= 1 || loadingStudents} onClick={() => setStudentPage(value => Math.max(1, value - 1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-40">Previous</button>
              <button type="button" disabled={studentPage >= studentLastPage || loadingStudents} onClick={() => setStudentPage(value => Math.min(studentLastPage, value + 1))} className="min-h-10 rounded-lg border px-3 text-sm font-bold disabled:opacity-40">Next</button>
            </div>
          </div>
          <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
            <div className="flex flex-wrap items-center gap-3">
              <p className="text-sm text-slate-600">{selectedIds.length} selected across loaded pages</p>
              {selectedIds.length > 0 && <button type="button" disabled={busy} onClick={() => setSelectedIds([])} className="text-sm font-bold text-slate-600 underline">Clear selection</button>}
            </div>
            <button type="button" disabled={busy || selectedIds.length === 0 || selectedIds.length > 100} onClick={() => void assignSelected()} className="min-h-11 rounded-lg bg-[#092443] px-5 font-bold text-white disabled:opacity-50">
              {busy ? "Assigning…" : `Grant access to ${selectedIds.length} student(s)`}
            </button>
          </div>
        </section>

        <section aria-labelledby="assignment-roster-heading" className="space-y-4 rounded-2xl border bg-white p-5">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div><p className="text-xs font-bold uppercase tracking-widest text-teal-800">Access registry</p><h2 id="assignment-roster-heading" className="mt-1 text-xl font-black text-[#102b4c]">Assigned students</h2><p className="mt-1 text-sm text-slate-600">Attempt usage includes active and submitted attempts. The latest deadline is shown separately from the availability window.</p></div>
            <span className="rounded-full bg-slate-100 px-3 py-1 text-sm font-bold">{assignments.length} assigned</span>
          </div>
          {loadingRoster ? <p className="text-sm text-slate-500">Loading assignment records…</p>
            : assignments.length === 0 ? <p className="rounded-xl border border-dashed p-6 text-center text-sm text-slate-500">No students are assigned to this exam yet.</p>
            : <div className="overflow-x-auto rounded-xl border">
              <table className="w-full min-w-[1050px] text-left text-sm">
                <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th className="p-3">Student / revision</th><th className="p-3">Status</th><th className="p-3">Attempts</th><th className="p-3">Time / attempt</th><th className="p-3">Access window</th><th className="p-3">Assigned at</th><th className="p-3">Latest attempt</th><th className="p-3">Deadline</th></tr></thead>
                <tbody className="divide-y">
                  {assignments.map(assignment => <tr key={assignment.id} data-testid="placement-assignment-row">
                    <td className="p-3"><p className="font-bold text-[#102b4c]">{assignment.student_name ?? `Student #${assignment.student_profile_id}`}</p><p className="text-xs text-slate-500">Profile #{assignment.student_profile_id} · {assignment.revision_version ? `Revision v${assignment.revision_version}` : "Legacy revision"}</p></td>
                    <td className="p-3"><span className="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold">{statusLabels[assignment.assignment_status ?? "not_started"] ?? "Unknown"}</span></td>
                    <td className="p-3 tabular-nums">{assignment.attempts_used ?? 0} / {assignment.max_attempts ?? policy?.max_attempts ?? "—"}<p className="text-xs text-slate-500">{assignment.attempts_remaining ?? "—"} remaining</p></td>
                    <td className="p-3 tabular-nums">{assignment.time_limit_minutes ?? policy?.time_limit_minutes ?? "—"} min</td>
                    <td className="p-3 text-xs">{formatAssignmentAvailability(assignment, assignment.availability_timezone ?? timezone)}<p className="mt-1 text-slate-500">{assignment.availability_status ?? "—"}</p></td>
                    <td className="p-3 whitespace-nowrap">{formatDateTime(assignment.assigned_at, timezone)}</td>
                    <td className="p-3"><p>{assignment.latest_attempt ? `Attempt #${assignment.latest_attempt.attempt_number} · ${assignment.latest_attempt.status.replaceAll("_", " ")}` : "Not started"}</p><p className="text-xs text-slate-500">Started: {formatDateTime(assignment.latest_attempt?.started_at, timezone)}</p><p className="text-xs text-slate-500">Submitted: {formatDateTime(assignment.latest_attempt?.submitted_at, timezone)}</p></td>
                    <td className="p-3 whitespace-nowrap">{formatDateTime(assignment.latest_attempt?.deadline_at, timezone)}</td>
                  </tr>)}
                </tbody>
              </table>
            </div>}
        </section>
      </main>
    </DashboardLayout>
  );
}
