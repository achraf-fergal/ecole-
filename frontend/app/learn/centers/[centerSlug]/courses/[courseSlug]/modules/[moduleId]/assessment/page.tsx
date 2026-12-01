import { notFound } from "next/navigation";
import ModuleAssessmentPageClient from "@/components/learning/module-assessment-page-client";

export default async function StudentModuleAssessmentPage({ params }: { params: Promise<{ centerSlug: string; courseSlug: string; moduleId: string }> }) {
  const { centerSlug, courseSlug, moduleId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug) || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) notFound();
  return <ModuleAssessmentPageClient centerSlug={centerSlug} courseSlug={courseSlug} moduleId={Number(moduleId)} />;
}
