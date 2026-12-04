import { notFound } from "next/navigation";
import { Suspense } from "react";
import TeacherCoursesClient from "@/components/learning/teacher-courses-client";

type PageProps = {
  params: Promise<{ centerSlug: string }>;
};

async function TeacherCourses({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <TeacherCoursesClient centerSlug={centerSlug} />;
}

export default function TeacherCoursesPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="flex min-h-screen items-center justify-center bg-slate-50">
          <p className="text-sm font-bold text-slate-500">Loading courses...</p>
        </main>
      }
    >
      <TeacherCourses {...props} />
    </Suspense>
  );
}
