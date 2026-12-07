"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import CenterMemberPicker from "@/components/admin/shared/center-member-picker";
import { getCohortRemainingSeats, isCohortSelectable } from "@/components/admin/students/students-helpers.mjs";
import { apiAddCourseEnrollment, apiAssignCourseTeacher, apiCreateCourseCohort, apiGetCourseEnrollments, apiGetCourseTeachers, apiGetTrainingAssignments, apiRemoveCourseTeacher, apiSaveCohortSchedules, apiUpdateCohort, apiUpdateEnrollmentStatus, type CourseEnrollmentRow, type TrainingAssignmentCourse } from "@/lib/admin";
import type { CenterMember } from "@/lib/admin";

export default function TrainingCourseManager({ centerSlug, courseSlug }: { centerSlug: string; courseSlug: string }) {
  const [course, setCourse] = useState<TrainingAssignmentCourse | null>(null);
  const [students, setStudents] = useState<CourseEnrollmentRow[]>([]);
  const [teachers, setTeachers] = useState<{ id: number; name: string; email: string }[]>([]);
  const [selectedMember, setSelectedMember] = useState<CenterMember | null>(null);
  const [studentSearch, setStudentSearch] = useState("");
  const [cohortId, setCohortId] = useState("");
  const [financialConfirmed, setFinancialConfirmed] = useState(false);
  const [financialNote, setFinancialNote] = useState("");
  const [tab, setTab] = useState<"students" | "instructors" | "groups">("students");
  const [groupName, setGroupName] = useState("");
  const [capacity, setCapacity] = useState("20");
  const [editGroupName, setEditGroupName] = useState("");
  const [editGroupCapacity, setEditGroupCapacity] = useState("20");
  const [editGroupLocation, setEditGroupLocation] = useState("");
  const [editGroupCode, setEditGroupCode] = useState("");
  const [editGroupStartsAt, setEditGroupStartsAt] = useState("");
  const [editGroupEndsAt, setEditGroupEndsAt] = useState("");
  const [scheduleCohortId, setScheduleCohortId] = useState<number | null>(null);
  const [scheduleRows, setScheduleRows] = useState<TrainingAssignmentCourse["cohorts"][number]["schedules"]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const refresh = useCallback(async () => {
    const [overview, roster, instructors] = await Promise.all([apiGetTrainingAssignments(centerSlug), apiGetCourseEnrollments(centerSlug, courseSlug, studentSearch), apiGetCourseTeachers(centerSlug, courseSlug)]);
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

  async function submit(action: () => Promise<{ message: string }>) {
    setSaving(true); setError(""); setNotice("");
    try { const result = await action(); setNotice(result.message); setSelectedMember(null); await refresh(); }
    catch (cause) { setError(cause instanceof Error ? cause.message : "Could not save changes."); }
    finally { setSaving(false); }
  }

  if (loading) return <p className="rounded-xl bg-white p-5 text-sm text-slate-500">Loading course…</p>;
  if (!course) return <p role="alert" className="rounded-xl bg-white p-5 text-sm text-red-700">Course not found or not published.</p>;

  const eligibleCohorts = course.cohorts.filter((group) => isCohortSelectable(group));
  const selectedCohort = course.cohorts.find((group) => String(group.id) === cohortId) ?? null;
  const selectedMemberActiveEnrollment = selectedMember
    ? students.find((row) => row.student.id === selectedMember.id && row.status === "active")
    : null;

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
    <div role="tablist" aria-label="Course assignment sections" className="flex flex-wrap gap-2">
      {(["students", "instructors", ...(course.enrollment_mode === "cohort_based" ? ["groups"] : [])] as ("students" | "instructors" | "groups")[]).map((key) => (
        <button
          key={key}
          type="button"
          role="tab"
          aria-selected={tab === key}
          onClick={() => setTab(key)}
          className={`rounded-lg px-4 py-2 text-xs font-bold capitalize focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] ${tab === key ? "bg-[#092443] text-white" : "border border-slate-200 bg-white text-slate-600 hover:bg-slate-50"}`}
        >
          {key === "groups" ? "Class Groups" : key}
        </button>
      ))}
    </div>
    {tab === "groups" && scheduleCohortId && <div className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4 md:grid-cols-2"><div className="space-y-3"><h3 className="text-sm font-bold">Edit class group</h3><label className="block text-xs font-bold">Name<input value={editGroupName} onChange={(event) => setEditGroupName(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Code<input value={editGroupCode} onChange={(event) => setEditGroupCode(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Capacity<input type="number" min="1" value={editGroupCapacity} onChange={(event) => setEditGroupCapacity(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Starts<input type="datetime-local" value={editGroupStartsAt} onChange={(event) => setEditGroupStartsAt(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Ends<input type="datetime-local" value={editGroupEndsAt} onChange={(event) => setEditGroupEndsAt(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Location<input value={editGroupLocation} onChange={(event) => setEditGroupLocation(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><button type="button" disabled={saving || !editGroupName.trim()} onClick={() => void submit(() => apiUpdateCohort(centerSlug, scheduleCohortId, { name: editGroupName, code: editGroupCode || null, capacity: Number(editGroupCapacity), starts_at: editGroupStartsAt || null, ends_at: editGroupEndsAt || null, location_label: editGroupLocation || null }))} className="rounded-lg border px-4 py-2.5 text-xs font-bold">Save group details</button></div><div className="space-y-3"><h3 className="text-sm font-bold">Group teacher</h3><CenterMemberPicker centerSlug={centerSlug} role="teacher" selectedId={selectedMember?.id ?? null} onSelect={setSelectedMember} label="Assign or replace this group’s teacher" /><button type="button" disabled={saving || !selectedMember} onClick={() => selectedMember && void submit(() => apiUpdateCohort(centerSlug, scheduleCohortId, { teacher_user_id: selectedMember.id }))} className="rounded-lg bg-teal-700 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">Assign group teacher</button></div></div>}
    {tab === "students" && <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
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
            {eligibleCohorts.length === 0 && (
              <p className="text-xs text-amber-800">
                No open class groups have available seats.{" "}
                <button type="button" onClick={() => setTab("groups")} className="font-bold underline">
                  Open or create a group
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
    {tab === "instructors" && <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px]"><div className="rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Course instructors</h3>{teachers.length ? <ul className="mt-3 divide-y">{teachers.map((teacher) => <li key={teacher.id} className="flex items-center justify-between gap-2 py-3 text-sm"><div><b>{teacher.name}</b><span className="ml-2 text-slate-500">{teacher.email}</span></div><button type="button" onClick={() => void submit(() => apiRemoveCourseTeacher(centerSlug, courseSlug, teacher.id))} className="text-xs font-semibold text-red-700">Remove</button></li>)}</ul> : <p className="mt-3 text-sm text-slate-500">No course instructor assigned.</p>}</div><div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Assign instructor</h3><CenterMemberPicker centerSlug={centerSlug} role="teacher" selectedId={selectedMember?.id ?? null} onSelect={setSelectedMember} label="Active teacher" /><button disabled={saving || !selectedMember} onClick={() => selectedMember && void submit(() => apiAssignCourseTeacher(centerSlug, courseSlug, selectedMember.id))} className="w-full rounded-lg bg-teal-700 px-3 py-2.5 text-xs font-bold text-white disabled:opacity-50">Assign teacher</button></div></div>}
    {tab === "groups" && <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px]"><div className="space-y-4"><div className="rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Class groups</h3>{course.cohorts.length ? <ul className="mt-3 divide-y">{course.cohorts.map((group) => <li key={group.id} className="py-3"><div className="flex flex-wrap items-center justify-between gap-2"><div><b className="text-sm">{group.name}</b><span className="ml-2 text-xs capitalize text-slate-500">{group.status.replaceAll("_", " ")}</span><p className="mt-1 text-xs text-slate-500">{group.active_enrollment_count}/{group.capacity} students · {group.teacher?.name ?? "No teacher"} · {group.location_label ?? "No location"}</p><p className="mt-1 text-xs text-slate-500">Starts: {group.starts_at ? new Date(group.starts_at).toLocaleDateString() : "Not set"} · Ends: {group.ends_at ? new Date(group.ends_at).toLocaleDateString() : "Not set"}</p><p className="mt-1 text-xs text-slate-500">{group.schedules.map((slot) => `${["", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"][slot.day_of_week]} ${slot.start_time.slice(0, 5)}–${slot.end_time.slice(0, 5)}`).join(" · ") || "No weekly schedule"}</p></div><div className="flex gap-2"><button type="button" onClick={() => { setScheduleCohortId(group.id); setEditGroupName(group.name); setEditGroupCode(group.code ?? String()); setEditGroupCapacity(String(group.capacity)); setEditGroupLocation(group.location_label ?? String()); setEditGroupStartsAt(group.starts_at ? group.starts_at.slice(0, 16) : String()); setEditGroupEndsAt(group.ends_at ? group.ends_at.slice(0, 16) : String()); setScheduleRows(group.schedules.map((slot) => ({ ...slot, start_time: slot.start_time.slice(0, 5), end_time: slot.end_time.slice(0, 5) }))); }} className="rounded-md border px-2 py-1 text-[11px] font-bold">Schedule</button>{group.status === "draft" && <button type="button" onClick={() => void submit(() => apiUpdateCohort(centerSlug, group.id, { status: "open" }))} className="rounded-md bg-teal-700 px-2 py-1 text-[11px] font-bold text-white">Open group</button>}{group.status === "open" && <button type="button" onClick={() => void submit(() => apiUpdateCohort(centerSlug, group.id, { status: "in_progress" }))} className="rounded-md border px-2 py-1 text-[11px] font-bold">Start</button>}</div></div></li>)}</ul> : <p className="mt-3 text-sm text-slate-500">No class groups have been created.</p>}</div>{scheduleCohortId && <div className="rounded-2xl border border-slate-200 bg-white p-5"><h3 className="font-bold">Weekly schedule</h3><div className="mt-3 space-y-2">{scheduleRows.map((slot, index) => <div key={`${index}-${slot.day_of_week}`} className="grid grid-cols-[1fr_1fr_1fr_1fr_auto] gap-2"><select value={slot.day_of_week} onChange={(event) => setScheduleRows((rows) => rows.map((row, i) => i === index ? { ...row, day_of_week: Number(event.target.value) } : row))} className="rounded border px-2 text-xs">{["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"].map((day, i) => <option key={day} value={i + 1}>{day}</option>)}</select><input type="time" value={slot.start_time} onChange={(event) => setScheduleRows((rows) => rows.map((row, i) => i === index ? { ...row, start_time: event.target.value } : row))} className="rounded border px-2 text-xs" /><input type="time" value={slot.end_time} onChange={(event) => setScheduleRows((rows) => rows.map((row, i) => i === index ? { ...row, end_time: event.target.value } : row))} className="rounded border px-2 text-xs" /><input value={slot.location_label ?? ""} onChange={(event) => setScheduleRows((rows) => rows.map((row, i) => i === index ? { ...row, location_label: event.target.value || null } : row))} placeholder="Location" className="rounded border px-2 text-xs" /><button type="button" onClick={() => setScheduleRows((rows) => rows.filter((_, i) => i !== index))} className="text-xs text-red-700">Remove</button></div>)}</div><div className="mt-3 flex gap-2"><button type="button" onClick={() => setScheduleRows((rows) => [...rows, { day_of_week: 1, start_time: "09:00", end_time: "10:00", location_label: null }])} className="rounded-md border px-3 py-2 text-xs font-bold">Add weekly slot</button><button type="button" disabled={saving} onClick={() => void submit(() => apiSaveCohortSchedules(centerSlug, scheduleCohortId, scheduleRows))} className="rounded-md bg-teal-700 px-3 py-2 text-xs font-bold text-white">Save schedule</button></div></div>}</div><form className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5" onSubmit={(event) => { event.preventDefault(); void submit(() => apiCreateCourseCohort(centerSlug, courseSlug, { name: groupName, capacity: Number(capacity) })); }}><h3 className="font-bold">Create class group</h3><label className="block text-xs font-bold">Group name<input required value={groupName} onChange={(event) => setGroupName(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><label className="block text-xs font-bold">Capacity<input type="number" min="1" required value={capacity} onChange={(event) => setCapacity(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border px-3 font-normal" /></label><button disabled={saving} className="w-full rounded-lg bg-teal-700 px-3 py-2.5 text-xs font-bold text-white">Create draft group</button><p className="text-xs text-slate-500">Open a draft group to accept enrollments. Students assigned below remain rostered by group.</p></form></div>}
  </section>;
}
