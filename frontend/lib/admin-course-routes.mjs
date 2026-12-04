function withLocale(path, locale) {
  return locale ? `${path}?locale=${encodeURIComponent(locale)}` : path;
}

export function getAdminCourseRoutes(centerSlug, courseSlug, courseListHref) {
  const collectionHref = (courseListHref ??
    `/admin/learning/centers/${encodeURIComponent(centerSlug)}/courses`).replace(/\/+$/, "");
  const courseHref = `${collectionHref}/${encodeURIComponent(courseSlug)}`;

  return {
    collectionHref,
    courseHref,
    ...getAdminCourseChildRoutes(courseHref),
  };
}

export function getAdminCourseChildRoutes(courseHref) {
  return {
    courseHref,
    courseHrefWithLocale: (locale) => withLocale(courseHref, locale),
    lessonEditorHref: (lessonId, locale) =>
      withLocale(`${courseHref}/lessons/${lessonId}`, locale),
    lessonPreviewHref: (lessonId, locale) =>
      withLocale(`${courseHref}/lessons/${lessonId}/preview`, locale),
    moduleAssessmentHref: (moduleId, locale) =>
      withLocale(`${courseHref}/modules/${moduleId}/assessment`, locale),
    finalExamHref: (locale) => withLocale(`${courseHref}/final-exam`, locale),
  };
}
