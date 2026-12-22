
import Link from "next/link";

import type {
  LearningOverview,
  LearningContentStatus,
  LessonStepStatus,
  LessonProgressStatus,
} from "@/lib/learning";

interface LearningSidebarProps {
  overview: LearningOverview;
  lessonHrefPrefix: string;
  lessonHrefSuffix?: string;
  assessmentHrefPrefix: string;
  courseOverviewHref: string;
  finalExamHref?: string;
  currentLessonId: number;
  isMobileOpen: boolean;
  onClose: () => void;
}

function StatusIcon({
  status,
}: {
  status: LessonProgressStatus | LessonStepStatus;
}) {
  if (status === "completed") {
    return (
      <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-[#e5f5f2] text-[#0e8988]">
        <svg
          viewBox="0 0 20 20"
          fill="none"
          className="h-3.5 w-3.5"
          aria-hidden="true"
        >
          <path
            d="m4 10 4 4 8-8"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        </svg>
      </span>
    );
  }

  if (status === "in_progress") {
    return (
      <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 border-[#0e8988]">
        <span className="h-2 w-2 rounded-full bg-[#0e8988]" />
      </span>
    );
  }

  return (
    <span className="h-5 w-5 shrink-0 rounded-full border-2 border-slate-300" />
  );
}

function ContentStatusBadge({
  status,
}: {
  status: LearningContentStatus;
}) {
  const styles: Record<LearningContentStatus, string> = {
    draft: "bg-amber-50 text-amber-700",
    published: "bg-emerald-50 text-emerald-700",
    archived: "bg-slate-100 text-slate-600",
  };

  return (
    <span
      className={`shrink-0 rounded-md px-2 py-1 text-[9px] font-extrabold uppercase tracking-wide ${styles[status]}`}
    >
      {status}
    </span>
  );
}

function formatDuration(minutes: number | null): string {
  if (!minutes || minutes <= 0) {
    return "";
  }

  return `${minutes} min`;
}

export default function LearningSidebar({
  overview,
  lessonHrefPrefix,
  lessonHrefSuffix = "",
  assessmentHrefPrefix,
  courseOverviewHref,
  finalExamHref,
  currentLessonId,
  isMobileOpen,
  onClose,
}: LearningSidebarProps) {
  const isAdminPreview =
    overview.access_mode === "admin_preview";
  const isStudent = overview.access_mode === "student";
  const isTeacher = overview.access_mode === "teacher";
  const finalExam = overview.final_exam ?? null;

  const summary = overview.progress_summary;

  const percentage = Math.min(
    100,
    Math.max(0, summary.completion_percentage)
  );

  return (
    <>
      {isMobileOpen && (
        <button
          type="button"
          aria-label="Close course navigation"
          onClick={onClose}
          className="fixed inset-0 z-40 bg-[#092443]/50 backdrop-blur-sm md:hidden"
        />
      )}

      <aside
        aria-label="Course curriculum"
        className={`fixed inset-y-0 left-0 z-50 flex w-[min(86vw,340px)] flex-col border-r border-slate-200 bg-white transition-transform duration-300 md:sticky md:top-[73px] md:z-auto md:h-[calc(100vh-73px)] md:w-[310px] md:shrink-0 md:translate-x-0 ${
          isMobileOpen
            ? "translate-x-0"
            : "-translate-x-full md:translate-x-0"
        }`}
      >
        {/* Sidebar Header */}
        <div className="border-b border-slate-100 p-5">
          <div className="flex items-center justify-between gap-3">
            <div className="min-w-0">
              <span className="text-[10px] font-extrabold uppercase tracking-[0.16em] text-[#0e8988]">
                COURSE CONTENT
              </span>

              <h2 className="mt-2 line-clamp-2 text-base font-black text-[#102b4c]">
                {overview.course.title}
              </h2>

              {isAdminPreview && (
                <div className="mt-2">
                  <ContentStatusBadge
                    status={overview.course.status}
                  />
                </div>
              )}
            </div>

            <button
              type="button"
              onClick={onClose}
              aria-label="Close sidebar"
              className="rounded-xl p-2 text-slate-500 transition hover:bg-slate-100 md:hidden"
            >
              <svg
                viewBox="0 0 24 24"
                fill="none"
                className="h-5 w-5"
                stroke="currentColor"
                strokeWidth="2"
                aria-hidden="true"
              >
                <path d="m18 6-12 12M6 6l12 12" />
              </svg>
            </button>
          </div>

          {/* Student progress is hidden during administrative previews. */}
          {isStudent && (
            <div className="mt-5">
              <div className="flex items-center justify-between gap-3 text-xs">
                <span className="font-bold text-slate-600">
                  Your progress
                </span>

                <span className="font-black text-[#0e8988]">
                  {percentage}%
                </span>
              </div>

              <div
                className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"
                role="progressbar"
                aria-label="Course completion"
                aria-valuenow={percentage}
                aria-valuemin={0}
                aria-valuemax={100}
              >
                <div
                  className="h-full rounded-full bg-[#0e8988] transition-all duration-500"
                  style={{ width: `${percentage}%` }}
                />
              </div>

              <p className="mt-2 text-[11px] text-slate-500">
                {summary.completed_lessons} of{" "}
                {summary.total_lessons} lessons completed
              </p>
            </div>
          )}
        </div>

        {/* Scrollable Curriculum */}
        <div className="min-h-0 flex-1 overflow-y-auto p-4">
          {overview.modules.length === 0 ? (
            <div className="rounded-2xl bg-slate-50 p-5 text-center">
              <p className="text-sm font-bold text-slate-700">
                {isAdminPreview
                  ? "No course content yet"
                  : "No published lessons available"}
              </p>

              <p className="mt-2 text-xs leading-6 text-slate-500">
                {isAdminPreview
                  ? "No modules or lessons have been added to this course."
                  : "Your instructor has not published any lessons yet."}
              </p>
            </div>
          ) : (
            <div className="space-y-5">
              {overview.modules.map((module, moduleIndex) => {
                const completedCount = module.lessons.filter(
                  (lesson) => (overview.course.progression_mode === "sequential" ? lesson.progression?.status : lesson.progress?.status) === "completed"
                ).length;

                return (
                  <section
                    key={module.id}
                    aria-labelledby={`module-${module.id}`}
                  >
                    <div className="mb-3 flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <span className="text-[9px] font-extrabold uppercase tracking-[0.13em] text-[#0e8988]">
                          MODULE{" "}
                          {String(moduleIndex + 1).padStart(2, "0")}
                        </span>

                        <h3
                          id={`module-${module.id}`}
                          className="mt-1 text-sm font-black text-[#102b4c]"
                        >
                          {module.title}
                        </h3>
                      </div>

                      {isAdminPreview ? (
                        <ContentStatusBadge
                          status={module.status}
                        />
                      ) : isStudent && overview.progress_available ? (
                        <span className="shrink-0 rounded-lg bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-500">
                          {completedCount}/{module.lessons.length}
                        </span>
                      ) : isTeacher ? (
                        <span className="shrink-0 rounded-lg bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-500">
                          {module.lessons.length} lessons
                        </span>
                      ) : null}
                    </div>

                    <div className="space-y-1">
                      {module.lessons.map((lesson, lessonIndex) => {
                        const isActive =
                          lesson.id === currentLessonId;

                        const href = `${lessonHrefPrefix}/${lesson.id}${lessonHrefSuffix}`;
                        const isLocked = isStudent && overview.course.progression_mode === "sequential" && lesson.progression?.status === "locked";

                        return (
                          isLocked ? (
                          <div
                            key={lesson.id}
                            aria-disabled="true"
                            className="group flex items-start gap-3 rounded-xl p-3 opacity-55"
                          >
                            <span className="flex h-5 w-5 shrink-0 items-center justify-center text-slate-400" aria-label="Locked lesson">
                              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-4 w-4" aria-hidden="true"><rect x="4" y="8" width="12" height="9" rx="2" /><path d="M6.5 8V6a3.5 3.5 0 0 1 7 0v2" /></svg>
                            </span>
                            <div className="min-w-0 flex-1"><p className="text-xs font-bold leading-5 text-slate-500">{lessonIndex + 1}. {lesson.title}</p><p className="mt-1 text-[10px] text-slate-400">Complete earlier lessons to unlock</p></div>
                          </div>
                          ) : <Link
                            key={lesson.id}
                            href={href}
                            onClick={onClose}
                            aria-current={isActive ? "page" : undefined}
                            className={`group flex items-start gap-3 rounded-xl p-3 transition ${isActive ? "bg-[#e8f5f3] ring-1 ring-[#bce5df]" : "hover:bg-slate-50"}`}
                          >
                            {isAdminPreview ? (
                              <span className="w-5 shrink-0" aria-hidden="true" />
                            ) : isTeacher ? (
                              <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-[10px] font-black text-indigo-700" aria-hidden="true">L</span>
                            ) : (
                              <StatusIcon status={(overview.course.progression_mode === "sequential" ? lesson.progression?.status : lesson.progress?.status) ?? "not_started"} />
                            )}

                            <div className="min-w-0 flex-1">
                              <p
                                className={`text-xs font-bold leading-5 ${
                                  isActive
                                    ? "text-[#087d7d]"
                                    : "text-slate-700 group-hover:text-[#102b4c]"
                                }`}
                              >
                                {lessonIndex + 1}. {lesson.title}
                              </p>

                              <div className="mt-1 flex flex-wrap items-center gap-2 text-[10px] text-slate-500">
                                <span className="capitalize">
                                  {lesson.content_type}
                                </span>

                                {lesson.duration_minutes !== null && (
                                  <>
                                    <span aria-hidden="true">·</span>
                                    <span>
                                      {formatDuration(
                                        lesson.duration_minutes
                                      )}
                                    </span>
                                  </>
                                )}
                              </div>
                            </div>

                            {isAdminPreview && (
                              <ContentStatusBadge
                                status={lesson.status}
                              />
                            )}

                            {isActive && (
                              <span
                                className="mt-1 h-2 w-2 shrink-0 rounded-full bg-[#0e8988]"
                                aria-label="Current lesson"
                              />
                            )}
                          </Link>
                        );
                      })}
                      {module.assessment && !isAdminPreview && (() => {
                        const locked = module.assessment.status === "locked";
                        const label = module.assessment.status === "passed" ? "Final assessment · Passed" : module.assessment.status === "failed" ? "Final assessment · Attempts exhausted" : module.assessment.status === "in_progress" ? "Final assessment · In progress" : module.assessment.status === "locked" ? "Final assessment · Locked" : "Final assessment";
                        return locked ? (
                          <div key={`assessment-${module.id}`} aria-disabled="true" className="flex items-start gap-3 rounded-xl p-3 opacity-55">
                            <span className="flex h-5 w-5 items-center justify-center text-slate-400" aria-label="Locked assessment"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-4 w-4" aria-hidden="true"><rect x="4" y="8" width="12" height="9" rx="2"/><path d="M6.5 8V6a3.5 3.5 0 0 1 7 0v2"/></svg></span>
                            <div className="min-w-0"><p className="text-xs font-bold text-slate-500">Final assessment</p><p className="mt-1 text-[10px] text-slate-400">Complete the module lessons to unlock</p></div>
                          </div>
                        ) : (
                          <Link key={`assessment-${module.id}`} href={`${assessmentHrefPrefix}/${module.id}/assessment`} onClick={onClose} className="flex items-start gap-3 rounded-xl p-3 transition hover:bg-slate-50">
                            <StatusIcon status={module.assessment.status === "passed" ? "completed" : module.assessment.status === "in_progress" ? "in_progress" : "not_started"} />
                            <div className="min-w-0 flex-1"><p className="text-xs font-bold text-slate-700">{label}</p><p className="mt-1 text-[10px] text-slate-500">{module.assessment.title}{module.assessment.attempts_remaining !== null ? ` · ${module.assessment.attempts_remaining} attempts left` : ""}</p></div>
                          </Link>
                        );
                      })()}
                    </div>
                  </section>
                );
              })}
            </div>
          )}
        </div>

        {/* Sidebar Footer */}
        <div className="space-y-3 border-t border-slate-100 p-4">
          {isTeacher && finalExamHref && (
            <section aria-labelledby="course-final-exam-nav">
              <div className="mb-1.5">
                <span className="text-[9px] font-extrabold uppercase tracking-[0.13em] text-[#0e8988]">
                  COURSE FINAL EXAM
                </span>
              </div>
              <Link
                href={finalExamHref}
                onClick={onClose}
                className="flex items-center justify-between gap-2 rounded-xl border border-[#bce5df] bg-[#f0faf8] p-2.5 text-xs font-bold text-[#102b4c] transition hover:border-[#0e8988] hover:bg-[#e5f5f2]"
              >
                <span>Manage course final exam</span>
                <span aria-hidden="true">→</span>
              </Link>
            </section>
          )}

          {isStudent && finalExam && finalExamHref && (
            <section aria-labelledby="course-final-exam-nav">
              <div className="mb-1.5">
                <span className="text-[9px] font-extrabold uppercase tracking-[0.13em] text-[#0e8988]">
                  COURSE FINAL EXAM
                </span>
                <h3 id="course-final-exam-nav" className="mt-0.5 truncate text-xs font-black text-[#102b4c]">
                  {finalExam.title}
                </h3>
              </div>

              {finalExam.status === "locked" ? (
                <div aria-disabled="true" className="flex items-start gap-2.5 rounded-xl bg-slate-50 p-2.5 opacity-65">
                  <span className="flex h-5 w-5 shrink-0 items-center justify-center text-slate-400" aria-label="Locked final exam">
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-4 w-4" aria-hidden="true">
                      <rect x="4" y="8" width="12" height="9" rx="2" />
                      <path d="M6.5 8V6a3.5 3.5 0 0 1 7 0v2" />
                    </svg>
                  </span>
                  <div className="min-w-0">
                    <p className="text-xs font-bold text-slate-500">Final exam · Locked</p>
                    <p className="mt-0.5 line-clamp-2 text-[10px] text-slate-400">
                      {finalExam.reasons[0] ?? "Complete all modules and assessments to unlock"}
                    </p>
                  </div>
                </div>
              ) : finalExam.status === "unavailable" ? (
                <div aria-disabled="true" className="flex items-start gap-2.5 rounded-xl bg-slate-50 p-2.5 opacity-75">
                  <div className="min-w-0">
                    <p className="text-xs font-bold text-slate-500">Final exam · Unavailable</p>
                    <p className="mt-0.5 line-clamp-2 text-[10px] text-slate-400">
                      {finalExam.reasons[0] ?? "No final exam is currently available."}
                    </p>
                  </div>
                </div>
              ) : (
                <Link
                  href={finalExamHref}
                  onClick={onClose}
                  className="flex items-start gap-2.5 rounded-xl border border-[#bce5df] bg-[#f0faf8] p-2.5 transition hover:border-[#0e8988] hover:bg-[#e5f5f2]"
                >
                  <StatusIcon
                    status={
                      finalExam.status === "passed"
                        ? "completed"
                        : finalExam.status === "in_progress"
                          ? "in_progress"
                          : "not_started"
                    }
                  />
                  <div className="min-w-0 flex-1">
                    <p className="text-xs font-bold text-[#102b4c]">
                      {finalExam.status === "passed"
                        ? "Final exam · Passed"
                        : finalExam.status === "in_progress"
                          ? "Final exam · In progress"
                          : finalExam.status === "attempts_exhausted"
                            ? "Final exam · Attempts exhausted"
                            : "Take Final Exam →"}
                    </p>
                    <p className="mt-0.5 text-[10px] text-slate-500">
                      {finalExam.attempts_remaining === null
                        ? "Unlimited attempts"
                        : `${finalExam.attempts_remaining} attempts left`}
                    </p>
                  </div>
                </Link>
              )}
            </section>
          )}

          <Link
            href={courseOverviewHref}
            onClick={onClose}
            className="flex min-h-11 items-center justify-center gap-2 rounded-xl border border-slate-200 text-xs font-bold text-slate-600 transition hover:border-[#0e8988] hover:text-[#0e8988]"
          >
            <span aria-hidden="true">←</span>
            {isAdminPreview ? "Back to curriculum" : isTeacher ? "Back to workspace" : "Back to course"}
          </Link>
        </div>
      </aside>
    </>
  );
}
