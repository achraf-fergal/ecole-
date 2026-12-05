import type { CenterAdminDashboardResponse, DashboardPeriodKey } from "@/lib/admin-dashboard";

export const REPORTING_PERIODS: Array<{ key: DashboardPeriodKey; label: string }>;

export interface DashboardKpiCard {
  id: string;
  label: string;
  value: number;
  scope: "snapshot" | "period";
  scopeLabel: string;
  hint: string;
  href: string;
}

export interface NeedsAttentionItem {
  id: string;
  label: string;
  count: number;
  href: string;
  actionLabel: string;
}

export interface DashboardQuickAction {
  id: string;
  label: string;
  href: string;
  primary: boolean;
}

export function buildDashboardKpiCards(
  centerSlug: string,
  kpis: CenterAdminDashboardResponse["kpis"] | null | undefined,
  periodLabel?: string,
  learningOverview?: CenterAdminDashboardResponse["learning_overview"]
): DashboardKpiCard[];

export function buildNeedsAttentionItems(
  centerSlug: string,
  needsAttention: CenterAdminDashboardResponse["needs_attention"] | null | undefined,
  inactiveDays?: number
): NeedsAttentionItem[];

export function buildQuickActions(
  centerSlug: string,
  learningOverview?: CenterAdminDashboardResponse["learning_overview"]
): DashboardQuickAction[];

export function isCenterDashboardEmpty(
  data: CenterAdminDashboardResponse | null | undefined
): boolean;
