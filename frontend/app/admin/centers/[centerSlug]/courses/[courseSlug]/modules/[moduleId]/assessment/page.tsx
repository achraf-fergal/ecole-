import { Suspense } from "react";
import { notFound } from "next/navigation";

import ModuleAssessmentWorkspace from "@/components/admin/module-assessment/module-assessment-workspace";
import { getAdminCourseRoutes } from "@/lib/admin-course-routes.mjs";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string; moduleId: string }>;
}

async function CenterAdminModuleAssessmentRoute({ params }: PageProps) {
  const { centerSlug, courseSlug, moduleId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !courseSlug || courseSlug.length > 150 || courseSlug.includes("/") || courseSlug.includes("..") || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) {
    notFound();
  }
  const routes = getAdminCourseRoutes(centerSlug, courseSlug, `/admin/centers/${encodeURIComponent(centerSlug)}/courses`);
  return <ModuleAssessmentWorkspace
    centerSlug={centerSlug}
    courseSlug={courseSlug}
    moduleId={Number(moduleId)}
    role="admin"
    returnHref={routes.courseHref}
  />;
}

export default function CenterAdminModuleAssessmentPage(props: PageProps) {
  return <Suspense fallback={<main className="p-8 text-sm text-slate-500">Loading module assessment…</main>}><CenterAdminModuleAssessmentRoute {...props} /></Suspense>;
}
