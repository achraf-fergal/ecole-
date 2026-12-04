import { Suspense } from "react";
import { notFound } from "next/navigation";

import AdminLessonPageClient from "@/components/admin/lesson-editor/admin-lesson-page-client";
import { getAdminCourseRoutes } from "@/lib/admin-course-routes.mjs";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string; lessonId: string }>;
  searchParams?: Promise<{ locale?: string }>;
}

function isValidSegment(value: string): boolean {
  return value.length > 0 && value.length <= 150 && !/[\\/\0]/.test(value) && !value.includes("..");
}

async function CenterAdminLessonPreviewRoute({ params, searchParams }: PageProps) {
  const [{ centerSlug, courseSlug, lessonId }, query] = await Promise.all([
    params,
    searchParams ?? Promise.resolve<{ locale?: string }>({}),
  ]);
  if (!isValidSegment(centerSlug) || !isValidSegment(courseSlug) || !/^[1-9]\d*$/.test(lessonId) || !Number.isSafeInteger(Number(lessonId))) {
    notFound();
  }

  const courseListHref = `/admin/centers/${encodeURIComponent(centerSlug)}/courses`;
  const routes = getAdminCourseRoutes(centerSlug, courseSlug, courseListHref);
  const locale = query.locale === "fr" ? "fr" : "en";

  return <AdminLessonPageClient
    key={`preview-${lessonId}`}
    centerSlug={centerSlug}
    courseSlug={courseSlug}
    lessonId={Number(lessonId)}
    adminPreviewBasePath={routes.courseHref}
    adminPreviewReturnHref={routes.courseHrefWithLocale(locale)}
    initialTab="preview"
    locale={locale}
  />;
}

export default function CenterAdminLessonPreviewPage(props: PageProps) {
  return <Suspense fallback={<main className="flex min-h-screen items-center justify-center bg-slate-50 p-6"><p className="text-sm font-bold text-slate-500">Loading lesson preview…</p></main>}><CenterAdminLessonPreviewRoute {...props} /></Suspense>;
}
