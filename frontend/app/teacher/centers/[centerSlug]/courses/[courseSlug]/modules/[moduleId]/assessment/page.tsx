import { notFound } from "next/navigation";
import ModuleAssessmentWorkspace from "@/components/admin/module-assessment/module-assessment-workspace";

export const instant = false;

export default async function TeacherModuleAssessmentPage({ params }: { params: Promise<{ centerSlug: string; courseSlug: string; moduleId: string }> }) {
  const { centerSlug, courseSlug, moduleId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !courseSlug || courseSlug.length > 150 || courseSlug.includes("/") || courseSlug.includes("..") || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) notFound();
  return <ModuleAssessmentWorkspace centerSlug={centerSlug} courseSlug={courseSlug} moduleId={Number(moduleId)} role="teacher" />;
}
