import { Suspense } from "react";
import CourseFinalExamWorkspace from "@/components/admin/course-final-exam/course-final-exam-workspace";

async function TeacherCourseFinalExamContent({ params }: PageProps<"/teacher/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  const { centerSlug, courseSlug } = await params;
  return <CourseFinalExamWorkspace centerSlug={centerSlug} courseSlug={courseSlug} role="teacher" />;
}

export default function TeacherCourseFinalExamPage(props: PageProps<"/teacher/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  return <Suspense fallback={<main className="p-8 text-sm text-slate-500">Loading course final exam…</main>}>
    <TeacherCourseFinalExamContent {...props} />
  </Suspense>;
}
