import { authFetch } from "@/lib/auth";

export type DashboardPeriodKey = "7d" | "30d" | "90d";

export interface CenterAdminDashboardResponse {
  center: {
    id: number;
    name: string;
    slug: string;
    logo_url: string | null;
    status: string;
  };
  reporting_period: {
    key: DashboardPeriodKey;
    label: string;
    starts_at: string;
    ends_at: string;
    inactive_student_days: number;
  };
  kpis: {
    new_leads_follow_up: number;
    active_students: number;
    active_enrollments: number;
    active_enrolled_students: number;
    published_courses: number;
    certificates_issued_period: number;
    certificates_total_valid?: number;
  };
  needs_attention: {
    leads_due_count: number;
    draft_courses_count: number;
    inactive_students_count: number;
  };
  learning_overview: Array<{
    id: number;
    title: string;
    slug: string;
    active_enrollments_count: number;
    total_lessons_count: number;
    completed_lessons_count: number;
    possible_lessons_count: number;
    lesson_completion_rate: number;
    total_required_steps: number;
    completed_required_steps: number;
    possible_required_steps: number;
    required_step_completion_rate: number;
    completion_rate: number;
    valid_certificates_count: number;
  }>;
  learning_overview_meta: {
    total_courses: number;
    shown_courses: number;
    has_more: boolean;
  };
  recent_activity: Array<{
    id: string;
    type: string;
    title: string;
    subtitle: string;
    timestamp: string | null;
    href: string | null;
  }>;
}

export async function apiGetCenterAdminDashboard(
  centerSlug: string,
  period: DashboardPeriodKey = "30d"
): Promise<CenterAdminDashboardResponse> {
  const params = new URLSearchParams({ period });
  const res = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/dashboard?${params.toString()}`,
    {
      method: "GET",
      headers: { Accept: "application/json" },
    }
  );

  const payload = await res.json().catch(() => null);
  if (!res.ok) {
    throw new Error(
      payload?.message || `Failed to load dashboard (${res.status})`
    );
  }

  return payload as CenterAdminDashboardResponse;
}
