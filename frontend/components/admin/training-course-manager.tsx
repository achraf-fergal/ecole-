"use client";

import { useCallback, useEffect, useRef, useState, type KeyboardEvent } from "react";
import Link from "next/link";
import CenterMemberPicker from "@/components/admin/shared/center-member-picker";
import {
  formatCenterDateTime,
  fromCenterDateTimeLocal,
  getCohortAvailabilityState,
  getCohortRemainingSeats,
  isCohortSelectable,
  resolveCenterTimeZone,
  toCenterDateTimeLocal,
} from "@/components/admin/students/students-helpers.mjs";
import { apiAddCourseEnrollment, apiAssignCourseTeacher, apiCreateCourseCohort, apiGetCourseEnrollments, apiGetCourseTeachers, apiGetTrainingAssignments, apiRemoveCourseTeacher, apiSaveCohortSchedules, apiUpdateCohort, apiUpdateEnrollmentStatus, type CourseEnrollmentRow, type TrainingAssignmentCourse } from "@/lib/admin";
import type { CenterMember } from "@/lib/admin";
import CohortWeeklyScheduleEditor from "@/components/admin/timetable/cohort-weekly-schedule-editor";

interface TrainingCourseManagerProps {
  centerSlug: string;
  courseSlug: string;
  initialTab?: "students" | "instructors" | "groups";
  scheduleOnly?: boolean;
  locale?: "en" | "fr" | "ar";
}

function normalizeScheduleClock(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const time = value.slice(0, 5);
  return /^([01]\d|2[0-3]):[0-5]\d$/.test(time) ? time : null;
}

function oneHourAfter(startTime: string): string {
  const [hours, minutes] = startTime.split(":").map(Number);
  const start = hours * 60 + minutes;
  const end = Math.min(start + 60, 23 * 60 + 59);
  if (end <= start) return "10:00";
  return `${String(Math.floor(end / 60)).padStart(2, "0")}:${String(end % 60).padStart(2, "0")}`;
}

