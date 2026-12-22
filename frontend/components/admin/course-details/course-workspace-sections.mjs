/**
 * Pure section-navigation helpers for the Center Admin Course Workspace.
 */

export const COURSE_WORKSPACE_SECTIONS = [
  { id: "overview", label: "Overview" },
  { id: "curriculum", label: "Curriculum" },
  { id: "assessments", label: "Assessments" },
  { id: "final-exam", label: "Final Exam" },
  { id: "learners", label: "Learners & Progress" },
  { id: "certificates", label: "Certificates" },
  { id: "settings", label: "Settings" },
];

const VALID_SECTION_IDS = new Set(COURSE_WORKSPACE_SECTIONS.map((s) => s.id));

/**
 * @param {string | null | undefined} value
 * @returns {"overview" | "curriculum" | "assessments" | "final-exam" | "learners" | "certificates" | "settings"}
 */
export function resolveCourseWorkspaceSection(value) {
  if (typeof value === "string" && VALID_SECTION_IDS.has(value)) {
    return /** @type {any} */ (value);
  }
  return "overview";
}

/**
 * @param {"none" | "optional" | "required" | string | null | undefined} policy
 */
export function getFinalExamPolicyMeta(policy) {
  switch (policy) {
    case "required":
      return {
        key: "required",
        label: "Required for completion",
        description:
          "Students must pass the published final exam before completing the course or earning a certificate.",
      };
    case "optional":
      return {
        key: "optional",
        label: "Optional final exam",
        description:
          "Students can complete the course from curriculum & module assessments without taking the final exam.",
      };
    default:
      return {
        key: "none",
        label: "No final exam",
        description:
          "Course completion depends only on published curriculum steps and module assessments.",
      };
  }
}
