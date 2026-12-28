import {
  DEFAULT_SHORT_ANSWER_NORMALIZATION,
  extractPromptPlaceholders,
  validateFitbPromptPlaceholders,
  sumBlankPoints,
} from "./exercise-authoring.mjs";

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

const CHOICE_RESPONSE_TYPES = new Set(["single_choice", "multiple_select"]);

function hasNonDefaultNormalization(value) {
  const settings = normalization(value);
  return Object.keys(DEFAULT_SHORT_ANSWER_NORMALIZATION).some(key =>
    settings[key] !== DEFAULT_SHORT_ANSWER_NORMALIZATION[key]
  );
}

/**
 * Detect whether switching to a different response format would leave authored
 * response-specific data out of the next saved Item Bank revision.
 *
 * @param {string} questionType
 * @param {string} prompt
 * @param {any} draft
 * @param {string} nextType
 */
export function hasPlacementItemBankResponseData(questionType, prompt, draft, nextType) {
  if (!questionType || !nextType || questionType === nextType) return false;
  if (CHOICE_RESPONSE_TYPES.has(questionType) && CHOICE_RESPONSE_TYPES.has(nextType)) {
    if (questionType === "multiple_select" && nextType === "single_choice") {
      const correctIndexes = String(draft?.correct_indexes ?? "").split(",").map(value => value.trim()).filter(Boolean);
      return correctIndexes.length > 1;
    }
    return false;
  }

  if (questionType === "short_answer") {
    return answersFromText(draft?.short_answer_answers_text).length > 0
      || hasNonDefaultNormalization(draft?.short_answer_normalization);
  }

  if (questionType === "fill_in_the_blanks") {
    const ids = getPlacementItemBankBlankIds(prompt);
    const hasAuthoredBlankAnswers = Object.values(draft?.blank_answers_by_id ?? {})
      .some(value => answersFromText(value).length > 0);
    const hasCustomBlankPoints = Object.values(draft?.blank_points_by_id ?? {})
      .some(value => Number(value ?? 1) !== 1);
    const hasCustomBlankNormalization = Object.values(draft?.blank_normalization_by_id ?? {})
      .some(value => hasNonDefaultNormalization(value));
    return ids.length > 0 || hasAuthoredBlankAnswers || hasCustomBlankPoints || hasCustomBlankNormalization;
  }

  if (questionType === "true_false") {
    if (CHOICE_RESPONSE_TYPES.has(nextType)) return false;
    // A new, untouched form starts with the first True/False option selected.
    // That placeholder is not authored response data until the prompt is written
    // or the author selects a non-default answer.
    const correctIndexes = String(draft?.correct_indexes ?? "0")
      .split(",").map(value => value.trim()).filter(Boolean);
    const hasNonDefaultAnswer = correctIndexes.some(value => value !== "0");
    return Boolean(String(prompt ?? "").trim()) || hasNonDefaultAnswer;
  }

  if (questionType === "single_choice" || questionType === "multiple_select") {
    const optionLines = answersFromText(draft?.options_text);
    // These pairs are generated by the authoring UI as placeholders. True/False
    // can remain in the choice editor after a task switch; it is not authored data.
    const defaultOptionSets = [
      ["Option A", "Option B"],
      ["True", "False"],
    ];
    const hasCustomOptions = !defaultOptionSets.some(defaultOptions =>
      optionLines.length === defaultOptions.length
      && optionLines.every((option, index) => option === defaultOptions[index])
    );
    const correctIndexes = String(draft?.correct_indexes ?? "0").split(",").map(value => value.trim()).filter(Boolean).join(",");
    return hasCustomOptions || correctIndexes !== "0";
  }

  return false;
}

/**
 * Detect when changing the Item Bank skill would exclude authored stimulus
 * material from the next immutable revision.
 *
 * @param {string} currentSkill
 * @param {string} nextSkill
 * @param {any} draft
 */
export function hasPlacementItemBankStimulusData(currentSkill, nextSkill, draft) {
  if (!currentSkill || !nextSkill || currentSkill === nextSkill) return false;

  const stimulusSkill = draft?.stimulus_skill
    ?? (draft?.stimulus_title || draft?.listening_transcript || draft?.reading_blocks?.length
      || draft?.has_local_audio_file || draft?.has_stored_audio ? currentSkill : null);
  if (!stimulusSkill || stimulusSkill === nextSkill) return false;

  const hasReadingMaterial = Array.isArray(draft?.reading_blocks)
    && draft.reading_blocks.some(block => block && (
      String(block.text ?? "").trim()
      || String(block.items_text ?? "").split(/\r?\n/).some(item => item.trim())
    ));
  const hasListeningMaterial = Boolean(
    String(draft?.listening_transcript ?? "").trim()
    || draft?.has_local_audio_file
    || draft?.has_stored_audio
  );
  const hasUntypedStimulusDraft = Boolean(String(draft?.stimulus_title ?? "").trim());

  if (stimulusSkill === "reading") return hasReadingMaterial || hasUntypedStimulusDraft;
  if (stimulusSkill === "listening") return hasListeningMaterial || hasUntypedStimulusDraft;
  return false;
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
