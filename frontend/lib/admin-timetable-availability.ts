import { authFetch } from "@/lib/auth";

export type AvailabilityPeriod = {
  start: string;
  end: string;
};

export type WeeklyAvailability = Record<string, AvailabilityPeriod[]>;

export type CenterTimetableAvailability = {
  version: 1;
  revision: number;
  timezone: string;
  days: WeeklyAvailability;
  configured: boolean;
};

export type AvailabilityConflict = {
  cohort_id: number;
  cohort_name: string;
  schedule_version_id: number;
  schedule_version_number: number;
  schedule_slot_id: number;
  day_of_week: number;
  start_time: string;
  end_time: string;
  reason: "outside_new_availability" | string;
};

type AvailabilityResponse = {
  data: CenterTimetableAvailability;
};

type AvailabilityErrorResponse = {
  message?: string;
  error_code?: string;
  conflicts?: AvailabilityConflict[];
  current_revision?: number;
};

export class CenterTimetableAvailabilityError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly errorCode?: string,
    readonly conflicts: AvailabilityConflict[] = [],
    readonly currentRevision?: number,
  ) {
    super(message);
    this.name = "CenterTimetableAvailabilityError";
  }
}

async function readError(response: Response): Promise<CenterTimetableAvailabilityError> {
  const body = await response.json().catch(() => null) as AvailabilityErrorResponse | null;

  return new CenterTimetableAvailabilityError(
    body?.message || `Could not save center hours (HTTP ${response.status}).`,
    response.status,
    body?.error_code,
    Array.isArray(body?.conflicts) ? body.conflicts : [],
    typeof body?.current_revision === "number" ? body.current_revision : undefined,
  );
}

export async function getCenterTimetableAvailability(
  centerSlug: string,
): Promise<CenterTimetableAvailability> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/timetable/availability`,
    { method: "GET", cache: "no-store" },
  );

  if (!response.ok) {
    throw await readError(response);
  }

  const body = await response.json() as AvailabilityResponse;
  return body.data;
}

export async function saveCenterTimetableAvailability(
  centerSlug: string,
  payload: {
    version: 1;
    revision: number;
    days: WeeklyAvailability;
  },
): Promise<CenterTimetableAvailability> {
  const response = await authFetch(
    `/api/centers/${encodeURIComponent(centerSlug)}/admin/timetable/availability`,
    {
      method: "PUT",
      body: JSON.stringify(payload),
    },
  );

  if (!response.ok) {
    throw await readError(response);
  }

  const body = await response.json() as AvailabilityResponse;
  return body.data;
}
