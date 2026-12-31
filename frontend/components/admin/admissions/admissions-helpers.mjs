export const LEAD_STATUS_META = {
  new: { label: "New", badgeClass: "bg-sky-50 text-sky-800 border-sky-200" },
  contacted: { label: "Contacted", badgeClass: "bg-indigo-50 text-indigo-800 border-indigo-200" },
  interested: { label: "Interested", badgeClass: "bg-cyan-50 text-cyan-800 border-cyan-200" },
  follow_up: { label: "Follow-up", badgeClass: "bg-amber-50 text-amber-800 border-amber-200" },
  offer_sent: { label: "Offer sent", badgeClass: "bg-violet-50 text-violet-800 border-violet-200" },
  awaiting_payment: { label: "Awaiting payment", badgeClass: "bg-orange-50 text-orange-800 border-orange-200" },
  converted: { label: "Converted", badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200" },
  lost: { label: "Lost", badgeClass: "bg-rose-50 text-rose-800 border-rose-200" },
  invalid: { label: "Invalid", badgeClass: "bg-slate-100 text-slate-600 border-slate-200" },
  duplicate: { label: "Duplicate", badgeClass: "bg-slate-100 text-slate-600 border-slate-200" },
};

export const LEAD_SOURCE_LABELS = {
  website: "Website",
  existing_site_link: "Existing site link",
  manual: "Manual",
  social_campaign: "Social campaign",
};

export const CLOSED_LEAD_STATUSES = new Set([
  "converted",
  "lost",
  "invalid",
  "duplicate",
]);

const ADMISSIONS_TIME_ZONE = "Africa/Casablanca";
const CASABLANCA_DATE_TIME_FORMAT = new Intl.DateTimeFormat("en-CA", {
  timeZone: ADMISSIONS_TIME_ZONE,
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
  hour: "2-digit",
  minute: "2-digit",
  hourCycle: "h23",
});

export function getLeadStatusMeta(status) {
  return (
    LEAD_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "bg-slate-100 text-slate-700 border-slate-200",
    }
  );
}

export function getLeadSourceLabel(source) {
  return LEAD_SOURCE_LABELS[source] ?? String(source || "Unknown");
}

export function isFollowUpDue(nextFollowUpAt, status, now = new Date()) {
  if (!nextFollowUpAt || CLOSED_LEAD_STATUSES.has(status)) {
    return false;
  }

  const parsed = new Date(nextFollowUpAt);
  if (Number.isNaN(parsed.getTime())) {
    return false;
  }

  return parsed.getTime() <= now.getTime();
}

export function buildAdmissionsQuery(filters = {}) {
  const query = new URLSearchParams();
  if (typeof filters.search === "string" && filters.search.trim()) {
    query.set("search", filters.search.trim());
  }
  if (filters.status) {
    query.set("status", String(filters.status));
  }
  if (filters.source) {
    query.set("source", String(filters.source));
  }
  if (filters.courseId) {
    query.set("course_id", String(filters.courseId));
  }
  if (filters.assignedToUserId) {
    query.set("assigned_to_user_id", String(filters.assignedToUserId));
  }
  if (filters.followUpDue) {
    query.set("follow_up_due", "1");
  }
  if (filters.needsFollowUp) {
    query.set("needs_follow_up", "1");
  }
  if (filters.page) {
    query.set("page", String(filters.page));
  }
  if (filters.perPage) {
    query.set("per_page", String(filters.perPage));
  }

  return query;
}

