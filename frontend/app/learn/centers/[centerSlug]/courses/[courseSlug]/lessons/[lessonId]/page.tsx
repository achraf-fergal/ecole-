import { Suspense } from "react";
import { notFound } from "next/navigation";
import LearningPageClient from "@/components/learning/learning-page-client";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string; lessonId: string }>;
}

async function StudentLearningLessonRoute({ params }: PageProps) {
  const { centerSlug, courseSlug, lessonId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug) || !/^[1-9]\d*$/.test(lessonId) || !Number.isSafeInteger(Number(lessonId))) notFound();
  return <LearningPageClient accessMode="student" centerSlug={centerSlug} courseSlug={courseSlug} lessonId={Number(lessonId)} />;
}

export default function StudentLearningLessonPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="mx-auto max-w-6xl p-6">
          <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading lesson…</div>
        </main>
      }
    >
      <StudentLearningLessonRoute {...props} />
    </Suspense>
  );
}
