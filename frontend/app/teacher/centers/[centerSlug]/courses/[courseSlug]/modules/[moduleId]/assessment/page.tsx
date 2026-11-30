import { notFound } from "next/navigation";
import TeacherModuleAssessmentEditor from "@/components/admin/teacher-module-assessment-editor";

export const instant = false;

export default async function TeacherModuleAssessmentPage({ params }: { params: Promise<{ centerSlug: string; courseSlug: string; moduleId: string }> }) {
  const { centerSlug, courseSlug, moduleId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !courseSlug || courseSlug.length > 150 || courseSlug.includes("/") || courseSlug.includes("..") || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) notFound();
  return <TeacherModuleAssessmentEditor centerSlug={centerSlug} courseSlug={courseSlug} moduleId={Number(moduleId)} />;
}
