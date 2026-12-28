import { authFetch } from "@/lib/auth";

export type AdminTimetableEvent = {
  id: string;
  course_id: number;
  course_title: string;
  cohort_id: number;
  cohort_name: string;
  cohort_code: string | null;

  schedule_version_id: number;
  schedule_slot_id: number;

  date: string;
  day_of_week: number;

  start_time: string;
  end_time: string;
  starts_at: string;
  ends_at: string;

  location: string | null;
  delivery_mode: "in_person" | "online";

  timezone: string;

  teachers: Array<{
    id: number;
    name: string | null;
    role: string;
  }>;

  teacher_user_ids: number[];
};

export type AdminTimetableData = {
  center: { id: number; name: string; slug: string; timezone: string };
  week_start: string;
  week_end: string;
  events: AdminTimetableEvent[];
  filters: {
    courses: Array<{ id: number; title: string }>;
    cohorts: Array<{ id: number; course_id: number; name: string; code: string | null }>;
    teachers: Array<{ id: number; name: string }>;
  };
};

export async function getAdminTimetable(
  centerSlug: string,
  filters: { weekDate: string; courseId?: number; cohortId?: number; teacherId?: number },
): Promise<AdminTimetableData> {
  const query = new URLSearchParams({ week_date: filters.weekDate });
  if (filters.courseId) query.set("course_id", String(filters.courseId));
  if (filters.cohortId) query.set("cohort_id", String(filters.cohortId));
  if (filters.teacherId) query.set("teacher_id", String(filters.teacherId));
  const response = await authFetch(`/api/centers/${encodeURIComponent(centerSlug)}/admin/timetable?${query}`);
  if (!response.ok) {
    const body = await response.json().catch(() => null) as { message?: string } | null;
    throw new Error(body?.message || `Unable to load timetable (${response.status}).`);
  }
  const body = await response.json() as { data: AdminTimetableData };
  return body.data;
}
