import { notFound } from "next/navigation";
import { Suspense } from "react";
import WeeklyTimetableClient from "@/components/learning/weekly-timetable-client";

type PageProps = { params: Promise<{ centerSlug: string }> };

async function TeacherSchedule({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();

  return <WeeklyTimetableClient centerSlug={centerSlug} />;
}

export default function TeacherSchedulePage(props: PageProps) {
  return <Suspense fallback={<main className="flex min-h-screen items-center justify-center bg-slate-50"><p className="text-sm font-bold text-slate-500">Loading schedule…</p></main>}><TeacherSchedule {...props} /></Suspense>;
}
