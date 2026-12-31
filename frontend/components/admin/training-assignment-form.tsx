"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { apiGetTrainingAssignments, type TrainingAssignmentData } from "@/lib/admin";

export default function TrainingAssignmentForm({ centerSlug }: { centerSlug: string }) {
  const [data, setData] = useState<TrainingAssignmentData | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;
    void apiGetTrainingAssignments(centerSlug).then((result) => { if (active) { setData(result); setError(""); } })
      .catch((cause: unknown) => { if (active) setError(cause instanceof Error ? cause.message : "Could not load courses."); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [centerSlug]);

  if (loading) return <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-500">Loading courses…</p>;
  if (error) return <p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">{error}</p>;
  if (!data?.courses.length) return <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">No published courses are available for this center.</p>;

  return <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xs">
    <div className="border-b border-slate-100 px-5 py-4"><h2 className="font-black text-[#092443]">Published courses</h2><p className="mt-1 text-xs text-slate-500">Open a course to manage students, class groups, and instructors.</p></div>
    <div className="overflow-x-auto"><table className="w-full min-w-[760px] text-left text-sm"><thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-5 py-3">Course</th><th className="px-4 py-3">Format</th><th className="px-4 py-3">Enrollment</th><th className="px-4 py-3">Students</th><th className="px-4 py-3">Class groups</th><th className="px-5 py-3">Instructors</th><th className="px-4 py-3" /></tr></thead>
      <tbody className="divide-y divide-slate-100">{data.courses.map((course) => <tr key={course.id}>
        <td className="px-5 py-4 font-bold text-slate-900">{course.title}</td>
        <td className="px-4 py-4 capitalize text-slate-600">{course.study_format.replaceAll("_", " ")}</td>
        <td className="px-4 py-4">
          <span className={`inline-flex rounded-full border px-2.5 py-0.5 text-xs font-bold ${course.enrollment_mode === "individual" ? "border-sky-200 bg-sky-50 text-sky-800" : "border-teal-200 bg-teal-50 text-teal-800"}`}>
            {course.enrollment_mode === "individual" ? "Individual" : "Cohort-based"}
          </span>
        </td>
        <td className="px-4 py-4 text-slate-600">{course.active_student_count}</td>
        <td className="px-4 py-4 text-slate-600">
          {course.enrollment_mode === "cohort_based"
            ? `${course.cohorts.filter((cohort) => ["open", "in_progress"].includes(cohort.status)).length} open / ${course.cohorts.length} total`
            : "Not required"}
        </td>
        <td className="px-5 py-4 text-slate-600">{course.teachers.map((teacher) => teacher.name).join(", ") || "—"}</td>
        <td className="px-4 py-4">
          <div className="flex flex-wrap gap-2">
            <Link href={`/admin/training-assignments/${encodeURIComponent(course.slug)}?center=${encodeURIComponent(centerSlug)}`} className="rounded-lg bg-[#092443] px-3 py-2 text-xs font-bold text-white hover:bg-[#123b64]">Manage</Link>
            <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(course.slug)}`} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Course</Link>
          </div>
        </td>
      </tr>)}</tbody></table></div>
  </div>;
}
