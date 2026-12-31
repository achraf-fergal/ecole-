import { notFound } from "next/navigation";
import { Suspense } from "react";
import LearningPageClient from "@/components/learning/learning-page-client";

type PageProps = {
  params: Promise<{ centerSlug: string; courseSlug: string; lessonId: string }>;
};

async function TeacherLearningLesson({ params }: PageProps) {
  const { centerSlug, courseSlug, lessonId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug) || !/^[1-9]\d*$/.test(lessonId) || !Number.isSafeInteger(Number(lessonId))) notFound();
  return <LearningPageClient accessMode="teacher" centerSlug={centerSlug} courseSlug={courseSlug} lessonId={Number(lessonId)} />;
}

export default function TeacherLearningLessonPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="flex min-h-screen items-center justify-center bg-slate-50">
          <p className="text-sm font-bold text-slate-500">Loading lesson...</p>
        </main>
      }
    >
      <TeacherLearningLesson {...props} />
    </Suspense>
  );
}
