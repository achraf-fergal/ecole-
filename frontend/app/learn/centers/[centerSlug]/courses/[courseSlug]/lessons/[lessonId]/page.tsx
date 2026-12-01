import { notFound } from "next/navigation";
import LearningPageClient from "@/components/learning/learning-page-client";

export default async function StudentLearningLessonPage({ params }: { params: Promise<{ centerSlug: string; courseSlug: string; lessonId: string }> }) {
  const { centerSlug, courseSlug, lessonId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug) || !/^[1-9]\d*$/.test(lessonId) || !Number.isSafeInteger(Number(lessonId))) notFound();
  return <LearningPageClient accessMode="student" centerSlug={centerSlug} courseSlug={courseSlug} lessonId={Number(lessonId)} />;
}
