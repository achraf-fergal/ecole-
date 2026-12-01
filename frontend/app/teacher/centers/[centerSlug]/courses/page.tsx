import { notFound } from "next/navigation";
import TeacherCoursesClient from "@/components/learning/teacher-courses-client";

export default async function TeacherCoursesPage({ params }: { params: Promise<{ centerSlug: string }> }) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <TeacherCoursesClient centerSlug={centerSlug} />;
}
