export function submissionRecoveryState(attempt) {
  if (attempt?.status === "graded") return "graded";
  if (attempt?.status === "in_progress") return "in_progress";
  return "unknown";
}
