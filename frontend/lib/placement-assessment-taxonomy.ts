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

export const placementTaskMetadata: Record<BankTaskType, { label: string; description: string }> = {
  selected_response: { label: "Choose from options", description: "Learners choose one or more answer options." },
  true_false: { label: "True or false", description: "Learners decide whether a statement is true or false." },
  gap_fill: { label: "Gap fill", description: "Learners complete missing words using the supported gap-fill response." },
  open_gap_fill: { label: "Open gap fill", description: "Learners supply missing words in a sentence or text." },
  word_in_context: { label: "Word in context", description: "Learners infer the meaning or use of a word from its context." },
  collocation_choice: { label: "Collocation choice", description: "Learners choose a word that naturally completes a common word pairing." },
  read_and_select: { label: "Read and select", description: "Learners read a short text and select the closest matching answer." },
  listen_and_select: { label: "Listen and select", description: "Learners listen to a short recording and choose an answer." },
  extended_reading: { label: "Extended reading", description: "Learners read a shared passage and answer a related set of questions." },
  short_listening: { label: "Short listening", description: "Learners listen to a short recording and respond to a focused question." },
  extended_listening: { label: "Extended listening", description: "Learners listen to a longer recording and answer related questions." },
  short_answer: { label: "Short answer", description: "Learners write a short response in their own words." },
  other: { label: "Custom supported task", description: "Use a supported response format for a custom task." },
};

export function placementTasksForSkill(skill: BankSkill): readonly BankTaskType[] {
  return placementTasksBySkill[skill];
}

export function placementResponsesForTask(task: BankTaskType): readonly QuestionType[] {
  return placementResponsesByTask[task];
}
