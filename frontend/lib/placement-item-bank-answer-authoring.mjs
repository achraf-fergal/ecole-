import {
  DEFAULT_SHORT_ANSWER_NORMALIZATION,
  extractPromptPlaceholders,
  validateFitbPromptPlaceholders,
  sumBlankPoints,
} from "./exercise-authoring.mjs";

const normalizationKeys = [
  "case_sensitive",
  "trim_whitespace",
  "collapse_internal_whitespace",
  "punctuation_sensitive",
  "diacritic_sensitive",
];

/**
 * @typedef {{
 *   case_sensitive: boolean;
 *   trim_whitespace: boolean;
 *   collapse_internal_whitespace: boolean;
 *   punctuation_sensitive: boolean;
 *   diacritic_sensitive: boolean;
 * }} AnswerNormalization
 */

/**
 * @param {Partial<AnswerNormalization> | null | undefined} value
 * @returns {AnswerNormalization}
 */
function normalization(value) {
  return {
    case_sensitive: typeof value?.case_sensitive === "boolean" ? value.case_sensitive : DEFAULT_SHORT_ANSWER_NORMALIZATION.case_sensitive,
    trim_whitespace: typeof value?.trim_whitespace === "boolean" ? value.trim_whitespace : DEFAULT_SHORT_ANSWER_NORMALIZATION.trim_whitespace,
    collapse_internal_whitespace: typeof value?.collapse_internal_whitespace === "boolean" ? value.collapse_internal_whitespace : DEFAULT_SHORT_ANSWER_NORMALIZATION.collapse_internal_whitespace,
    punctuation_sensitive: typeof value?.punctuation_sensitive === "boolean" ? value.punctuation_sensitive : DEFAULT_SHORT_ANSWER_NORMALIZATION.punctuation_sensitive,
    diacritic_sensitive: typeof value?.diacritic_sensitive === "boolean" ? value.diacritic_sensitive : DEFAULT_SHORT_ANSWER_NORMALIZATION.diacritic_sensitive,
  };
}

function answersFromText(value) {
  return String(value ?? "").split(/\r?\n/).map(answer => answer.trim()).filter(Boolean);
}

export function getPlacementItemBankBlankIds(prompt) {
  return [...new Set(extractPromptPlaceholders(prompt).ids)];
}

export function readPlacementItemBankAnswerDraft(questionType, answerConfig) {
  const config = answerConfig && typeof answerConfig === "object" ? answerConfig : {};
  /** @type {{
   * short_answer_answers_text: string;
   * short_answer_normalization: AnswerNormalization;
   * blank_answers_by_id: Record<string, string>;
   * blank_points_by_id: Record<string, string>;
   * blank_normalization_by_id: Record<string, AnswerNormalization>;
   * }} */
  const state = {
    short_answer_answers_text: "",
    short_answer_normalization: normalization(null),
    blank_answers_by_id: {},
    blank_points_by_id: {},
    blank_normalization_by_id: {},
  };

  if (questionType === "short_answer") {
    state.short_answer_answers_text = Array.isArray(config.accepted_answers)
      ? config.accepted_answers.join("\n")
      : "";
    state.short_answer_normalization = normalization(config.normalization);
  }

  if (questionType === "fill_in_the_blanks" && Array.isArray(config.blanks)) {
    for (const blank of config.blanks) {
      if (!blank || typeof blank.id !== "string" || !blank.id.trim()) continue;
      const id = blank.id.trim();
      state.blank_answers_by_id[id] = Array.isArray(blank.accepted_answers)
        ? blank.accepted_answers.join("\n")
        : "";
      state.blank_points_by_id[id] = String(blank.points ?? 1);
      state.blank_normalization_by_id[id] = normalization(blank.normalization);
    }
  }

  return state;
}

export function buildPlacementItemBankAnswerConfig(questionType, prompt, draft) {
  if (questionType === "short_answer") {
    const acceptedAnswers = answersFromText(draft.short_answer_answers_text);
    if (acceptedAnswers.length === 0) {
      throw new Error("Add at least one accepted answer before saving this item.");
    }
    return {
      accepted_answers: acceptedAnswers,
      normalization: normalization(draft.short_answer_normalization),
    };
  }

  if (questionType === "fill_in_the_blanks") {
    const { invalidTokens } = extractPromptPlaceholders(prompt);
    if (invalidTokens.length > 0) {
      throw new Error("Use only letters, numbers, underscores or hyphens inside blank placeholders.");
    }

    const ids = getPlacementItemBankBlankIds(prompt);
    if (ids.length === 0) {
      throw new Error("Add at least one placeholder such as [blank_1] to the prompt.");
    }

    const blanks = ids.map(id => ({
      id,
      points: Number(draft.blank_points_by_id?.[id] ?? 1),
      accepted_answers: answersFromText(draft.blank_answers_by_id?.[id]),
      normalization: normalization(draft.blank_normalization_by_id?.[id]),
    }));

    const placeholderValidation = validateFitbPromptPlaceholders(prompt, blanks);
    if (!placeholderValidation.valid) {
      throw new Error([...placeholderValidation.promptErrors, ...placeholderValidation.blanksErrors].join("\n"));
    }

    for (const blank of blanks) {
      if (blank.accepted_answers.length === 0) {
        throw new Error("Add at least one accepted answer for blank [" + blank.id + "].");
      }
      if (!Number.isFinite(blank.points) || blank.points <= 0) {
        throw new Error("Points for blank [" + blank.id + "] must be greater than zero.");
      }
    }

    return { blanks };
  }

  return null;
}

export function getPlacementItemBankBlankPoints(prompt, draft) {
  const ids = getPlacementItemBankBlankIds(prompt);
  const blanks = ids.map(id => ({ points: Number(draft.blank_points_by_id?.[id] ?? 1) }));
  return sumBlankPoints(blanks);
}
