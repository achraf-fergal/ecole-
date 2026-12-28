import type { Metadata } from "next";
import WeeklyTimetableClient from "@/components/learning/weekly-timetable-client";

export const metadata: Metadata = { title: "Weekly Schedule", robots: { index: false, follow: false } };

export default function StudentSchedulePage() {
  return <WeeklyTimetableClient />;
}
