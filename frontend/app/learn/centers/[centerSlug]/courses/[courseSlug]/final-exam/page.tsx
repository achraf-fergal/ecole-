import { notFound } from "next/navigation";
import CourseFinalExamClient from "@/components/learning/course-final-exam-client";

export default async function CourseFinalExamPage({ params, searchParams }: PageProps<"/learn/centers/[centerSlug]/courses/[courseSlug]/final-exam">) {
  const { centerSlug, courseSlug } = await params;
  const search = await searchParams;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug)) notFound();
  return <CourseFinalExamClient centerSlug={centerSlug} courseSlug={courseSlug} locale={search?.locale === "fr" ? "fr" : "en"} />;
}
