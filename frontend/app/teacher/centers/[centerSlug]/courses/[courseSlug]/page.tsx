import { notFound } from "next/navigation";
import { Suspense } from "react";
import LearningCourseOverviewClient from "@/components/learning/learning-course-overview-client";

type PageProps = {
  params: Promise<{ centerSlug: string; courseSlug: string }>;
};

async function TeacherCourseWorkspace({ params }: PageProps) {
  const { centerSlug, courseSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug)) notFound();
  return <LearningCourseOverviewClient centerSlug={centerSlug} courseSlug={courseSlug} accessMode="teacher" />;
}

export default function TeacherCourseWorkspacePage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="flex min-h-screen items-center justify-center bg-slate-50">
          <p className="text-sm font-bold text-slate-500">Loading course workspace...</p>
        </main>
      }
    >
      <TeacherCourseWorkspace {...props} />
    </Suspense>
  );
}
