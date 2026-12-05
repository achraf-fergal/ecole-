export type CourseWorkspaceSectionId =
  | "overview"
  | "curriculum"
  | "assessments"
  | "final-exam"
  | "learners"
  | "certificates"
  | "settings";

export const COURSE_WORKSPACE_SECTIONS: Array<{
  id: CourseWorkspaceSectionId;
  label: string;
}>;

export function resolveCourseWorkspaceSection(
  value: string | null | undefined
): CourseWorkspaceSectionId;

export function getFinalExamPolicyMeta(
  policy: "none" | "optional" | "required" | string | null | undefined
): {
  key: "none" | "optional" | "required";
  label: string;
  description: string;
};
