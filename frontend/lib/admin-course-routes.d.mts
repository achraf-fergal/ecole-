export interface AdminCourseChildRoutes {
  courseHref: string;
  courseHrefWithLocale(locale?: string): string;
  lessonEditorHref(lessonId: number, locale?: string): string;
  lessonPreviewHref(lessonId: number, locale?: string): string;
  moduleAssessmentHref(moduleId: number, locale?: string): string;
  finalExamHref(locale?: string): string;
}

export interface AdminCourseRoutes extends AdminCourseChildRoutes {
  collectionHref: string;
}

export function getAdminCourseRoutes(
  centerSlug: string,
  courseSlug: string,
  courseListHref?: string
): AdminCourseRoutes;

export function getAdminCourseChildRoutes(courseHref: string): AdminCourseChildRoutes;
