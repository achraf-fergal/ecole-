import { Suspense } from "react";
import CourseFinalExamWorkspace from "@/components/admin/course-final-exam/course-final-exam-workspace";

export default async function TeacherCourseFinalExamPage({ params }: PageProps<"/teacher/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  const { centerSlug, courseSlug } = await params;
  return <Suspense fallback={<main className="p-8 text-sm text-slate-500">Loading course final exam…</main>}>
    <CourseFinalExamWorkspace centerSlug={centerSlug} courseSlug={courseSlug} role="teacher" />
  </Suspense>;
}
