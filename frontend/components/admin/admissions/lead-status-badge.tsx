import { getLeadStatusMeta } from "./admissions-helpers.mjs";

export default function LeadStatusBadge({ status }: { status: string }) {
  const meta = getLeadStatusMeta(status);
  return (
    <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold ${meta.badgeClass}`}>
      {meta.label}
    </span>
  );
}
