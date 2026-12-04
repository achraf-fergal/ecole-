import { Suspense } from "react";
import { notFound } from "next/navigation";

import CourseFinalExamWorkspace from "@/components/admin/course-final-exam/course-final-exam-workspace";
import { getAdminCourseRoutes } from "@/lib/admin-course-routes.mjs";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string }>;
}

async function CenterAdminFinalExamRoute({ params }: PageProps) {
  const { centerSlug, courseSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !courseSlug || courseSlug.length > 150 || courseSlug.includes("/") || courseSlug.includes("..")) {
    notFound();
  }
  const routes = getAdminCourseRoutes(centerSlug, courseSlug, `/admin/centers/${encodeURIComponent(centerSlug)}/courses`);
  return <CourseFinalExamWorkspace centerSlug={centerSlug} courseSlug={courseSlug} role="admin" returnHref={routes.courseHref} />;
}

export default function CenterAdminFinalExamPage(props: PageProps) {
  return <Suspense fallback={<main className="p-8 text-sm text-slate-500">Loading course final exam…</main>}><CenterAdminFinalExamRoute {...props} /></Suspense>;
}
