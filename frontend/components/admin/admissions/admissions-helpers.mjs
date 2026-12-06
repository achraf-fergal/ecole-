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
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value);
  if (!match) return null;

  const [, year, month, day, hour, minute] = match;
  const desiredUtc = Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute));
  let timestamp = desiredUtc;

  for (let attempt = 0; attempt < 3; attempt += 1) {
    const parts = Object.fromEntries(
      CASABLANCA_DATE_TIME_FORMAT.formatToParts(new Date(timestamp))
        .map(({ type, value: partValue }) => [type, Number(partValue)])
    );
    const representedUtc = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute);
    const adjustment = desiredUtc - representedUtc;
    timestamp += adjustment;
    if (adjustment === 0) break;
  }

  return new Date(timestamp).toISOString();
}
