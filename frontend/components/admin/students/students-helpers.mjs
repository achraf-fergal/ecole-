export function requiresFinancialAuthorization(pricingMode) {
  return pricingMode !== "free";
}

export function getPricingModeLabel(pricingMode, price = null, currency = "MAD") {
  if (pricingMode === "free") return "Free";
  if (pricingMode === "fixed") return price !== null ? `Fixed · ${price} ${currency || "MAD"}` : "Fixed price";
  if (pricingMode === "from") return price !== null ? `From ${price} ${currency || "MAD"}` : "Starting from";
  return "Upon request";
}

export const HANDOFF_STATE_META = {
  active_enrollment: {
    label: "Active enrollment",
    badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200",
  },
  pending_financial_confirmation: {
    label: "Pending financial confirmation",
    badgeClass: "bg-amber-50 text-amber-800 border-amber-200",
  },
  ready_to_enroll: {
    label: "Ready to enroll (Free)",
    badgeClass: "bg-sky-50 text-sky-800 border-sky-200",
  },
  course_unpublished: {
    label: "Course unpublished",
    badgeClass: "bg-slate-100 text-slate-600 border-slate-200",
  },
  no_course_requested: {
    label: "Identity created · No course requested",
    badgeClass: "bg-slate-100 text-slate-600 border-slate-200",
  },
};

export function getHandoffStateMeta(state) {
  return (
    HANDOFF_STATE_META[state] ?? {
      label: String(state || "Unknown"),
      badgeClass: "bg-slate-100 text-slate-700 border-slate-200",
    }
  );
}

export function getCohortRemainingSeats(cohort) {
  const capacity = Number(cohort?.capacity ?? 0);
  const active = Number(cohort?.active_enrollment_count ?? 0);
  return Math.max(0, capacity - active);
}

export function isCohortSelectable(cohort) {
  if (!cohort) return false;
  const openStatus = cohort.status === "open" || cohort.status === "in_progress";
  return openStatus && getCohortRemainingSeats(cohort) > 0;
}

export function getCohortAvailabilityState(cohorts = []) {
  if (!Array.isArray(cohorts) || cohorts.length === 0) {
    return {
      status: "no_cohorts",
      hasEligible: false,
      message: "No class groups have been created for this course yet.",
      actionLabel: "Create a class group",
    };
  }

  const openOrActive = cohorts.filter(
    (c) => c.status === "open" || c.status === "in_progress"
  );
  if (openOrActive.length === 0) {
    return {
      status: "all_closed",
      hasEligible: false,
      message:
        "No class groups are open for enrollment (existing groups are draft, completed, or cancelled).",
      actionLabel: "Open a class group",
    };
  }

  const selectable = openOrActive.filter((c) => getCohortRemainingSeats(c) > 0);
  if (selectable.length === 0) {
    return {
      status: "all_full",
      hasEligible: false,
      message: "All open class groups have reached their seat capacity.",
      actionLabel: "Manage class groups",
    };
  }

  return {
    status: "available",
    hasEligible: true,
    message: "",
    actionLabel: "",
  };
}

const DEFAULT_CENTER_TIME_ZONE = "Africa/Casablanca";

export function resolveCenterTimeZone(timeZone) {
  if (typeof timeZone !== "string" || !timeZone.trim()) {
    return DEFAULT_CENTER_TIME_ZONE;
  }
  try {
    new Intl.DateTimeFormat("en-CA", { timeZone: timeZone.trim() }).format(new Date());
    return timeZone.trim();
  } catch {
    return DEFAULT_CENTER_TIME_ZONE;
  }
}

function getDateTimeParts(date, timeZone) {
  const formatter = new Intl.DateTimeFormat("en-CA", {
    timeZone: resolveCenterTimeZone(timeZone),
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  });
  return Object.fromEntries(
    formatter.formatToParts(date).map(({ type, value }) => [type, value])
  );
}

