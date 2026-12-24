import type { QuestionType } from "@/lib/learning";
import type { BankSkill, BankTaskType } from "@/lib/placement-item-bank";

export const placementTasksBySkill: Record<BankSkill, readonly BankTaskType[]> = {
  grammar: ["selected_response", "true_false", "gap_fill", "open_gap_fill", "short_answer", "other"],
  vocabulary: ["selected_response", "true_false", "word_in_context", "collocation_choice", "gap_fill", "open_gap_fill", "short_answer", "other"],
  reading: ["read_and_select", "extended_reading", "gap_fill", "open_gap_fill", "short_answer", "other"],
  listening: ["listen_and_select", "short_listening", "extended_listening", "gap_fill", "open_gap_fill", "short_answer", "other"],
};

export const placementResponsesByTask: Record<BankTaskType, readonly QuestionType[]> = {
  selected_response: ["single_choice", "multiple_select"],
  true_false: ["true_false"],
  gap_fill: ["fill_in_the_blanks"],
  open_gap_fill: ["fill_in_the_blanks", "short_answer"],
  word_in_context: ["single_choice", "multiple_select"],
  collocation_choice: ["single_choice", "multiple_select"],
  read_and_select: ["single_choice", "multiple_select"],
  listen_and_select: ["single_choice", "multiple_select"],
  extended_reading: ["single_choice", "multiple_select", "short_answer", "fill_in_the_blanks"],
  short_listening: ["single_choice", "multiple_select", "short_answer"],
  extended_listening: ["single_choice", "multiple_select", "short_answer", "fill_in_the_blanks"],
  short_answer: ["short_answer"],
  other: ["single_choice", "true_false", "multiple_select", "short_answer", "fill_in_the_blanks"],
};

export function placementTasksForSkill(skill: BankSkill): readonly BankTaskType[] {
  return placementTasksBySkill[skill];
}

export function placementResponsesForTask(task: BankTaskType): readonly QuestionType[] {
  return placementResponsesByTask[task];
}
