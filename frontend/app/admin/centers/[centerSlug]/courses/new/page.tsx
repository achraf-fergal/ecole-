import { Suspense } from "react";

import CourseCreateClient from "@/components/admin/course-management/course-create-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function NewCenterAdminCourseRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  return <CourseCreateClient centerSlug={centerSlug} />;
}

export default function NewCenterAdminCoursePage(props: PageProps) {
  return <Suspense fallback={<div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">Loading course options…</div>}><NewCenterAdminCourseRoute {...props} /></Suspense>;
}