export const INVITATION_STATUS_META = {
  pending: { label: "Invitation Pending", badgeClass: "bg-amber-50 text-amber-800 border-amber-200" },
  accepted: { label: "Invitation Accepted", badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200" },
  expired: { label: "Invitation Expired", badgeClass: "bg-rose-50 text-rose-800 border-rose-200" },
  cancelled: { label: "Invitation Cancelled", badgeClass: "bg-slate-100 text-slate-600 border-slate-200" },
};

export function getInvitationStatusMeta(status) {
  return (
    INVITATION_STATUS_META[status] ?? {
      label: String(status || "Unknown"),
      badgeClass: "bg-slate-100 text-slate-700 border-slate-200",
    }
  );
}

export function isLeadEligibleForInvitation(leadStatus) {
  return !CLOSED_LEAD_STATUSES.has(leadStatus);
}

export function formatCasablancaDateTime(value) {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";

  return new Intl.DateTimeFormat(undefined, {
    timeZone: ADMISSIONS_TIME_ZONE,
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date);
}

export function toCasablancaDateTimeLocal(value) {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";

  const parts = Object.fromEntries(
    CASABLANCA_DATE_TIME_FORMAT.formatToParts(date).map(({ type, value: partValue }) => [type, partValue])
  );

  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export function fromCasablancaDateTimeLocal(value) {
  if (typeof value !== "string") return null;
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value.trim());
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

  let timestamp = desiredUtc;

  for (let attempt = 0; attempt < 4; attempt += 1) {
    const parts = Object.fromEntries(
      CASABLANCA_DATE_TIME_FORMAT.formatToParts(new Date(timestamp))
        .map(({ type, value: partValue }) => [type, Number(partValue)])
    );
    const representedUtc = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute);
    const adjustment = desiredUtc - representedUtc;
    timestamp += adjustment;
    if (adjustment === 0) break;
  }

  const finalParts = Object.fromEntries(
    CASABLANCA_DATE_TIME_FORMAT.formatToParts(new Date(timestamp))
      .map(({ type, value: partValue }) => [type, Number(partValue)])
  );
  if (
    finalParts.year !== year ||
    finalParts.month !== month ||
    finalParts.day !== day ||
    finalParts.hour !== hour ||
    finalParts.minute !== minute
  ) {
    // Reject nonexistent local times skipped by DST spring-forward transitions.
    return null;
  }

  return new Date(timestamp).toISOString();
}

export const LEAD_ACTIVITY_META = {
  note: { label: "Internal note", badgeClass: "bg-slate-100 text-slate-700 border-slate-200" },
  status_changed: { label: "Status changed", badgeClass: "bg-indigo-50 text-indigo-800 border-indigo-200" },
  assigned: { label: "Staff assigned", badgeClass: "bg-sky-50 text-sky-800 border-sky-200" },
  follow_up_scheduled: { label: "Follow-up scheduled", badgeClass: "bg-amber-50 text-amber-800 border-amber-200" },
  follow_up_cancelled: { label: "Follow-up cancelled", badgeClass: "bg-slate-100 text-slate-700 border-slate-200" },
  email_updated: { label: "Email updated", badgeClass: "bg-cyan-50 text-cyan-800 border-cyan-200" },
  student_invited: { label: "Student invited", badgeClass: "bg-teal-50 text-teal-800 border-teal-200" },
  invitation_cancelled: { label: "Invitation cancelled", badgeClass: "bg-rose-50 text-rose-800 border-rose-200" },
  student_converted: { label: "Student converted", badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200" },
  enrollment_activated: { label: "Enrollment activated", badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200" },
};

export function getLeadActivityMeta(activity) {
  const type = activity?.type ?? "note";
  const base = LEAD_ACTIVITY_META[type] ?? {
    label: String(type).replaceAll("_", " "),
    badgeClass: "bg-slate-100 text-slate-700 border-slate-200",
  };

  const metadata = activity?.metadata && typeof activity.metadata === "object" ? activity.metadata : null;
  let detailText = activity?.body ?? "";

  if (type === "status_changed" && metadata?.from && metadata?.to) {
    const fromLabel = getLeadStatusMeta(String(metadata.from)).label;
    const toLabel = getLeadStatusMeta(String(metadata.to)).label;
    detailText = `${fromLabel} -> ${toLabel}`;
    if (metadata.lost_reason) {
      detailText += ` (Reason: ${String(metadata.lost_reason)})`;
    }
  } else if (type === "follow_up_scheduled" && metadata?.to) {
    detailText = `Scheduled for ${formatCasablancaDateTime(String(metadata.to))} (Africa/Casablanca)`;
  } else if (type === "follow_up_cancelled" && metadata?.from) {
    detailText = `Cancelled follow-up previously set for ${formatCasablancaDateTime(String(metadata.from))}`;
  }

  return {
    ...base,
    detailText,
  };
}

export function mergeLeadActivities(existing = [], incoming = []) {
  const byId = new Map();
  for (const item of [...existing, ...incoming]) {
    if (item && typeof item.id === "number" && !byId.has(item.id)) {
      byId.set(item.id, item);
    }
  }

  return Array.from(byId.values()).sort((a, b) => {
    const timeA = Date.parse(a.created_at || "");
    const timeB = Date.parse(b.created_at || "");
    if (!Number.isNaN(timeA) && !Number.isNaN(timeB) && timeA !== timeB) {
      return timeB - timeA;
    }
    return (b.id ?? 0) - (a.id ?? 0);
  });
}

export function getRecommendedLeadAction(lead) {
  if (!lead) return null;

  if (lead.status === "converted") {
    if (lead.enrollment_handoff?.state === "active_enrollment") {
      return {
        key: "view_enrollments",
        label: "View Student Enrollments",
        description: "Student identity is converted and course enrollment is active.",
      };
    }
    return {
      key: "enroll_student",
      label: "Enroll in Course",
      description: "Student identity is converted. Complete course enrollment in Students management.",
    };
  }

  if (!isLeadEligibleForInvitation(lead.status)) {
    return {
      key: "reopen_or_review",
      label: "Lead Closed",
      description: `Marked as ${getLeadStatusMeta(lead.status).label}. Reopen status in Lead Management if contact resumes.`,
    };
  }

  if (isFollowUpDue(lead.next_follow_up_at, lead.status)) {
    return {
      key: "complete_follow_up",
      label: lead.phone ? "Call or WhatsApp Lead" : "Follow Up Now",
      description: `Follow-up was due at ${formatCasablancaDateTime(lead.next_follow_up_at)} (Africa/Casablanca).`,
    };
  }

  if (lead.status === "new") {
    return {
      key: "first_contact",
      label: lead.phone ? "Make First Contact" : "Send First Email",
      description: "Reach out to qualify interest and update status from New.",
    };
  }

  if (lead.latest_invitation?.status === "pending") {
    return {
      key: "awaiting_invitation",
      label: "Await Student Acceptance",
      description: `Invitation sent to ${lead.latest_invitation.email}. Resend if the student did not receive it.`,
    };
  }

  if (lead.email) {
    return {
      key: "invite_student",
      label: "Invite Student",
      description: "Lead is qualified. Send an invitation link so they can verify email and enroll.",
    };
  }

  return {
    key: "add_note",
    label: "Log Note or Follow-up",
    description: "Record call notes or schedule the next follow-up.",
  };
}
