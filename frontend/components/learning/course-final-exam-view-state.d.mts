export interface FinalExamAttemptView {
  id: number;
  status: string;
  course_final_exam_revision_id?: number | null;
}

export function selectCurrentRevisionResult<
  T extends FinalExamAttemptView
>(args: {
  localAttempt: T | null;
  history: T[];
  publishedRevisionId: number | null;
  published: boolean;
}): T | null;

export function activeAttemptRevisionNotice<
  T extends FinalExamAttemptView
>(args: {
  activeAttempt: T | null;
  availability: {
    enabled: boolean;
    published: boolean;
  };
  publishedRevisionId: number | null;
}): "unavailable" | "newer_revision" | null;