export function toCenterDateTimeLocal(value, timeZone = DEFAULT_CENTER_TIME_ZONE) {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";

  const parts = getDateTimeParts(date, timeZone);
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export function fromCenterDateTimeLocal(value, timeZone = DEFAULT_CENTER_TIME_ZONE) {
  if (typeof value !== "string") return null;
  const trimmed = value.trim();
  if (!trimmed) return null;

  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(trimmed);
  if (!match) return null;

  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const hour = Number(match[4]);
  const minute = Number(match[5]);

  if (month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59) {
    return null;
  }

  const desiredUtc = Date.UTC(year, month - 1, day, hour, minute);
  const check = new Date(desiredUtc);
  if (
    check.getUTCFullYear() !== year ||
    check.getUTCMonth() !== month - 1 ||
    check.getUTCDate() !== day ||
    check.getUTCHours() !== hour ||
    check.getUTCMinutes() !== minute
  ) {
    return null;
  }

  const tz = resolveCenterTimeZone(timeZone);
  let timestamp = desiredUtc;

  for (let attempt = 0; attempt < 4; attempt += 1) {
    const parts = getDateTimeParts(new Date(timestamp), tz);
    const representedUtc = Date.UTC(
      Number(parts.year),
      Number(parts.month) - 1,
      Number(parts.day),
      Number(parts.hour),
      Number(parts.minute)
    );
    const adjustment = desiredUtc - representedUtc;
    timestamp += adjustment;
    if (adjustment === 0) break;
  }

  const finalParts = getDateTimeParts(new Date(timestamp), tz);
  if (
    Number(finalParts.year) !== year ||
    Number(finalParts.month) !== month ||
    Number(finalParts.day) !== day ||
    Number(finalParts.hour) !== hour ||
    Number(finalParts.minute) !== minute
  ) {
    return null;
  }

  return new Date(timestamp).toISOString();
}

export function formatCenterDateTime(value, timeZone = DEFAULT_CENTER_TIME_ZONE) {
  if (!value) return "Not set";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "Not set";
  return new Intl.DateTimeFormat(undefined, {
    timeZone: resolveCenterTimeZone(timeZone),
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date);
}

const STUDENT_STATUS_META = {
  active: {
    label: "Active",
    badgeClass: "border-emerald-200 bg-emerald-50 text-emerald-800",
  },
  suspended: {
    label: "Suspended",
    badgeClass: "border-rose-200 bg-rose-50 text-rose-800",
  },
  archived: {
    label: "Archived",
    badgeClass: "border-slate-200 bg-slate-100 text-slate-600",
  },
};

export function getStudentStatusMeta(status) {
  return (
    STUDENT_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "border-slate-200 bg-slate-100 text-slate-700",
    }
  );
}

const ENROLLMENT_STATUS_META = {
  active: {
    label: "Active",
    badgeClass: "border-emerald-200 bg-emerald-50 text-emerald-800",
  },
  suspended: {
    label: "Suspended",
    badgeClass: "border-amber-200 bg-amber-50 text-amber-800",
  },
  completed: {
    label: "Completed",
    badgeClass: "border-sky-200 bg-sky-50 text-sky-800",
  },
  cancelled: {
    label: "Cancelled",
    badgeClass: "border-rose-200 bg-rose-50 text-rose-800",
  },
};

export function getEnrollmentStatusMeta(status) {
  return (
    ENROLLMENT_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "border-slate-200 bg-slate-100 text-slate-700",
    }
  );
}

export function summarizeStudentRecord(student) {
  const enrollments = Array.isArray(student?.enrollments) ? student.enrollments : [];
  const requestedCourses = Array.isArray(student?.requested_courses)
    ? student.requested_courses
    : [];

  const activeEnrollmentsCount = enrollments.filter((e) => e.status === "active").length;
  const activeLearningCount = enrollments.filter((e) => Boolean(e.learning_access_active)).length;
  const pendingHandoffsCount = requestedCourses.filter(
    (req) =>
      req.handoff_state === "pending_financial_confirmation" ||
      req.handoff_state === "ready_to_enroll"
  ).length;

  return {
    totalEnrollmentsCount: enrollments.length,
    activeEnrollmentsCount,
    activeLearningCount,
    requestedCoursesCount: requestedCourses.length,
    pendingHandoffsCount,
  };
}

export function buildStudentHistoryEvents(student) {
  if (!student) return [];
  const events = [];

  if (student.created_at) {
    events.push({
      id: `profile-${student.id}`,
      type: "profile_created",
      title: "Student profile created",
      detail: `Student ID ${student.student_code || student.id} registered in center directory.`,
      timestamp: student.created_at,
    });
  }

  const requestedCourses = Array.isArray(student.requested_courses)
    ? student.requested_courses
    : [];
  for (const req of requestedCourses) {
    if (req.converted_at) {
      events.push({
        id: `lead-${req.lead_id}`,
        type: "lead_converted",
        title: "Admissions lead converted",
        detail: req.course
          ? `Converted from lead #${req.lead_id} for ${req.course.title}.`
          : `Converted from general inquiry lead #${req.lead_id}.`,
        timestamp: req.converted_at,
        leadId: req.lead_id,
      });
    }
  }

  const enrollments = Array.isArray(student.enrollments) ? student.enrollments : [];
  for (const enr of enrollments) {
    const courseTitle = enr.course?.title ?? "Course";
    const cohortSuffix = enr.cohort ? ` · Group: ${enr.cohort.name}` : "";

    if (enr.start_at) {
      events.push({
        id: `enroll-start-${enr.id}`,
        type: "enrollment_started",
        title: `Enrolled in ${courseTitle}`,
        detail: `Status: ${enr.status}${cohortSuffix}`,
        timestamp: enr.start_at,
      });
    }

    if (enr.financial_confirmed_at) {
      events.push({
        id: `enroll-fin-${enr.id}`,
        type: "financial_confirmed",
        title: `Financial authorization recorded for ${courseTitle}`,
        detail: enr.financial_authorization_note || "Financial clearance confirmed by center admin.",
        timestamp: enr.financial_confirmed_at,
      });
    }

    if (enr.end_at) {
      events.push({
        id: `enroll-end-${enr.id}`,
        type: "enrollment_ended",
        title: `Enrollment ended for ${courseTitle}`,
        detail: `Recorded end date${cohortSuffix}`,
        timestamp: enr.end_at,
      });
    }
  }

  return events.sort((a, b) => {
    const ta = new Date(a.timestamp).getTime();
    const tb = new Date(b.timestamp).getTime();
    return (Number.isNaN(tb) ? 0 : tb) - (Number.isNaN(ta) ? 0 : ta);
  });
}
