/**
 * Select only a graded result belonging to the currently published
 * Course Final Exam revision.
 *
 * An old local Attempt must never override the current revision result.
 */
export function selectCurrentRevisionResult({
  localAttempt,
  history,
  publishedRevisionId,
  published,
}) {
  if (!published || publishedRevisionId === null) {
    return null;
  }

  const localMatchesCurrentRevision =
    localAttempt?.status === "graded" &&
    localAttempt.course_final_exam_revision_id === publishedRevisionId;

  if (localMatchesCurrentRevision) {
    return localAttempt;
  }

  return history.find(
    (item) =>
      item.status === "graded" &&
      item.course_final_exam_revision_id === publishedRevisionId
  ) ?? null;
}

/**
 * Explains why an already-started Attempt belongs to a different
 * revision or why new attempts are currently unavailable.
 */
export function activeAttemptRevisionNotice({
  activeAttempt,
  availability,
  publishedRevisionId,
}) {
  if (!activeAttempt) {
    return null;
  }

  if (!availability.published || !availability.enabled) {
    return "unavailable";
  }

  if (
    publishedRevisionId !== null &&
    activeAttempt.course_final_exam_revision_id !== publishedRevisionId
  ) {
    return "newer_revision";
  }

  return null;
}
