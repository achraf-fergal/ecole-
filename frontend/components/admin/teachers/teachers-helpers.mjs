const MEMBERSHIP_STATUS_META = {
  active: {
    label: "Active",
    badgeClass: "border-emerald-200 bg-emerald-50 text-emerald-800",
  },
  suspended: {
    label: "Suspended",
    badgeClass: "border-rose-200 bg-rose-50 text-rose-800",
  },
  inactive: {
    label: "Inactive",
    badgeClass: "border-slate-200 bg-slate-100 text-slate-600",
  },
};

export function getMembershipStatusMeta(status) {
  return (
    MEMBERSHIP_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "border-slate-200 bg-slate-100 text-slate-700",
    }
  );
}

const ASSIGNMENT_STATUS_META = {
  current: {
    label: "Current",
    badgeClass: "border-emerald-200 bg-emerald-50 text-emerald-800",
  },
  scheduled: {
    label: "Scheduled",
    badgeClass: "border-sky-200 bg-sky-50 text-sky-800",
  },
  ended: {
    label: "Ended",
    badgeClass: "border-slate-200 bg-slate-100 text-slate-600",
  },
  cancelled: {
    label: "Cancelled",
    badgeClass: "border-rose-200 bg-rose-50 text-rose-800",
  },
  expired: {
    label: "Expired",
    badgeClass: "border-slate-200 bg-slate-100 text-slate-600",
  },
};

export function getAssignmentStatusMeta(status) {
  return (
    ASSIGNMENT_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "border-slate-200 bg-slate-100 text-slate-700",
    }
  );
}

const ASSIGNMENT_ROLE_LABELS = {
  course_instructor: "Course Instructor",
  lead: "Lead Teacher",
  co_teacher: "Co-Teacher",
  assistant: "Assistant",
};

export function getAssignmentRoleLabel(role) {
  return ASSIGNMENT_ROLE_LABELS[role] ?? String(role || "Teacher");
}

export function formatEffectiveWindow(effectiveFrom, effectiveUntil) {
  const from = typeof effectiveFrom === "string" && effectiveFrom.trim() ? effectiveFrom.trim() : null;
  const until = typeof effectiveUntil === "string" && effectiveUntil.trim() ? effectiveUntil.trim() : null;

  if (from && until) return `${from} → before ${until}`;
  if (from) return `From ${from}`;
  if (until) return `Before ${until}`;
  return "Open-ended";
}
