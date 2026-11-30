"use client";

import { useEffect, useMemo, useState } from "react";
import {
  apiAssignTeacherToCohort,
  apiEnrollStudentInCohort,
  apiGetTrainingAssignments,
  type TrainingAssignmentData,
} from "@/lib/admin";

export default function TrainingAssignmentForm({ centerSlug }: { centerSlug: string }) {
  const [data, setData] = useState<TrainingAssignmentData | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [assignmentType, setAssignmentType] = useState<"student" | "teacher">("student");
  const [courseId, setCourseId] = useState("");
  const [cohortId, setCohortId] = useState("");
  const [userId, setUserId] = useState("");

  async function refresh() {
    const result = await apiGetTrainingAssignments(centerSlug);
    setData(result);
    setCourseId((current) => current && result.courses.some((course) => String(course.id) === current) ? current : String(result.courses[0]?.id ?? ""));
    const firstCourse = result.courses.find((course) => String(course.id) === courseId) ?? result.courses[0];
    setCohortId((current) => current && firstCourse?.cohorts.some((cohort) => String(cohort.id) === current) ? current : String(firstCourse?.cohorts[0]?.id ?? ""));
  }

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      setLoading(true);
      void apiGetTrainingAssignments(centerSlug).then((result) => {
        if (!active) return;
        setData(result);
        setCourseId(String(result.courses[0]?.id ?? ""));
        setCohortId(String(result.courses[0]?.cohorts[0]?.id ?? ""));
        setError("");
      }).catch((cause: unknown) => {
        if (active) setError(cause instanceof Error ? cause.message : "Could not load courses and groups.");
      }).finally(() => { if (active) setLoading(false); });
    }, 0);
    return () => { active = false; window.clearTimeout(timer); };
  }, [centerSlug]);

  const selectedCourse = data?.courses.find((course) => String(course.id) === courseId);
  const cohorts = selectedCourse?.cohorts ?? [];
  const selectedCohort = cohorts.find((cohort) => String(cohort.id) === cohortId);
  const eligibleMembers = useMemo(
    () => data?.members.filter((member) => assignmentType === "student" || member.roles.includes("teacher")) ?? [],
    [data, assignmentType]
  );
  const cohortFull = Boolean(selectedCohort && selectedCohort.active_enrollment_count >= selectedCohort.capacity);

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!cohortId || !userId) return;
    setSaving(true); setError(""); setNotice("");
    try {
      const id = Number(cohortId); const memberId = Number(userId);
      const result = assignmentType === "student"
        ? await apiEnrollStudentInCohort(centerSlug, id, memberId)
        : await apiAssignTeacherToCohort(centerSlug, id, memberId);
      setNotice(result.message);
      await refresh();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Could not complete the assignment.");
    } finally { setSaving(false); }
  }

  return <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs">
    <div className="mb-4">
      <h2 className="text-base font-black text-[#092443]">Link a user or teacher to a training</h2>
      <p className="mt-1 text-xs text-slate-600">Enroll a student in a group or assign a teacher to one.</p>
    </div>
    {error && <p role="alert" className="mb-3 rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-800">{error}</p>}
    {notice && <p role="status" className="mb-3 rounded-lg border border-teal-200 bg-teal-50 p-3 text-xs text-teal-800">{notice}</p>}
    {loading ? <p className="text-xs text-slate-500">Loading training groups…</p> : !data?.courses.length ? <p className="rounded-lg bg-slate-50 p-4 text-xs text-slate-600">There are no published courses with an open or in-progress group. Create a training group before assigning users.</p> : <form onSubmit={(event) => void handleSubmit(event)} className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
      <label className="text-xs font-bold text-slate-700">Assign as
        <select value={assignmentType} onChange={(event) => { setAssignmentType(event.target.value as "student" | "teacher"); setUserId(""); }} className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 font-medium">
          <option value="student">Student</option><option value="teacher">Teacher</option>
        </select>
      </label>
      <label className="text-xs font-bold text-slate-700">Training / course
        <select value={courseId} onChange={(event) => { const next = data.courses.find((course) => String(course.id) === event.target.value); setCourseId(event.target.value); setCohortId(String(next?.cohorts[0]?.id ?? "")); }} className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 font-medium">
          {data.courses.map((course) => <option key={course.id} value={course.id}>{course.title}</option>)}
        </select>
      </label>
      <label className="text-xs font-bold text-slate-700">Group
        <select value={cohortId} onChange={(event) => setCohortId(event.target.value)} disabled={!cohorts.length} className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 font-medium disabled:bg-slate-50">
          {cohorts.length ? cohorts.map((cohort) => <option key={cohort.id} value={cohort.id}>{cohort.name} · {cohort.status.replaceAll("_", " ")}</option>) : <option value="">No active groups</option>}
        </select>
        {selectedCohort && <span className="mt-1 block text-[10px] font-normal text-slate-500">{assignmentType === "student" ? `${selectedCohort.active_enrollment_count}/${selectedCohort.capacity} students` : `Current teacher: ${selectedCohort.teacher?.name ?? "None"}`}</span>}
      </label>
      <label className="text-xs font-bold text-slate-700">{assignmentType === "student" ? "Student" : "Teacher"}
        <select required value={userId} onChange={(event) => setUserId(event.target.value)} disabled={!eligibleMembers.length} className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 font-medium disabled:bg-slate-50">
          <option value="">Select a {assignmentType}</option>
          {eligibleMembers.map((member) => <option key={member.id} value={member.id}>{member.name} · {member.email}</option>)}
        </select>
        {!eligibleMembers.length && <span className="mt-1 block text-[10px] font-normal text-amber-700">Add an active {assignmentType} member to this center first.</span>}
        {assignmentType === "student" && eligibleMembers.length > 0 && <span className="mt-1 block text-[10px] font-normal text-slate-500">Any active center member can be enrolled; student access is added when needed.</span>}
      </label>
      <div className="md:col-span-2 xl:col-span-4">
        <button type="submit" disabled={saving || !cohortId || !userId || (assignmentType === "student" && cohortFull)} className="rounded-xl bg-[#092443] px-4 py-2.5 text-xs font-extrabold text-white hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-50">
          {saving ? "Saving…" : assignmentType === "student" ? "Enroll student" : "Assign teacher"}
        </button>
        {assignmentType === "student" && cohortFull && <span className="ml-3 text-xs text-amber-700">This group is full.</span>}
      </div>
    </form>}
  </section>;
}
