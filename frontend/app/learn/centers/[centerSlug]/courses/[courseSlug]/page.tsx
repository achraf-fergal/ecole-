import { Suspense } from "react";
import { notFound } from "next/navigation";
import LearningCourseOverviewClient from "@/components/learning/learning-course-overview-client";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string }>;
}

async function StudentCourseLearningRoute({ params }: PageProps) {
  const { centerSlug, courseSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug)) notFound();
  return <LearningCourseOverviewClient centerSlug={centerSlug} courseSlug={courseSlug} accessMode="student" />;
}

export default function StudentCourseLearningPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="mx-auto max-w-6xl p-6">
          <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading course…</div>
        </main>
      }
    >
      <StudentCourseLearningRoute {...props} />
    </Suspense>
  );
}
