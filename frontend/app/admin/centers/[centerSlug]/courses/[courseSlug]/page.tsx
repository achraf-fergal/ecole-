import { Suspense } from "react";

import CourseDetailsClient from "@/components/admin/course-details/course-details-client";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string }>;
}

async function CenterAdminCourseDetailsRoute({ params }: PageProps) {
  const { centerSlug, courseSlug } = await params;
  return (
    <CourseDetailsClient
      centerSlug={centerSlug}
      courseSlug={courseSlug}
      courseListHref={`/admin/centers/${encodeURIComponent(centerSlug)}/courses`}
    />
  );
}

export default function CenterAdminCourseDetailsPage(props: PageProps) {
  return <Suspense fallback={<div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-bold text-slate-500">Loading course workspace…</div>}><CenterAdminCourseDetailsRoute {...props} /></Suspense>;
}
