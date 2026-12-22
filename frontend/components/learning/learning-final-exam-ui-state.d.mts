import type { CourseFinalExamStatus, LearningFinalExamSummary, LearningStepViewEvent } from "@/lib/learning";

export interface FinalExamCardState {
  title: string;
  status: LearningFinalExamSummary["status"];
  reasons: string[];
  unavailableReason: string;
  primaryAction: "start" | "resume" | "certificate" | null;
  showRetry: boolean;
  attemptsRemaining: number | null;
}

export function resolveFinalExamCardState(input: {
  overviewFinalExam?: LearningFinalExamSummary | null;
  detailedFinalExam?: CourseFinalExamStatus | null;
  loading?: boolean;
  statusError?: string;
}): FinalExamCardState | null;

export function resolveSidebarFinalExamState(finalExam: LearningFinalExamSummary | null | undefined): {
  interactive: boolean;
  label: string;
  subtitle: string;
} | null;

export function resolveManualStepCompletionEvent(
  assetType: string,
  videoProvider?: string | null
): LearningStepViewEvent | null;

export const TEXT_STEP_INTERSECTION_POLICY: {
  thresholds: number[];
  minRatio: number;
  dwellMs: number;
};
