import { Suspense } from "react";

import CourseListClient from "@/components/admin/course-management/course-list-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function CenterAdminCoursesRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  return <CourseListClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterAdminCoursesPage(props: PageProps) {
  return <Suspense fallback={<div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">Loading courses…</div>}><CenterAdminCoursesRoute {...props} /></Suspense>;
}