export default function TrainingCourseManager({ centerSlug, courseSlug, initialTab = "students", scheduleOnly = false, locale = "en" }: TrainingCourseManagerProps) {
  const [course, setCourse] = useState<TrainingAssignmentCourse | null>(null);
  const [centerTimezone, setCenterTimezone] = useState<string>("Africa/Casablanca");
  const [students, setStudents] = useState<CourseEnrollmentRow[]>([]);
  const [teachers, setTeachers] = useState<{ id: number; name: string; email: string }[]>([]);
  const [selectedMember, setSelectedMember] = useState<CenterMember | null>(null);
  const [studentSearch, setStudentSearch] = useState("");
  const [cohortId, setCohortId] = useState("");
  const [financialConfirmed, setFinancialConfirmed] = useState(false);
  const [financialNote, setFinancialNote] = useState("");
  const [tab, setTab] = useState<"students" | "instructors" | "groups">(initialTab);
  const [groupName, setGroupName] = useState("");
  const [capacity, setCapacity] = useState("20");
  const [editGroupName, setEditGroupName] = useState("");
  const [editGroupCapacity, setEditGroupCapacity] = useState("20");
  const [editGroupLocation, setEditGroupLocation] = useState("");
  const [editGroupCode, setEditGroupCode] = useState("");
  const [editGroupStartsAt, setEditGroupStartsAt] = useState("");
  const [editGroupEndsAt, setEditGroupEndsAt] = useState("");
  const [scheduleCohortId, setScheduleCohortId] = useState<number | null>(null);
  const [editCohortId, setEditCohortId] = useState<number | null>(null);
  const [scheduleRows, setScheduleRows] = useState<TrainingAssignmentCourse["cohorts"][number]["schedules"]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const tabRefs = useRef<Partial<Record<"students" | "instructors" | "groups", HTMLButtonElement | null>>>({});

  const refresh = useCallback(async () => {
    const [overview, roster, instructors] = await Promise.all([apiGetTrainingAssignments(centerSlug), apiGetCourseEnrollments(centerSlug, courseSlug, studentSearch), apiGetCourseTeachers(centerSlug, courseSlug)]);
    setCenterTimezone(resolveCenterTimeZone(overview.center?.timezone));
    setCourse(overview.courses.find((item) => item.slug === courseSlug) ?? null);
    setStudents(roster); setTeachers(instructors);
  }, [centerSlug, courseSlug, studentSearch]);

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      void refresh().catch((cause: unknown) => { if (active) setError(cause instanceof Error ? cause.message : "Could not load course management."); })
        .finally(() => { if (active) setLoading(false); });
    }, 250);
    return () => { active = false; window.clearTimeout(timer); };
  }, [refresh]);

  async function submit(action: () => Promise<{ message: string }>): Promise<boolean> {
    setSaving(true); setError(""); setNotice("");
    try {
      const result = await action();
      setNotice(result.message);
      setSelectedMember(null);
      await refresh();
      return true;
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Could not save changes.");
      await refresh().catch(() => undefined);
      return false;
    } finally {
      setSaving(false);
    }
  }

  if (loading) return <p className="rounded-xl bg-white p-5 text-sm text-slate-500">Loading course…</p>;
  if (!course) return <p role="alert" className="rounded-xl bg-white p-5 text-sm text-red-700">Course not found or not published.</p>;

  const cohortAvailability = getCohortAvailabilityState(course.cohorts);
  const selectedCohort = course.cohorts.find((group) => String(group.id) === cohortId) ?? null;
  const scheduleCohort = scheduleCohortId
    ? course.cohorts.find((group) => group.id === scheduleCohortId) ?? null
    : null;
  const selectedMemberActiveEnrollment = selectedMember
    ? students.find((row) => row.student.id === selectedMember.id && row.status === "active")
    : null;
  const tabKeys: ("students" | "instructors" | "groups")[] = scheduleOnly ? ["groups"] : [
    "students",
    "instructors",
    ...(course.enrollment_mode === "cohort_based" ? (["groups"] as const) : []),
  ];

  function handleTabKeyDown(event: KeyboardEvent<HTMLButtonElement>, currentIndex: number) {
    let nextIndex = currentIndex;
    if (event.key === "ArrowRight") {
      nextIndex = (currentIndex + 1) % tabKeys.length;
    } else if (event.key === "ArrowLeft") {
      nextIndex = (currentIndex - 1 + tabKeys.length) % tabKeys.length;
    } else if (event.key === "Home") {
      nextIndex = 0;
    } else if (event.key === "End") {
      nextIndex = tabKeys.length - 1;
    } else {
      return;
    }
    event.preventDefault();
    const nextKey = tabKeys[nextIndex];
    setTab(nextKey);
    tabRefs.current[nextKey]?.focus();
  }

  async function handleSaveGroupDetails() {
    if (!editCohortId) return;
    const trimmedStart = editGroupStartsAt.trim();
    const trimmedEnd = editGroupEndsAt.trim();
    const parsedStart = trimmedStart ? fromCenterDateTimeLocal(trimmedStart, centerTimezone) : null;
    const parsedEnd = trimmedEnd ? fromCenterDateTimeLocal(trimmedEnd, centerTimezone) : null;

    if ((trimmedStart && !parsedStart) || (trimmedEnd && !parsedEnd)) {
      setError(`Enter a valid class group date and time in ${centerTimezone}.`);
      return;
    }

    const saved = await submit(() =>
      apiUpdateCohort(centerSlug, editCohortId, {
        name: editGroupName,
        code: editGroupCode || null,
        capacity: Number(editGroupCapacity),
        starts_at: parsedStart,
        ends_at: parsedEnd,
        location_label: editGroupLocation || null,
      })
    );
    if (saved) setEditCohortId(null);
  }

  async function handleAssignGroupTeacher() {
    if (!editCohortId || !selectedMember) return;
    const saved = await submit(() =>
      apiUpdateCohort(centerSlug, editCohortId, { teacher_user_id: selectedMember.id })
    );
    if (saved) setEditCohortId(null);
  }

  function openGroupDetails(group: TrainingAssignmentCourse["cohorts"][number]) {
    setScheduleCohortId(null);
    setEditCohortId(group.id);
    setEditGroupName(group.name);
    setEditGroupCode(group.code ?? "");
    setEditGroupCapacity(String(group.capacity));
    setEditGroupLocation(group.location_label ?? "");
    setEditGroupStartsAt(toCenterDateTimeLocal(group.starts_at, centerTimezone));
    setEditGroupEndsAt(toCenterDateTimeLocal(group.ends_at, centerTimezone));
  }

  function openGroupSchedule(group: TrainingAssignmentCourse["cohorts"][number]) {
    setError("");
    let repairedInvalidTimes = false;
    const rows = group.schedules.map((slot) => {
      const normalizedStartTime = normalizeScheduleClock(slot.start_time);
      const startTime = normalizedStartTime && normalizedStartTime < "23:59"
        ? normalizedStartTime
        : "09:00";
      const savedEndTime = normalizeScheduleClock(slot.end_time);
      const endTime = savedEndTime && savedEndTime > startTime
        ? savedEndTime
        : oneHourAfter(startTime);
      if (!normalizedStartTime || normalizedStartTime === "23:59" || !savedEndTime || savedEndTime <= startTime) {
        repairedInvalidTimes = true;
      }

      return {
        ...slot,
        delivery_mode: course?.study_format === "online" ? "online" as const : slot.delivery_mode,
        start_time: startTime,
        end_time: endTime,
      };
    });
    setScheduleCohortId(group.id);
    setScheduleRows(rows);
    setNotice(repairedInvalidTimes
      ? locale === "fr"
        ? "Un horaire enregistré était invalide. Une fin provisoire a été proposée ; vérifiez-la et enregistrez pour appliquer la correction."
        : locale === "ar"
          ? "كان وقت نهاية حصة محفوظة غير صالح. تم اقتراح نهاية مؤقتة؛ راجعها واحفظ الجدول لتطبيق التصحيح."
          : "A saved lesson had an invalid time range. A temporary end time was suggested; review it and save to apply the correction."
      : "");
  }

  return <section className="space-y-4">
    <header className="flex flex-wrap items-start justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-5">
      <div>
        <Link href="/admin/training-assignments" className="text-xs font-bold text-teal-700 hover:underline">← All courses</Link>
        <h2 className="mt-2 text-xl font-black text-[#092443]">{course.title}</h2>
        <div className="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-slate-600">
          <span className="capitalize">{course.study_format.replaceAll("_", " ")}</span>
          <span aria-hidden="true">·</span>
          <span className={`inline-flex rounded-full border px-2.5 py-0.5 font-bold ${course.enrollment_mode === "individual" ? "border-sky-200 bg-sky-50 text-sky-800" : "border-teal-200 bg-teal-50 text-teal-800"}`}>
            {course.enrollment_mode === "individual" ? "Individual enrollment (no group required)" : "Cohort-based enrollment (group required)"}
          </span>
          <span aria-hidden="true">·</span>
          <span>{course.active_student_count} active {course.active_student_count === 1 ? "student" : "students"}</span>
        </div>
      </div>
      <Link
        href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(course.slug)}`}
        className="rounded-xl border border-slate-200 px-3.5 py-2 text-xs font-bold text-[#092443] hover:bg-slate-50"
      >
        Open Course Workspace
      </Link>
    </header>
    {error && <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{error}</p>}{notice && <p role="status" className="rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm text-teal-800">{notice}</p>}
    {!scheduleOnly && <div role="tablist" aria-label="Course assignment sections" className="flex flex-wrap gap-2">
      {tabKeys.map((key, index) => (
        <button
          key={key}
          ref={(el) => {
            tabRefs.current[key] = el;
          }}
          id={`tab-${key}`}
          type="button"
          role="tab"
          aria-selected={tab === key}
          aria-controls={`panel-${key}`}
          tabIndex={tab === key ? 0 : -1}
          onKeyDown={(event) => handleTabKeyDown(event, index)}
          onClick={() => setTab(key)}
          className={`rounded-lg px-4 py-2 text-xs font-bold capitalize focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] ${tab === key ? "bg-[#092443] text-white" : "border border-slate-200 bg-white text-slate-600 hover:bg-slate-50"}`}
        >
          {key === "groups" ? "Class Groups" : key}
        </button>
      ))}
    </div>}
    {tab === "students" && <div role="tabpanel" id="panel-students" aria-labelledby="tab-students" className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
          <div>
            <b>Course Enrollments</b>
            <p className="text-[11px] text-slate-500">Active and historical enrollment records are preserved for auditability.</p>
          </div>
          <input aria-label="Search enrolled students" value={studentSearch} onChange={(event) => setStudentSearch(event.target.value)} placeholder="Search students" className="rounded-lg border px-3 py-2 text-xs" />
        </div>
        {students.length ? (
          <ul className="divide-y divide-slate-100">
            {students.map((row) => {
              const statusTone = row.status === "active"
                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                : row.status === "suspended"
                  ? "border-amber-200 bg-amber-50 text-amber-800"
                  : "border-slate-200 bg-slate-100 text-slate-600";
              return (
                <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-4">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="text-sm font-bold text-slate-800">{row.student.name}</p>
                      <span className={`inline-flex rounded-full border px-2 py-0.5 text-[10px] font-bold capitalize ${statusTone}`}>
                        {row.status.replaceAll("_", " ")}
                      </span>
                    </div>
                    <p className="text-xs text-slate-500">
                      {row.student.email}
                      {row.cohort ? ` · Group: ${row.cohort.name}` : ""}
                      {` · Since ${new Date(row.start_at).toLocaleDateString()}`}
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {course.enrollment_mode === "cohort_based" && row.status === "active" && (
                      <select
                        aria-label={`Move ${row.student.name} to another class group`}
                        value=""
                        onChange={(event) => {
                          const nextGroup = Number(event.target.value);
                          if (nextGroup && nextGroup !== row.cohort?.id) {
                            void submit(() => apiUpdateEnrollmentStatus(centerSlug, row.id, "active", nextGroup));
                          }
                        }}
                        className="rounded border px-2 py-1 text-xs"
                      >
                        <option value="">Transfer group…</option>
                        {course.cohorts
                          .filter((group) => group.id !== row.cohort?.id && ["open", "in_progress"].includes(group.status))
                          .map((group) => {
                            const remaining = getCohortRemainingSeats(group);
                            return (
                              <option key={group.id} value={group.id} disabled={remaining <= 0}>
                                {group.name} ({group.active_enrollment_count}/{group.capacity}{remaining <= 0 ? " · Full" : ""})
                              </option>
                            );
                          })}
                      </select>
                    )}
                    {row.status !== "cancelled" && row.status !== "completed" && (
                      <select aria-label={`Update ${row.student.name} enrollment`} value={row.status} onChange={(event) => void submit(() => apiUpdateEnrollmentStatus(centerSlug, row.id, event.target.value))} className="rounded border px-2 py-1 text-xs">
                        <option value="active">Active</option>
                        <option value="suspended">Suspended</option>
                        <option value="cancelled">Cancelled</option>
                      </select>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        ) : <p className="p-5 text-sm text-slate-500">No matching enrollments.</p>}
      </div>
      <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
        <h3 className="font-bold text-slate-900">Enroll a student</h3>
        <CenterMemberPicker centerSlug={centerSlug} selectedId={selectedMember?.id ?? null} onSelect={setSelectedMember} label="Active center member" />
        {selectedMemberActiveEnrollment && (
          <p role="status" className="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-900">
            Already actively enrolled{selectedMemberActiveEnrollment.cohort ? ` in ${selectedMemberActiveEnrollment.cohort.name}` : ""}. Use the roster to transfer groups.
          </p>
        )}
        {course.enrollment_mode === "cohort_based" && (
          <div className="space-y-1.5">
            <label htmlFor="enroll-cohort-select" className="block text-xs font-bold">
              Class group <span className="text-rose-600">*</span>
            </label>
            <select
              id="enroll-cohort-select"
              value={cohortId}
              onChange={(event) => setCohortId(event.target.value)}
              className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-xs"
            >
              <option value="">Select an eligible class group…</option>
              {course.cohorts.map((group) => {
                const selectable = isCohortSelectable(group);
                const remaining = getCohortRemainingSeats(group);
                const suffix = !["open", "in_progress"].includes(group.status)
                  ? ` (${group.status.replaceAll("_", " ")})`
                  : remaining <= 0
                    ? " (Full)"
                    : ` (${remaining} seats left)`;
                return (
                  <option key={group.id} value={group.id} disabled={!selectable}>
                    {group.name} · {group.active_enrollment_count}/{group.capacity}{suffix}
                  </option>
                );
              })}
            </select>
            {!cohortAvailability.hasEligible && (
              <p className="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-900">
                {cohortAvailability.message}{" "}
                <button
                  type="button"
                  onClick={() => setTab("groups")}
                  className="font-bold underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                >
                  {cohortAvailability.actionLabel}
                </button>
              </p>
            )}
          </div>
        )}
        {course.enrollment_mode === "individual" && <p className="text-xs text-slate-500">Individual course — no class group required. Student access and profile are ensured without removing existing roles.</p>}
        {course.pricing_mode !== "free" && <><label className="flex items-start gap-2 text-xs text-slate-700"><input type="checkbox" checked={financialConfirmed} onChange={(event) => setFinancialConfirmed(event.target.checked)} className="mt-0.5" /><span>I confirm the payment or quote arrangement for this enrollment.</span></label><label className="block text-xs font-bold">Authorization note<textarea value={financialNote} onChange={(event) => setFinancialNote(event.target.value)} maxLength={500} required className="mt-1 min-h-20 w-full rounded-lg border px-3 py-2 font-normal" placeholder="Receipt, agreement, or quote reference" /></label></>}
        <button disabled={saving || !selectedMember || Boolean(selectedMemberActiveEnrollment) || (course.enrollment_mode === "cohort_based" && (!selectedCohort || !isCohortSelectable(selectedCohort))) || (course.pricing_mode !== "free" && (!financialConfirmed || !financialNote.trim()))} onClick={() => selectedMember && void submit(() => apiAddCourseEnrollment(centerSlug, courseSlug, selectedMember.id, course.enrollment_mode === "cohort_based" ? Number(cohortId) : undefined, course.pricing_mode === "free" ? undefined : { confirmed: financialConfirmed, note: financialNote.trim() }))} className="w-full rounded-lg bg-teal-700 px-3 py-2.5 text-xs font-bold text-white disabled:opacity-50">Enroll student</button>
        <Link href="/admin/users" className="block text-center text-xs font-semibold text-teal-700">Manage center members and roles</Link>
      </div>
    </div>}
    {tab === "instructors" && <div role="tabpanel" id="panel-instructors" aria-labelledby="tab-instructors" className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px]"><div className="rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Course instructors</h3><p className="mt-2 text-xs text-slate-600">Course-level access does not place an instructor on the timetable. Assign a teacher to a class group to schedule their meetings.</p>{teachers.length ? <ul className="mt-3 divide-y">{teachers.map((teacher) => <li key={teacher.id} className="flex items-center justify-between gap-2 py-3 text-sm"><div><b>{teacher.name}</b><span className="ml-2 text-slate-500">{teacher.email}</span></div><button type="button" onClick={() => void submit(() => apiRemoveCourseTeacher(centerSlug, courseSlug, teacher.id))} className="text-xs font-semibold text-red-700">Remove</button></li>)}</ul> : <p className="mt-3 text-sm text-slate-500">No course instructor assigned.</p>}</div><div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Assign instructor</h3><CenterMemberPicker centerSlug={centerSlug} role="teacher" selectedId={selectedMember?.id ?? null} onSelect={setSelectedMember} label="Active teacher" /><button disabled={saving || !selectedMember} onClick={() => selectedMember && void submit(() => apiAssignCourseTeacher(centerSlug, courseSlug, selectedMember.id))} className="w-full rounded-lg bg-teal-700 px-3 py-2.5 text-xs font-bold text-white disabled:opacity-50">Assign teacher</button></div></div>}
    {tab === "groups" && <div role="tabpanel" id="panel-groups" aria-labelledby={scheduleOnly ? undefined : "tab-groups"} className="space-y-5">
      {scheduleOnly && <p className="rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm leading-6 text-sky-950">Set lesson times on a class group, then assign its teacher. The teacher timetable is derived from these group or lesson assignments.</p>}
      {editCohortId && <div className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4 md:grid-cols-2" aria-labelledby="edit-cohort-details-title"><div className="space-y-3"><header className="flex items-center justify-between gap-3"><h3 id="edit-cohort-details-title" className="text-sm font-bold">Edit class group details</h3><button type="button" onClick={() => setEditCohortId(null)} className="rounded-md px-2 py-1 text-xs font-bold text-slate-500 hover:bg-slate-100">Close</button></header><label className="block text-xs font-bold">Name<input value={editGroupName} onChange={(event) => setEditGroupName(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Code<input value={editGroupCode} onChange={(event) => setEditGroupCode(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Capacity<input type="number" min="1" value={editGroupCapacity} onChange={(event) => setEditGroupCapacity(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Starts ({centerTimezone})<input type="datetime-local" value={editGroupStartsAt} onChange={(event) => setEditGroupStartsAt(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Ends ({centerTimezone})<input type="datetime-local" value={editGroupEndsAt} onChange={(event) => setEditGroupEndsAt(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Location<input value={editGroupLocation} onChange={(event) => setEditGroupLocation(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><button type="button" disabled={saving || !editGroupName.trim()} onClick={handleSaveGroupDetails} className="rounded-lg border px-4 py-2.5 text-xs font-bold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]">Save group details</button></div><div className="space-y-3"><h3 className="text-sm font-bold">Group teacher</h3><CenterMemberPicker centerSlug={centerSlug} role="teacher" selectedId={selectedMember?.id ?? null} onSelect={setSelectedMember} label="Assign or replace this group’s teacher" /><button type="button" disabled={saving || !selectedMember} onClick={handleAssignGroupTeacher} className="rounded-lg bg-teal-700 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">Assign group teacher</button></div></div>}
      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px]"><div className="space-y-4"><div className="rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Class groups</h3>{course.cohorts.length ? <ul className="mt-3 divide-y">{course.cohorts.map((group) => <li key={group.id} className="py-3"><div className="flex flex-wrap items-center justify-between gap-2"><div><b className="text-sm">{group.name}</b><span className="ml-2 text-xs capitalize text-slate-500">{group.status.replaceAll("_", " ")}</span><p className="mt-1 text-xs text-slate-500">{group.active_enrollment_count}/{group.capacity} students · {group.teacher?.name ?? "No teacher"} · {group.location_label ?? "No location"}</p><p className="mt-1 text-xs text-slate-500">Starts: {formatCenterDateTime(group.starts_at, centerTimezone)} · Ends: {formatCenterDateTime(group.ends_at, centerTimezone)}</p><p className="mt-1 text-xs text-slate-500">{group.schedules.map((slot) => `${["", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"][slot.day_of_week]} ${slot.start_time.slice(0, 5)}–${slot.end_time.slice(0, 5)} ${slot.delivery_mode === "online" ? "Online" : (slot.location_label ? `· ${slot.location_label}` : "In person")}`).join(" · ") || "No weekly schedule"}</p></div><div className="flex gap-2"><button type="button" onClick={() => openGroupSchedule(group)} className="rounded-md border border-slate-300 px-2 py-1.5 text-[11px] font-bold text-[#092443] hover:bg-slate-50">Edit schedule</button><button type="button" onClick={() => openGroupDetails(group)} className="rounded-md border border-slate-200 px-2 py-1.5 text-[11px] font-bold text-slate-700 hover:bg-slate-50">Edit details</button>{group.status === "draft" && <button type="button" onClick={() => void submit(() => apiUpdateCohort(centerSlug, group.id, { status: "open" }))} className="rounded-md bg-teal-700 px-2 py-1 text-[11px] font-bold text-white">Open group</button>}{group.status === "open" && <button type="button" onClick={() => void submit(() => apiUpdateCohort(centerSlug, group.id, { status: "in_progress" }))} className="rounded-md border px-2 py-1 text-[11px] font-bold">Start</button>}</div></div></li>)}</ul> : <p className="mt-3 text-sm text-slate-500">No class groups have been created.</p>}</div>{scheduleCohortId && (
        <CohortWeeklyScheduleEditor
          key={scheduleCohortId}
          entries={scheduleRows}
          studyFormat={course.study_format}
          saving={saving}
          locale={locale}
          timezone={centerTimezone}
          centerSlug={centerSlug}
          cohortId={scheduleCohortId}
          cohortStartsAt={scheduleCohort?.starts_at ?? null}
          cohortEndsAt={scheduleCohort?.ends_at ?? null}
          cohortName={scheduleCohort?.name ?? ""}
          cohortPeriod={scheduleCohort
            ? `${formatCenterDateTime(scheduleCohort.starts_at, centerTimezone)} – ${formatCenterDateTime(scheduleCohort.ends_at, centerTimezone)}`
            : ""}
          cohortStatus={scheduleCohort?.status ?? "draft"}
          saveError={error}
          onChange={(entries) => { setScheduleRows(entries); setError(""); }}
          onClose={() => setScheduleCohortId(null)}
          onSave={() => submit(() => apiSaveCohortSchedules(centerSlug, scheduleCohortId, scheduleRows)).then((saved) => {
            if (saved) setScheduleCohortId(null);
            return saved;
          })}
        />
      )}</div><form className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5" onSubmit={(event) => { event.preventDefault(); void submit(() => apiCreateCourseCohort(centerSlug, courseSlug, { name: groupName, capacity: Number(capacity) })); }}><h3 className="font-bold">Create class group</h3><label className="block text-xs font-bold">Group name<input required value={groupName} onChange={(event) => setGroupName(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Capacity<input type="number" min="1" required value={capacity} onChange={(event) => setCapacity(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><button disabled={saving} className="w-full rounded-lg bg-teal-700 px-3 py-2.5 text-xs font-bold text-white">Create draft group</button><p className="text-xs text-slate-500">Open a draft group to accept enrollments. Students assigned below remain rostered by group.</p></form></div>
    </div>}
  </section>;
}
