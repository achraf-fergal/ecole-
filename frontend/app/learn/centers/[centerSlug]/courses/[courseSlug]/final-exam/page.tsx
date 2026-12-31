import { notFound } from "next/navigation";
import { Suspense } from "react";
import CourseFinalExamClient from "@/components/learning/course-final-exam-client";

async function CourseFinalExamContent({ params, searchParams }: PageProps<"/learn/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  const { centerSlug, courseSlug } = await params;
  const search = await searchParams;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug)) notFound();
  return <CourseFinalExamClient centerSlug={centerSlug} courseSlug={courseSlug} locale={search?.locale === "fr" ? "fr" : "en"} />;
}

export default function CourseFinalExamPage(props: PageProps<"/learn/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  return <Suspense fallback={<main className="p-8 text-sm text-slate-500">Loading course final exam…</main>}>
    <CourseFinalExamContent {...props} />
  </Suspense>;
}
