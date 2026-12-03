export function resolveFinalExamCardState({
  overviewFinalExam = null,
  detailedFinalExam = null,
  loading = false,
  statusError = "",
}) {
  if (!loading && !statusError && !detailedFinalExam && !overviewFinalExam) {
    return null;
  }

  const summary = detailedFinalExam ?? overviewFinalExam ?? null;
  const status = summary?.status ?? "unavailable";
  const reasons = summary?.reasons ?? [];

  let unavailableReason = reasons[0] ?? "No final exam is currently available.";
  if (!reasons[0] && detailedFinalExam) {
    if (!detailedFinalExam.availability?.published) {
      unavailableReason = "The course final exam is not published yet.";
    } else if (!detailedFinalExam.availability?.enabled) {
      unavailableReason = "The course final exam is currently disabled by an administrator.";
    } else {
      unavailableReason = "No final exam is configured for this course.";
    }
  }

  let primaryAction = null;
  if (!statusError && summary) {
    if (status === "available") primaryAction = "start";
    else if (status === "in_progress") primaryAction = "resume";
    else if (status === "passed" && detailedFinalExam?.certificate?.status === "issued") primaryAction = "certificate";
  }

  return {
    title: detailedFinalExam?.exam?.title ?? overviewFinalExam?.title ?? "Final Exam",
    status,
    reasons,
    unavailableReason,
    primaryAction,
    showRetry: Boolean(statusError),
    attemptsRemaining: summary?.attempts_remaining ?? null,
  };
}

export function resolveSidebarFinalExamState(finalExam) {
  if (!finalExam) return null;
  if (finalExam.status === "locked") {
    return {
      interactive: false,
      label: "Final exam · Locked",
      subtitle: finalExam.reasons?.[0] ?? "Complete all modules and assessments to unlock",
    };
  }
  if (finalExam.status === "unavailable") {
    return {
      interactive: false,
      label: "Final exam · Unavailable",
      subtitle: finalExam.reasons?.[0] ?? "No final exam is currently available.",
    };
  }

  return {
    interactive: true,
    label:
      finalExam.status === "passed"
        ? "Final exam · Passed"
        : finalExam.status === "in_progress"
          ? "Final exam · In progress"
          : finalExam.status === "attempts_exhausted"
            ? "Final exam · Attempts exhausted"
            : "Take Final Exam →",
    subtitle:
      finalExam.attempts_remaining === null
        ? "Unlimited attempts"
        : `${finalExam.attempts_remaining} attempts left`,
  };
}

export function resolveManualStepCompletionEvent(assetType, videoProvider = null) {
  if (assetType === "video") {
    // Supported automatic-tracking providers must never be completed via a manual button.
    return videoProvider === "google_drive" ? "video_self_attested" : null;
  }
  if (assetType === "image") return "image_viewed";
  if (assetType === "external_link") return "resource_opened";
  return null;
}

export const TEXT_STEP_INTERSECTION_POLICY = {
  thresholds: [0, 0.75, 1],
  minRatio: 0.75,
  dwellMs: 900,
};
