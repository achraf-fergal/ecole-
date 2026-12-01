import { notFound } from "next/navigation";
import LearningCourseOverviewClient from "@/components/learning/learning-course-overview-client";

export default async function TeacherCourseWorkspacePage({ params }: { params: Promise<{ centerSlug: string; courseSlug: string }> }) {
  const { centerSlug, courseSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug)) notFound();
  return <LearningCourseOverviewClient centerSlug={centerSlug} courseSlug={courseSlug} accessMode="teacher" />;
}
