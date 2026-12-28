"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { apiGetCenterAdminStudents, type CenterAdminStudentRecord } from "@/lib/admin-students";
import {
  assignPlacementTestToStudents,
  getPlacementAssignmentManagement,
  updatePlacementAssignmentAccess,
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

function toDateTimeLocal(value: string | null | undefined, timezone: string): string {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: timezone,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).formatToParts(date);
  const values = Object.fromEntries(parts.map(part => [part.type, part.value]));
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`;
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
  revoked: "Access revoked",
};

export default function PlacementStudentAccessDashboard({
  centerSlug,
  placementTestId,
  initialStudentProfileId = null,
}: {
  centerSlug: string;
  placementTestId: number;
  initialStudentProfileId?: number | null;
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
  const initialStudentSelectionApplied = useRef(false);
  const [loadingRoster, setLoadingRoster] = useState(true);
  const [loadingStudents, setLoadingStudents] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [grantMaxAttempts, setGrantMaxAttempts] = useState("");
  const [grantStartsAt, setGrantStartsAt] = useState("");
  const [grantEndsAt, setGrantEndsAt] = useState("");
  const [editingAssignmentId, setEditingAssignmentId] = useState<number | null>(null);
  const [editMaxAttempts, setEditMaxAttempts] = useState("");
  const [editStartsAt, setEditStartsAt] = useState("");
  const [editEndsAt, setEditEndsAt] = useState("");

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

  /* eslint-disable react-hooks/set-state-in-effect -- Apply one-time URL selection after the assignment roster has loaded. */
  useEffect(() => {
    if (!initialStudentProfileId || loadingRoster || initialStudentSelectionApplied.current) return;
    initialStudentSelectionApplied.current = true;
    const existingAssignment = assignments.find(item => item.student_profile_id === initialStudentProfileId);
    if (existingAssignment) {
      setSelectedIds([]);
      setEditingAssignmentId(existingAssignment.id);
      setEditMaxAttempts(String(existingAssignment.max_attempts ?? ""));
      setEditStartsAt(toDateTimeLocal(existingAssignment.access_starts_at, existingAssignment.availability_timezone ?? timezone));
      setEditEndsAt(toDateTimeLocal(existingAssignment.access_ends_at, existingAssignment.availability_timezone ?? timezone));
      setNotice(`Student #${initialStudentProfileId} already has an assignment. Their individual access settings are open below.`);
    } else {
      setSelectedIds([initialStudentProfileId]);
      setNotice(`Student #${initialStudentProfileId} is selected. Enter the access settings below before granting access.`);
    }
  }, [initialStudentProfileId, loadingRoster, assignments, timezone]);
  /* eslint-enable react-hooks/set-state-in-effect */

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
    if (!selectedIds.length || busy || !grantMaxAttempts || !grantStartsAt || !grantEndsAt) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await assignPlacementTestToStudents(centerSlug, placementTestId, selectedIds, {
        max_attempts: Number(grantMaxAttempts),
        access_starts_at: grantStartsAt,
        access_ends_at: grantEndsAt,
      });
      setSelectedIds([]);
      setGrantMaxAttempts("");
      setGrantStartsAt("");
      setGrantEndsAt("");
      setNotice(`${result.created_count} student(s) added. ${result.already_assigned_count} were already assigned.`);
      await refreshAssignments();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "The bulk assignment failed.");
    } finally {
      setBusy(false);
    }
  };

  const beginEditAssignment = (assignment: PlacementAssignment) => {
    setEditingAssignmentId(assignment.id);
    setEditMaxAttempts(String(assignment.max_attempts ?? ""));
    setEditStartsAt(toDateTimeLocal(assignment.access_starts_at, assignment.availability_timezone ?? timezone));
    setEditEndsAt(toDateTimeLocal(assignment.access_ends_at, assignment.availability_timezone ?? timezone));
    setError("");
    setNotice("");
  };

  const saveAssignmentEdit = async () => {
    if (editingAssignmentId === null || busy || !editMaxAttempts || !editStartsAt || !editEndsAt) return;
    const assignment = assignments.find(item => item.id === editingAssignmentId);
    if (!assignment) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await updatePlacementAssignmentAccess(centerSlug, placementTestId, editingAssignmentId, {
        max_attempts: Number(editMaxAttempts),
        access_starts_at: editStartsAt,
        access_ends_at: editEndsAt,
        is_revoked: Boolean(assignment.is_revoked),
      });
      setEditingAssignmentId(null);
      setNotice(`Access settings updated for ${assignment.student_name ?? "the student"}.`);
      await refreshAssignments();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not update student access.");
    } finally {
      setBusy(false);
    }
  };

  const toggleAssignmentRevocation = async (assignment: PlacementAssignment) => {
    if (busy) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await updatePlacementAssignmentAccess(centerSlug, placementTestId, assignment.id, {
        is_revoked: !assignment.is_revoked,
      });
      setNotice(assignment.is_revoked ? "Student access restored." : "Student access revoked.");
      await refreshAssignments();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not change student access.");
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
              <p className="text-xs font-bold uppercase tracking-widest text-teal-800">Selected exam</p>
              <h2 id="exam-policy-heading" className="mt-1 text-xl font-black text-[#102b4c]">{policy?.title ?? `Placement test #${placementTestId}`}</h2>
              <p className="mt-1 text-xs text-slate-500">Access dates and attempt limits are chosen by the administrator when access is granted. They are not inherited from the published exam revision.</p>
            </div>
            {policy?.revision_version !== null && policy?.revision_version !== undefined && <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold">Content revision v{policy.revision_version}</span>}
          </div>
          {loadingRoster && !policy ? <p className="mt-4 text-sm text-slate-500">Loading exam details…</p> : policy && <div className="mt-4 flex flex-wrap gap-3 text-sm">
            <span className="rounded-lg bg-slate-50 px-3 py-2">Time allowed per attempt: <strong>{policy.time_limit_minutes} min</strong></span>
            <span className="rounded-lg bg-slate-50 px-3 py-2">Centre timezone: <strong>{timezone}</strong></span>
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

          <div className="grid gap-3 rounded-xl border bg-slate-50 p-4 sm:grid-cols-3">
            <label className="text-sm font-semibold">Total attempts allowed
              <input aria-label="Total attempts allowed" type="number" min="1" max="100" required value={grantMaxAttempts} onChange={event => setGrantMaxAttempts(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" placeholder="Enter a number" />
            </label>
            <label className="text-sm font-semibold">Access starts at
              <input aria-label="Access starts at (centre time)" type="datetime-local" required value={grantStartsAt} onChange={event => setGrantStartsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" />
            </label>
            <label className="text-sm font-semibold">Access ends at
              <input aria-label="Access ends at (centre time)" type="datetime-local" required value={grantEndsAt} onChange={event => setGrantEndsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" />
            </label>
            <p className="text-xs text-slate-500 sm:col-span-3">These values apply to every selected student. Start is inclusive and end is exclusive. All times use {timezone}; no dates or attempt counts are prefilled.</p>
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
            <button type="button" disabled={busy || selectedIds.length === 0 || selectedIds.length > 100 || !grantMaxAttempts || !grantStartsAt || !grantEndsAt} onClick={() => void assignSelected()} className="min-h-11 rounded-lg bg-[#092443] px-5 font-bold text-white disabled:opacity-50">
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
                <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th className="p-3">Student / revision</th><th className="p-3">Status</th><th className="p-3">Attempts</th><th className="p-3">Time / attempt</th><th className="p-3">Access window</th><th className="p-3">Assigned at</th><th className="p-3">Latest attempt</th><th className="p-3">Deadline</th><th className="p-3">Access actions</th></tr></thead>
                <tbody className="divide-y">
                  {assignments.map(assignment => <tr key={assignment.id} data-testid="placement-assignment-row">
                    <td className="p-3"><p className="font-bold text-[#102b4c]">{assignment.student_name ?? `Student #${assignment.student_profile_id}`}</p><p className="text-xs text-slate-500">Profile #{assignment.student_profile_id} · {assignment.revision_version ? `Revision v${assignment.revision_version}` : "Legacy revision"}</p></td>
                    <td className="p-3"><span className="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold">{statusLabels[assignment.assignment_status ?? "not_started"] ?? "Unknown"}</span></td>
                    <td className="p-3 tabular-nums">{assignment.attempts_used ?? 0} / {assignment.max_attempts ?? "—"}<p className="text-xs text-slate-500">{assignment.attempts_remaining ?? "—"} remaining</p></td>
                    <td className="p-3 tabular-nums">{assignment.time_limit_minutes ?? policy?.time_limit_minutes ?? "—"} min</td>
                    <td className="p-3 text-xs"><p>{formatDateTime(assignment.access_starts_at, timezone)}</p><p className="text-slate-500">to {formatDateTime(assignment.access_ends_at, timezone)}</p><p className="mt-1 text-slate-500">{assignment.is_revoked ? "Revoked" : assignment.availability_status ?? "—"}</p></td>
                    <td className="p-3 whitespace-nowrap">{formatDateTime(assignment.assigned_at, timezone)}</td>
                    <td className="p-3"><p>{assignment.latest_attempt ? `Attempt #${assignment.latest_attempt.attempt_number} · ${assignment.latest_attempt.status.replaceAll("_", " ")}` : "Not started"}</p><p className="text-xs text-slate-500">Started: {formatDateTime(assignment.latest_attempt?.started_at, timezone)}</p><p className="text-xs text-slate-500">Submitted: {formatDateTime(assignment.latest_attempt?.submitted_at, timezone)}</p></td>
                    <td className="p-3 whitespace-nowrap">{formatDateTime(assignment.latest_attempt?.deadline_at, timezone)}</td>
                    <td className="p-3"><div className="flex flex-col items-start gap-2">
                      <button type="button" disabled={busy} onClick={() => beginEditAssignment(assignment)} className="text-sm font-bold text-teal-800 underline">Edit access</button>
                      <button type="button" disabled={busy} onClick={() => void toggleAssignmentRevocation(assignment)} className="text-sm font-bold text-rose-700 underline">{assignment.is_revoked ? "Restore access" : "Revoke access"}</button>
                    </div></td>
                  </tr>)}
                </tbody>
              </table>
            </div>}
          {editingAssignmentId !== null && <section aria-label="Edit student access" className="space-y-3 rounded-xl border border-teal-200 bg-teal-50/40 p-4">
            <h3 className="font-black text-[#102b4c]">Edit access for {assignments.find(item => item.id === editingAssignmentId)?.student_name ?? "selected student"}</h3>
            <div className="grid gap-3 sm:grid-cols-3">
              <label className="text-sm font-semibold">Total attempts allowed
                <input aria-label="Edit total attempts allowed" type="number" min="1" max="100" required value={editMaxAttempts} onChange={event => setEditMaxAttempts(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" />
              </label>
              <label className="text-sm font-semibold">Access starts at ({timezone})
                <input aria-label="Edit access starts at" type="datetime-local" required value={editStartsAt} onChange={event => setEditStartsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" />
              </label>
              <label className="text-sm font-semibold">Access ends at ({timezone})
                <input aria-label="Edit access ends at" type="datetime-local" required value={editEndsAt} onChange={event => setEditEndsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white px-3" />
              </label>
            </div>
            <div className="flex flex-wrap gap-3">
              <button type="button" disabled={busy || !editMaxAttempts || !editStartsAt || !editEndsAt} onClick={() => void saveAssignmentEdit()} className="min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white disabled:opacity-50">{busy ? "Saving…" : "Save student access"}</button>
              <button type="button" disabled={busy} onClick={() => setEditingAssignmentId(null)} className="min-h-10 rounded-lg border bg-white px-4 text-sm font-bold">Cancel</button>
            </div>
          </section>}
        </section>
      </main>
    </DashboardLayout>
  );
}
