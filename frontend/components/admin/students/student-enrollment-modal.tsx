"use client";

import Link from "next/link";
import { useEffect, useMemo, useState } from "react";

import {
  apiEnrollCenterAdminStudent,
  type CenterAdminCourseOption,
  type CenterAdminStudentRecord,
} from "@/lib/admin-students";
import {
  getCohortAvailabilityState,
  getCohortRemainingSeats,
  getPricingModeLabel,
  isCohortSelectable,
  requiresFinancialAuthorization,
} from "./students-helpers.mjs";

interface StudentEnrollmentModalProps {
  centerSlug: string;
  student: CenterAdminStudentRecord;
  courseOptions: CenterAdminCourseOption[];
  preferredCourseId?: number | null;
  onClose: () => void;
  onEnrolled: () => Promise<void> | void;
}

export default function StudentEnrollmentModal({
  centerSlug,
  student,
  courseOptions,
  preferredCourseId = null,
  onClose,
  onEnrolled,
}: StudentEnrollmentModalProps) {
  const defaultCourseId =
    preferredCourseId ??
    student.requested_courses.find((item) => item.course && item.handoff_state !== "active_enrollment")
      ?.course?.id ??
    student.requested_courses.find((item) => item.course)?.course?.id ??
    null;

  const [selectedCourseId, setSelectedCourseId] = useState<string>(
    defaultCourseId ? String(defaultCourseId) : ""
  );
  const [selectedCohortId, setSelectedCohortId] = useState<string>("");
  const [financialConfirmed, setFinancialConfirmed] = useState(false);
  const [financialNote, setFinancialNote] = useState("");
  const [step, setStep] = useState<"configure" | "confirm">("configure");
  const [enrolling, setEnrolling] = useState(false);
  const [enrollError, setEnrollError] = useState("");
  const [enrollSuccess, setEnrollSuccess] = useState("");

  useEffect(() => {
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape" && !enrolling) {
        onClose();
      }
    };
    window.addEventListener("keydown", handleKeyDown);
    return () => window.removeEventListener("keydown", handleKeyDown);
  }, [enrolling, onClose]);

  const selectedCourse = useMemo(
    () => courseOptions.find((course) => String(course.id) === selectedCourseId) ?? null,
    [courseOptions, selectedCourseId]
  );

  const selectedCohort = useMemo(
    () =>
      selectedCourse?.cohorts.find((cohort) => String(cohort.id) === selectedCohortId) ?? null,
    [selectedCohortId, selectedCourse]
  );

  const cohortAvailability = useMemo(
    () =>
      selectedCourse?.enrollment_mode === "cohort_based"
        ? getCohortAvailabilityState(selectedCourse.cohorts)
        : null,
    [selectedCourse]
  );

  const needsFinancial = selectedCourse
    ? requiresFinancialAuthorization(selectedCourse.pricing_mode)
    : false;

  const canProceedToConfirm = Boolean(
    selectedCourse &&
      selectedCourse.status === "published" &&
      (selectedCourse.enrollment_mode !== "cohort_based" ||
        (selectedCohort && isCohortSelectable(selectedCohort))) &&
      (!needsFinancial || (financialConfirmed && financialNote.trim().length > 0))
  );

  function handleContinueToConfirm(event: React.FormEvent) {
    event.preventDefault();
    setEnrollError("");
    setEnrollSuccess("");

    if (!selectedCourse) {
      setEnrollError("Please select a course.");
      return;
    }
    if (selectedCourse.status !== "published") {
      setEnrollError("Only published courses can be activated for learning access.");
      return;
    }
    if (selectedCourse.enrollment_mode === "cohort_based" && !selectedCohortId) {
      setEnrollError("Please select an open class group (cohort) with available seats.");
      return;
    }
    if (needsFinancial && !financialConfirmed) {
      setEnrollError("Please confirm financial clearance before activating enrollment.");
      return;
    }
    if (needsFinancial && !financialNote.trim()) {
      setEnrollError("Please enter a financial authorization reference or receipt note.");
      return;
    }

    setStep("confirm");
  }

  async function handleConfirmSubmit() {
    if (!selectedCourse) return;
    setEnrolling(true);
    setEnrollError("");
    setEnrollSuccess("");

    try {
      const matchingLead = student.requested_courses.find(
        (item) => item.course?.id === selectedCourse.id
      );
      const res = await apiEnrollCenterAdminStudent(centerSlug, student.id, {
        course_id: selectedCourse.id,
        cohort_id:
          selectedCourse.enrollment_mode === "cohort_based" && selectedCohortId
            ? Number(selectedCohortId)
            : null,
        financial_confirmed: financialConfirmed,
        financial_authorization_note: financialNote.trim() || null,
        lead_id: matchingLead?.lead_id ?? null,
      });

      setEnrollSuccess(
        res.already_enrolled
          ? "Student is already actively enrolled in this course."
          : "Course enrollment activated and learning access granted."
      );
      setStep("configure");
      await onEnrolled();
    } catch (reason: unknown) {
      setEnrollError(reason instanceof Error ? reason.message : "Unable to activate enrollment.");
      setStep("configure");
    } finally {
      setEnrolling(false);
    }
  }

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-xs"
      role="dialog"
      aria-modal="true"
      aria-labelledby="enrollment-modal-title"
    >
      <div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-slate-200 bg-white p-6 shadow-xl">
        <div className="flex items-start justify-between gap-3 border-b border-slate-100 pb-4">
          <div>
            <p className="text-[11px] font-extrabold tracking-wider text-[#0e8988] uppercase">
              Enrollment Activation
            </p>
            <h2 id="enrollment-modal-title" className="mt-1 text-lg font-black text-[#102b4c]">
              {student.user?.name ?? student.student_code}
            </h2>
            <p className="mt-0.5 text-xs text-slate-500">
              {student.student_code} · {student.user?.email ?? "No email"}
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={enrolling}
            className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-bold text-slate-500 hover:bg-slate-50 hover:text-slate-700 disabled:opacity-50"
          >
            Close
          </button>
        </div>

        {step === "configure" ? (
          <form onSubmit={handleContinueToConfirm} className="mt-4 space-y-4">
            <div>
              <label htmlFor="modal-handoff-course" className="block text-xs font-bold text-slate-700">
                Course
              </label>
              <select
                id="modal-handoff-course"
                value={selectedCourseId}
                onChange={(event) => {
                  setSelectedCourseId(event.target.value);
                  setSelectedCohortId("");
                  setFinancialConfirmed(false);
                  setEnrollError("");
                  setEnrollSuccess("");
                }}
                className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-[#0e8988] focus:outline-none"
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
                <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs text-slate-600">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span>
                      Mode:{" "}
                      <strong className="capitalize text-slate-800">
                        {selectedCourse.enrollment_mode.replace("_", " ")}
                      </strong>
                    </span>
                    <span>
                      Pricing:{" "}
                      <strong className="text-slate-800">
                        {getPricingModeLabel(
                          selectedCourse.pricing_mode,
                          selectedCourse.price,
                          selectedCourse.currency
                        )}
                      </strong>
                    </span>
                  </div>
                  {selectedCourse.teachers.length > 0 && (
                    <p className="mt-1.5">
                      Course teachers:{" "}
                      <span className="font-semibold text-slate-800">
                        {selectedCourse.teachers.map((t) => t.name).join(", ")}
                      </span>
                    </p>
                  )}
                  {selectedCourse.status !== "published" && (
                    <p className="mt-2 font-bold text-rose-700">
                      This course is {selectedCourse.status} and cannot be activated until published.
                    </p>
                  )}
                </div>

                {selectedCourse.enrollment_mode === "cohort_based" ? (
                  <div>
                    <label htmlFor="modal-handoff-cohort" className="block text-xs font-bold text-slate-700">
                      Class group (Cohort)
                    </label>
                    {cohortAvailability && !cohortAvailability.hasEligible ? (
                      <div className="mt-1.5 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                        <p className="font-semibold">{cohortAvailability.message}</p>
                        <Link
                          href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(selectedCourse.slug)}`}
                          className="mt-1.5 inline-block font-bold text-[#0e8988] hover:underline"
                        >
                          {cohortAvailability.actionLabel} →
                        </Link>
                      </div>
                    ) : (
                      <select
                        id="modal-handoff-cohort"
                        value={selectedCohortId}
                        onChange={(event) => setSelectedCohortId(event.target.value)}
                        className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-[#0e8988] focus:outline-none"
                      >
                        <option value="">Select an eligible group…</option>
                        {selectedCourse.cohorts.map((cohort) => {
                          const selectable = isCohortSelectable(cohort);
                          const seats = getCohortRemainingSeats(cohort);
                          return (
                            <option key={cohort.id} value={String(cohort.id)} disabled={!selectable}>
                              {cohort.name} · {cohort.active_enrollment_count}/{cohort.capacity} ({seats} left) ·{" "}
                              {cohort.status}
                              {cohort.teacher ? ` · ${cohort.teacher.name}` : ""}
                            </option>
                          );
                        })}
                      </select>
                    )}
                  </div>
                ) : (
                  <p className="text-xs text-slate-500">
                    Individual enrollment — no class group required.
                  </p>
                )}

                {needsFinancial && (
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
                        I confirm payment or financial clearance has been verified for this student.
                      </span>
                    </label>
                    <div>
                      <label htmlFor="modal-financial-note" className="block text-[11px] font-bold text-amber-900">
                        Authorization reference / receipt note *
                      </label>
                      <input
                        id="modal-financial-note"
                        type="text"
                        value={financialNote}
                        onChange={(event) => setFinancialNote(event.target.value)}
                        placeholder="e.g. Receipt #2045 or Bank transfer verified"
                        className="mt-1 w-full rounded-xl border border-amber-200 bg-white px-3 py-2 text-xs text-slate-800 focus:border-[#0e8988] focus:outline-none"
                      />
                    </div>
                  </div>
                )}
              </>
            )}

            {enrollError && (
              <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold text-rose-800">
                {enrollError}
              </p>
            )}
            {enrollSuccess && (
              <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800">
                {enrollSuccess}
              </p>
            )}

            <div className="flex flex-wrap items-center justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={onClose}
                className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={!canProceedToConfirm}
                className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64] disabled:opacity-50"
              >
                Review &amp; Confirm
              </button>
            </div>
          </form>
        ) : (
          <div className="mt-4 space-y-4">
            <div className="rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-xs text-slate-700">
              <p className="font-extrabold tracking-wider text-teal-800 uppercase">
                Confirm Enrollment Activation
              </p>
              <dl className="mt-3 space-y-2">
                <div className="flex justify-between gap-3">
                  <dt className="text-slate-500">Student</dt>
                  <dd className="text-right font-bold text-[#102b4c]">
                    {student.user?.name ?? student.student_code} ({student.student_code})
                  </dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt className="text-slate-500">Course</dt>
                  <dd className="text-right font-bold text-[#102b4c]">{selectedCourse?.title}</dd>
                </div>
                {selectedCohort && (
                  <div className="flex justify-between gap-3">
                    <dt className="text-slate-500">Class group</dt>
                    <dd className="text-right font-semibold text-slate-800">{selectedCohort.name}</dd>
                  </div>
                )}
                <div className="flex justify-between gap-3">
                  <dt className="text-slate-500">Financial clearance</dt>
                  <dd className="text-right font-semibold text-slate-800">
                    {needsFinancial ? `Verified (${financialNote.trim()})` : "Free course"}
                  </dd>
                </div>
              </dl>
              <p className="mt-3 text-[11px] text-slate-600">
                Activating this enrollment immediately grants the student learning access to the selected course.
              </p>
            </div>

            <div className="flex flex-wrap items-center justify-end gap-2">
              <button
                type="button"
                disabled={enrolling}
                onClick={() => setStep("configure")}
                className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
              >
                Back to edit
              </button>
              <button
                type="button"
                disabled={enrolling}
                onClick={() => void handleConfirmSubmit()}
                className="rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-bold text-white hover:bg-[#0b7271] disabled:opacity-50"
              >
                {enrolling ? "Activating enrollment…" : "Confirm & Activate Enrollment"}
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
