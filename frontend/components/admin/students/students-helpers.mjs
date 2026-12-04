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
