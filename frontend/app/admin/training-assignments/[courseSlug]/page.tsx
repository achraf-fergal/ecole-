import TrainingCourseAssignmentsPage from "@/components/admin/training-course-assignments-page";

export const instant = false;

export default async function Page({ params }: { params: Promise<{ courseSlug: string }> }) {
  const { courseSlug } = await params;
  return <TrainingCourseAssignmentsPage courseSlug={courseSlug} />;
}
