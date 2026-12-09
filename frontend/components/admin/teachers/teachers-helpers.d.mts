export function getMembershipStatusMeta(status: string | null | undefined): {
  label: string;
  badgeClass: string;
};

export function getAssignmentStatusMeta(status: string | null | undefined): {
  label: string;
  badgeClass: string;
};

export function getAssignmentRoleLabel(role: string | null | undefined): string;

export function formatEffectiveWindow(
  effectiveFrom: string | null | undefined,
  effectiveUntil: string | null | undefined
): string;
