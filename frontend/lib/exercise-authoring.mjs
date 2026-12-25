export const DEFAULT_SHORT_ANSWER_NORMALIZATION = Object.freeze({
  case_sensitive: false,
  trim_whitespace: true,
  collapse_internal_whitespace: true,
  punctuation_sensitive: true,
  diacritic_sensitive: true,
});

let clientIdCounter = 0;

/** @param {string} [prefix] */
export function createClientId(prefix = "cid") {
  clientIdCounter += 1;
  if (typeof globalThis !== "undefined" && globalThis.crypto && typeof globalThis.crypto.randomUUID === "function") {
    return `${prefix}_${globalThis.crypto.randomUUID()}`;
  }
  return `${prefix}_${Date.now().toString(36)}_${clientIdCounter}`;
}

const CHOICE_RESPONSE_TYPES = new Set(["single_choice", "multiple_select"]);

function hasNonDefaultShortAnswerNormalization(config) {
  const settings = { ...DEFAULT_SHORT_ANSWER_NORMALIZATION, ...(config?.normalization ?? {}) };
  return Object.keys(DEFAULT_SHORT_ANSWER_NORMALIZATION).some(key =>
    settings[key] !== DEFAULT_SHORT_ANSWER_NORMALIZATION[key]
  );
}

/**
 * Return true when changing response type would omit authored, type-specific data
 * from the next saved revision. Single-choice/multiple-select conversions retain
 * their option rows and are therefore not treated as data loss.
 *
 * @param {any} question
 * @param {string} nextType
 */
export function hasAuthoredResponseDataBeforeTypeChange(question, nextType) {
  if (!question || !nextType || question.question_type === nextType) return false;

  const currentType = question.question_type;
  if (currentType === "true_false" && CHOICE_RESPONSE_TYPES.has(nextType)) return false;
  if (CHOICE_RESPONSE_TYPES.has(currentType) && CHOICE_RESPONSE_TYPES.has(nextType)) {
    if (currentType === "multiple_select" && nextType === "single_choice") {
      const options = Array.isArray(question.options) ? question.options : [];
      const correctCount = options.filter(option => Boolean(option.is_correct)).length;
      return options.length > 0 && correctCount !== 1;
    }
    return false;
  }

  if (currentType === "short_answer") {
    const config = question.answer_config ?? {};
    const hasAcceptedAnswer = Array.isArray(config.accepted_answers)
      && config.accepted_answers.some(answer => typeof answer === "string" && answer.trim() !== "");
    return hasAcceptedAnswer || hasNonDefaultShortAnswerNormalization(config);
  }

  if (currentType === "fill_in_the_blanks") {
    const config = question.answer_config ?? {};
    const defaultPrompt = createQuestionDraft("fill_in_the_blanks").prompt;
    const promptHasAuthoredPlaceholders = extractPromptPlaceholders(question.prompt ?? "").ids.length > 0
      && question.prompt !== defaultPrompt;
    const blanks = Array.isArray(config.blanks) ? config.blanks : [];
    const hasAuthoredBlankSettings = blanks.some(blank =>
      (Array.isArray(blank.accepted_answers) && blank.accepted_answers.some(answer => typeof answer === "string" && answer.trim() !== ""))
      || Number(blank.points ?? 1) !== 1
      || hasNonDefaultShortAnswerNormalization(blank)
    );
    return promptHasAuthoredPlaceholders || hasAuthoredBlankSettings || blanks.length > 1;
  }

  const defaultQuestion = createQuestionDraft(currentType);
  const currentOptions = Array.isArray(question.options) ? question.options : [];
  const defaultOptions = Array.isArray(defaultQuestion.options) ? defaultQuestion.options : [];
  return currentOptions.length !== defaultOptions.length || currentOptions.some((option, index) => {
    const baseline = defaultOptions[index] ?? { option_text: "", is_correct: false };
    return String(option.option_text ?? "").trim() !== String(baseline.option_text ?? "").trim()
      || Boolean(option.is_correct) !== Boolean(baseline.is_correct);
  });
}

/** @param {"single_choice"|"true_false"|"multiple_select"|"short_answer"|"fill_in_the_blanks"} [type] */
export function createQuestionDraft(type = "single_choice") {
  const question = {
    prompt: "",
    points: 1,
    question_type: type,
    explanation: "",
    options: [],
  };

  if (type === "short_answer") {
    return {
      ...question,
      answer_config: {
        accepted_answers: [""],
        normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
      },
    };
  }

  if (type === "fill_in_the_blanks") {
    return {
      ...question,
      prompt: "The capital of France is [blank_1].",
      points: 1,
      answer_config: {
        blanks: [
          {
            id: "blank_1",
            points: 1,
            accepted_answers: [""],
            normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
          },
        ],
      },
    };
  }

  if (type === "true_false") {
    return {
      ...question,
      options: [
        { option_text: "True", is_correct: true },
        { option_text: "False", is_correct: false },
      ],
    };
  }

  if (type === "multiple_select") {
    return {
      ...question,
      options: [
        { option_text: "", is_correct: true },
        { option_text: "", is_correct: true },
        { option_text: "", is_correct: false },
      ],
    };
  }

  return {
    ...question,
    options: [
      { option_text: "", is_correct: true },
      { option_text: "", is_correct: false },
    ],
  };
}

/**
 * Apply the short-answer rules used by the editor preview.
 *
 * @param {string} value
 * @param {Partial<{case_sensitive: boolean, trim_whitespace: boolean, collapse_internal_whitespace: boolean, punctuation_sensitive: boolean, diacritic_sensitive: boolean}>} settings
 */
export function normalizeShortAnswer(value, settings = {}) {
  const rules = { ...DEFAULT_SHORT_ANSWER_NORMALIZATION, ...settings };
  let normalized = value.normalize("NFC");

  if (rules.trim_whitespace) normalized = normalized.trim();
  if (rules.collapse_internal_whitespace) normalized = normalized.replace(/[\p{Z}\s]+/gu, " ");
  if (!rules.case_sensitive) normalized = normalized.toLowerCase();
  if (!rules.punctuation_sensitive) normalized = normalized.replace(/\p{P}+/gu, "");
  if (!rules.diacritic_sensitive) {
    normalized = normalized.normalize("NFD").replace(/\p{Mn}+/gu, "");
  }

  return normalized.normalize("NFC");
}

/** @param {string} value */
export function normalizeOptionLabel(value) {
  return value.normalize("NFC").trim().replace(/[\p{Z}\s]+/gu, " ");
}

/** @param {string[]} values @param {(value: string) => string} normalize */
function duplicateIndexes(values, normalize) {
  const firstByNormalizedValue = new Map();
  const duplicates = new Set();

  values.forEach((value, index) => {
    if (typeof value !== "string" || value.trim() === "") return;
    const key = normalize(value);
    if (firstByNormalizedValue.has(key)) duplicates.add(index);
    else firstByNormalizedValue.set(key, index);
  });

  return [...duplicates];
}

/** @param {string[]} values */
export function findDuplicateOptionIndexes(values) {
  return duplicateIndexes(values, normalizeOptionLabel);
}

/**
 * @param {string[]} values
 * @param {Partial<{case_sensitive: boolean, trim_whitespace: boolean, collapse_internal_whitespace: boolean, punctuation_sensitive: boolean, diacritic_sensitive: boolean}>} settings
 */
export function findDuplicateAcceptedAnswerIndexes(values, settings = {}) {
  return duplicateIndexes(values, (value) => normalizeShortAnswer(value, settings));
}

/**
 * Extract placeholder IDs and any invalid `[...]` tokens from a FITB prompt.
 * @param {string} prompt
 * @returns {{ ids: string[], counts: Record<string, number>, invalidTokens: string[] }}
 */
export function extractPromptPlaceholders(prompt) {
  const ids = [];
  /** @type {Record<string, number>} */
  const counts = {};
  /** @type {string[]} */
  const invalidTokens = [];
  const matches = String(prompt ?? "").matchAll(/\[([^\[\]]*)\]/g);
  for (const match of matches) {
    const token = match[1] ?? "";
    if (!/^[a-zA-Z0-9_\-]+$/.test(token)) {
      invalidTokens.push(token);
      continue;
    }
    ids.push(token);
    counts[token] = (counts[token] ?? 0) + 1;
  }
  return { ids, counts, invalidTokens };
}

/**
 * Validate 1-to-1 mapping between prompt `[blank_id]` placeholders and blank definitions.
 * @param {string} prompt
 * @param {Array<{ id?: string }>} blanks
 * @returns {{ valid: boolean, promptErrors: string[], blanksErrors: string[] }}
 */
export function validateFitbPromptPlaceholders(prompt, blanks) {
  /** @type {string[]} */
  const promptErrors = [];
  /** @type {string[]} */
  const blanksErrors = [];
  const definedIds = (Array.isArray(blanks) ? blanks : [])
    .map((b) => (typeof b?.id === "string" ? b.id.trim() : ""))
    .filter((id) => id !== "");

  const { counts, invalidTokens } = extractPromptPlaceholders(prompt);

  for (const invalid of invalidTokens) {
    promptErrors.push(
      `Invalid placeholder syntax '[${invalid}]'. Use alphanumeric characters, underscores, or hyphens.`
    );
  }

  for (const [id, count] of Object.entries(counts)) {
    if (count > 1) {
      promptErrors.push(
        `Placeholder '[${id}]' appears ${count} times in the prompt. Each placeholder may appear only once.`
      );
    }
    if (!definedIds.includes(id)) {
      promptErrors.push(`Placeholder '[${id}]' has no matching blank definition.`);
    }
  }

  for (const definedId of definedIds) {
    if (!counts[definedId]) {
      blanksErrors.push(
        `Blank '${definedId}' is defined but not referenced as '[${definedId}]' in the prompt.`
      );
    }
  }

  return {
    valid: promptErrors.length === 0 && blanksErrors.length === 0,
    promptErrors,
    blanksErrors,
  };
}

/**
 * Generate a collision-free blank ID considering existing blanks and prompt placeholders.
 * @param {Array<{ id?: string }>} existingBlanks
 * @param {string} [prompt]
 * @returns {string}
 */
export function generateUniqueBlankId(existingBlanks, prompt = "") {
  const used = new Set(
    (Array.isArray(existingBlanks) ? existingBlanks : [])
      .map((b) => (typeof b?.id === "string" ? b.id.trim() : ""))
      .filter(Boolean)
  );
  for (const id of extractPromptPlaceholders(prompt).ids) {
    used.add(id);
  }
  let counter = 1;
  while (used.has(`blank_${counter}`)) {
    counter += 1;
  }
  return `blank_${counter}`;
}

/**
 * Sum blank points in integer minor units (hundredths) and return a 2-decimal number.
 * @param {Array<{ points?: number | string }>} blanks
 * @returns {number}
 */
export function sumBlankPoints(blanks) {
  if (!Array.isArray(blanks)) return 0;
  let totalMinorUnits = 0;
  for (const blank of blanks) {
    const num = Number(blank?.points);
    if (Number.isFinite(num) && num > 0) {
      totalMinorUnits += Math.round(num * 100);
    }
  }
  return totalMinorUnits / 100;
}

/**
 * Sum question points using hundredths so the authoring total matches backend grading.
 * Fill-in-the-blanks questions use the sum of their individual blanks.
 * @param {Array<any>} questions
 * @returns {number}
 */
export function sumExercisePoints(questions) {
  if (!Array.isArray(questions)) return 0;
  let totalMinorUnits = 0;
  for (const question of questions) {
    const points = question?.question_type === "fill_in_the_blanks"
      ? sumBlankPoints(question?.answer_config?.blanks)
      : Number(question?.points);
    if (Number.isFinite(points) && points > 0) {
      totalMinorUnits += Math.round(points * 100);
    }
  }
  return totalMinorUnits / 100;
}

/**
 * Check whether every blank ID has a non-whitespace student answer.
 * @param {string[]} blankIds
 * @param {Record<string, string>|number|string|number[]|null|undefined} studentAnswers
 * @returns {boolean}
 */
export function areAllBlanksAnswered(blankIds, studentAnswers) {
  if (!Array.isArray(blankIds) || blankIds.length === 0) return false;
  if (typeof studentAnswers !== "object" || studentAnswers === null || Array.isArray(studentAnswers)) {
    return false;
  }
  return blankIds.every((id) => {
    const val = studentAnswers[id];
    return typeof val === "string" && val.trim().length > 0;
  });
}

/**
 * Return completion state for a Fill in the Blanks question.
 * @param {string[]} blankIds
 * @param {Record<string, string>|number|string|number[]|null|undefined} studentAnswers
 * @returns {"answered"|"partial"|"unanswered"|"invalid"}
 */
export function getBlankCompletionState(blankIds, studentAnswers) {
  if (!Array.isArray(blankIds) || blankIds.length === 0) return "invalid";
  if (typeof studentAnswers !== "object" || studentAnswers === null || Array.isArray(studentAnswers)) {
    return "unanswered";
  }
  const answeredCount = blankIds.filter((id) => {
    const val = studentAnswers[id];
    return typeof val === "string" && val.trim().length > 0;
  }).length;
  if (answeredCount === 0) return "unanswered";
  if (answeredCount === blankIds.length) return "answered";
  return "partial";
}

/**
 * @param {"single_choice"|"true_false"|"multiple_select"|"short_answer"|"fill_in_the_blanks"} type
 * @param {number|string|number[]|Record<string, string>|null|undefined} value
 * @param {string[]} [blankIds]
 */
export function isQuestionAnswered(type, value, blankIds) {
  if (type === "multiple_select") return Array.isArray(value) && value.length > 0;
  if (type === "short_answer") return typeof value === "string" && value.trim().length > 0;
  if (type === "fill_in_the_blanks") {
    if (Array.isArray(blankIds) && blankIds.length > 0) {
      return areAllBlanksAnswered(blankIds, value);
    }
    if (typeof value !== "object" || value === null || Array.isArray(value)) return false;
    const vals = Object.values(value);
    return vals.length > 0 && vals.every((v) => typeof v === "string" && v.trim().length > 0);
  }
  return typeof value === "number" && Number.isFinite(value);
}

/** @param {number} questionId @param {string} type @param {number|string|number[]|Record<string, string>|null|undefined} value */
export function toAttemptAnswerPayload(questionId, type, value) {
  if (type === "multiple_select") {
    return { question_id: questionId, selected_option_ids: Array.isArray(value) ? value : [] };
  }
  if (type === "short_answer") {
    return { question_id: questionId, text_answer: typeof value === "string" ? value : null };
  }
  if (type === "fill_in_the_blanks") {
    return { question_id: questionId, blank_answers: typeof value === "object" && value !== null && !Array.isArray(value) ? value : {} };
  }
  return {
    question_id: questionId,
    selected_option_id: typeof value === "number" ? value : null,
  };
}

/**
 * Convert a prompt text selection (or cursor position) into a FITB `[blank_id]` placeholder and blank definition.
 * @param {string} prompt
 * @param {number} selectionStart
 * @param {number} selectionEnd
 * @param {Array<{ id?: string }>} existingBlanks
 */
export function convertPromptSelectionToBlank(prompt, selectionStart, selectionEnd, existingBlanks = []) {
  const source = String(prompt ?? "");
  const start = Math.max(0, Math.min(selectionStart ?? source.length, source.length));
  const end = Math.max(start, Math.min(selectionEnd ?? start, source.length));
  const selectedText = source.slice(start, end).trim();
  const blankId = generateUniqueBlankId(existingBlanks, source);
  const placeholder = `[${blankId}]`;
  const nextPrompt = source.slice(0, start) + placeholder + source.slice(end);
  const blank = {
    id: blankId,
    points: 1,
    accepted_answers: [selectedText || ""],
    normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
  };
  return {
    prompt: nextPrompt,
    blank,
    cursorPosition: start + placeholder.length,
  };
}

/**
 * Synchronize a blank ID rename inside the prompt text.
 * @param {string} prompt
 * @param {string} oldId
 * @param {string} newId
 */
export function syncBlankIdRenameInPrompt(prompt, oldId, newId) {
  const source = String(prompt ?? "");
  if (!oldId || !newId || oldId === newId) return source;
  return source.split(`[${oldId}]`).join(`[${newId}]`);
}

/**
 * Remove a deleted blank's `[blank_id]` placeholder from the prompt text.
 * @param {string} prompt
 * @param {string} blankId
 * @param {string} [fallbackText]
 */
export function removeBlankFromPrompt(prompt, blankId, fallbackText = "") {
  const source = String(prompt ?? "");
  if (!blankId) return source;
  return source.split(`[${blankId}]`).join(fallbackText);
}

/**
 * Validate a single question draft for publication readiness.
 * @param {any} question
 * @param {number} questionIndex
 * @returns {Record<string, string>}
 */
export function validateQuestionDraft(question, questionIndex) {
  /** @type {Record<string, string>} */
  const errors = {};
  const prefix = `questions.${questionIndex}`;

  if (!String(question?.prompt ?? "").trim()) {
    errors[`${prefix}.prompt`] = "Question prompt is required.";
  }

  if (question?.question_type === "fill_in_the_blanks") {
    const blanks = Array.isArray(question?.answer_config?.blanks) ? question.answer_config.blanks : [];
    if (blanks.length === 0) {
      errors[`${prefix}.answer_config.blanks`] = "Add at least one blank.";
    } else {
      const seenIds = new Set();
      blanks.forEach((/** @type {any} */ blank, /** @type {number} */ blankIndex) => {
        const bPrefix = `${prefix}.answer_config.blanks.${blankIndex}`;
        const id = typeof blank?.id === "string" ? blank.id.trim() : "";
        if (!id) {
          errors[`${bPrefix}.id`] = "Blank ID is required.";
        } else if (!/^[a-zA-Z0-9_\-]+$/.test(id)) {
          errors[`${bPrefix}.id`] = "Blank ID must contain only alphanumeric characters, underscores, and hyphens.";
        } else if (seenIds.has(id)) {
          errors[`${bPrefix}.id`] = `Blank ID '${id}' is duplicated.`;
        } else {
          seenIds.add(id);
        }

        if (blank?.points !== undefined && (!Number.isFinite(Number(blank.points)) || Number(blank.points) <= 0)) {
          errors[`${bPrefix}.points`] = "Points must be greater than zero.";
        }

        const accepted = Array.isArray(blank?.accepted_answers) ? blank.accepted_answers : [];
        if (!accepted.some((/** @type {any} */ a) => typeof a === "string" && a.trim() !== "")) {
          errors[`${bPrefix}.accepted_answers`] = "Add at least one accepted answer.";
        }
        if (accepted.length > 20) {
          errors[`${bPrefix}.accepted_answers`] = "A maximum of 20 accepted answers is allowed per blank.";
        }
        const duplicateAccepted = findDuplicateAcceptedAnswerIndexes(accepted, blank?.normalization ?? {});
        if (duplicateAccepted.length > 0) {
          errors[`${bPrefix}.accepted_answers`] = `Accepted answer ${duplicateAccepted[0] + 1} duplicates an earlier answer.`;
        }
        accepted.forEach((/** @type {any} */ ans, /** @type {number} */ aIdx) => {
          if (typeof ans === "string" && ans.length > 500) {
            errors[`${bPrefix}.accepted_answers.${aIdx}`] = "Accepted answers may not exceed 500 characters.";
          }
        });
      });

      const placeholderCheck = validateFitbPromptPlaceholders(question.prompt, blanks);
      if (placeholderCheck.promptErrors.length > 0 && !errors[`${prefix}.prompt`]) {
        errors[`${prefix}.prompt`] = placeholderCheck.promptErrors[0];
      }
      if (placeholderCheck.blanksErrors.length > 0 && !errors[`${prefix}.answer_config.blanks`]) {
        errors[`${prefix}.answer_config.blanks`] = placeholderCheck.blanksErrors[0];
      }
      if (sumBlankPoints(blanks) <= 0) {
        errors[`${prefix}.points`] = "Total blank points must be greater than zero.";
      }
    }
    return errors;
  }

  if (!Number.isFinite(Number(question?.points)) || Number(question.points) <= 0) {
    errors[`${prefix}.points`] = "Points must be greater than zero.";
  }

  if (question?.question_type === "short_answer") {
    const accepted = Array.isArray(question?.answer_config?.accepted_answers)
      ? question.answer_config.accepted_answers
      : [];
    const normalization = question?.answer_config?.normalization ?? {};
    if (!accepted.some((/** @type {any} */ answer) => typeof answer === "string" && answer.trim() !== "")) {
      errors[`${prefix}.answer_config.accepted_answers`] = "Add at least one accepted answer.";
    }
    const duplicateAccepted = findDuplicateAcceptedAnswerIndexes(accepted, normalization);
    if (duplicateAccepted.length > 0) {
      errors[`${prefix}.answer_config.accepted_answers`] = `Accepted answer ${duplicateAccepted[0] + 1} duplicates an earlier answer after normalization.`;
    }
    accepted.forEach((/** @type {any} */ answer, /** @type {number} */ answerIndex) => {
      if (typeof answer === "string" && answer.length > 500) {
        errors[`${prefix}.answer_config.accepted_answers.${answerIndex}`] = "Accepted answers may not exceed 500 characters.";
      }
    });
    if (accepted.length > 20) {
      errors[`${prefix}.answer_config.accepted_answers`] = "A maximum of 20 accepted answers is allowed.";
    }
    return errors;
  }

  const options = Array.isArray(question?.options) ? question.options : [];
  options.forEach((/** @type {any} */ option, /** @type {number} */ optionIndex) => {
    if (!String(option?.option_text ?? "").trim()) {
      errors[`${prefix}.options.${optionIndex}.option_text`] = "Option text is required before publishing.";
    }
  });

  const duplicateOptions = findDuplicateOptionIndexes(
    options.map((/** @type {any} */ option) => String(option?.option_text ?? ""))
  );
  if (duplicateOptions.length > 0) {
    errors[`${prefix}.options.${duplicateOptions[0]}.option_text`] = "This option duplicates another option in this question.";
  }

  const correctCount = options.filter((/** @type {any} */ option) => Boolean(option?.is_correct)).length;
  if (question?.question_type === "single_choice" && (options.length < 2 || correctCount !== 1)) {
    errors[`${prefix}.options`] = "Add at least two options and mark exactly one correct answer.";
  } else if (question?.question_type === "true_false" && (options.length !== 2 || correctCount !== 1)) {
    errors[`${prefix}.options`] = "True / False must have exactly two options and one correct answer.";
  } else if (
    question?.question_type === "multiple_select"
    && (options.length < 2 || correctCount < 1)
  ) {
    errors[`${prefix}.options`] = "Multiple select needs at least two options and at least one correct answer.";
  }

  return errors;
}

/**
 * Centralized validation for an entire exercise draft before publishing.
 * @param {any} draft
 */
export function validateExerciseDraft(draft) {
  /** @type {Record<string, string>} */
  const errors = {};
  /** @type {Record<number, Record<string, string>>} */
  const questionErrors = {};
  /** @type {Array<{ index: number, count: number }>} */
  const incompleteQuestions = [];

  if (!String(draft?.title ?? "").trim()) {
    errors.title = "An exercise title is required.";
  }
  const passingScore = Number(draft?.passing_score);
  if (!Number.isFinite(passingScore) || passingScore < 0 || passingScore > 100) {
    errors.passing_score = "Passing score must be between 0 and 100.";
  }
  if (draft?.max_attempts !== null && draft?.max_attempts !== undefined && draft?.max_attempts !== "") {
    const maxAttempts = Number(draft.max_attempts);
    if (!Number.isInteger(maxAttempts) || maxAttempts < 1) {
      errors.max_attempts = "Maximum attempts must be at least 1 or unlimited.";
    }
  }

  const questions = Array.isArray(draft?.questions) ? draft.questions : [];
  if (questions.length === 0) {
    errors.questions = "Add at least one question before publishing.";
  } else if (sumExercisePoints(questions) <= 0) {
    errors.total_points = "Assign positive points before publishing this exercise.";
  }

  /** @type {number | null} */
  let firstInvalidQuestionIndex = null;

  questions.forEach((/** @type {any} */ question, /** @type {number} */ index) => {
    const qErrors = validateQuestionDraft(question, index);
    const keys = Object.keys(qErrors);
    if (keys.length > 0) {
      questionErrors[index] = qErrors;
      incompleteQuestions.push({ index, count: keys.length });
      if (firstInvalidQuestionIndex === null) {
        firstInvalidQuestionIndex = index;
      }
      Object.assign(errors, qErrors);
    }
  });

  return {
    valid: Object.keys(errors).length === 0,
    errors,
    questionErrors,
    firstInvalidQuestionIndex,
    incompleteQuestions,
  };
}

/**
 * Find the first question index referenced by a field error map.
 * @param {Record<string, string>} errors
 * @returns {number | null}
 */
export function extractFirstErrorQuestionIndex(errors) {
  let minIndex = null;
  for (const key of Object.keys(errors ?? {})) {
    const match = /^questions\.(\d+)\./.exec(key);
    if (match) {
      const idx = Number(match[1]);
      if (minIndex === null || idx < minIndex) {
        minIndex = idx;
      }
    }
  }
  return minIndex;
}


/**
 * @typedef {import("../components/admin/lesson-editor/exercise-builder-types").DraftQuestion} DraftQuestion
 * @typedef {import("../components/admin/lesson-editor/exercise-builder-types").DraftQuestionTypeConfiguration} DraftQuestionTypeConfiguration
 */

/** @param {unknown} config */
function cloneQuestionAnswerConfigForTypeSwitch(config) {
  if (!config || typeof config !== "object") return null;
  if ("blanks" in config && Array.isArray(config.blanks)) {
    return {
      blanks: config.blanks.map((blank) => ({
        ...blank,
        accepted_answers: [...(blank.accepted_answers ?? [])],
        normalization: blank.normalization ? { ...blank.normalization } : undefined,
      })),
    };
  }
  if ("accepted_answers" in config && Array.isArray(config.accepted_answers)) {
    return {
      accepted_answers: [...config.accepted_answers],
      normalization: config.normalization ? { ...config.normalization } : { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
    };
  }
  return null;
}

/** @param {DraftQuestionTypeConfiguration} configuration */
function cloneQuestionTypeConfigurationForSwitch(configuration) {
  return {
    prompt: configuration.prompt,
    options: (configuration.options ?? []).map((option, index) => ({
      option_text: option.option_text,
      is_correct: option.is_correct,
      sort_order: option.sort_order ?? index,
      clientId: option.clientId || createClientId("opt"),
    })),
    answer_config: cloneQuestionAnswerConfigForTypeSwitch(configuration.answer_config),
    points: configuration.points,
    acceptedAnswerClientIds: configuration.acceptedAnswerClientIds
      ? [...configuration.acceptedAnswerClientIds]
      : undefined,
    blankClientIds: configuration.blankClientIds ? [...configuration.blankClientIds] : undefined,
    blankAnswerClientIds: configuration.blankAnswerClientIds
      ? Object.fromEntries(
          Object.entries(configuration.blankAnswerClientIds).map(([index, ids]) => [index, [...ids]])
        )
      : undefined,
  };
}

/** @param {DraftQuestion} question */
function captureQuestionTypeConfigurationForSwitch(question) {
  return cloneQuestionTypeConfigurationForSwitch({
    prompt: question.prompt,
    options: question.options ?? [],
    answer_config: question.answer_config ?? null,
    points: question.points ?? 1,
    acceptedAnswerClientIds: question.acceptedAnswerClientIds,
    blankClientIds: question.blankClientIds,
    blankAnswerClientIds: question.blankAnswerClientIds,
  });
}

/**
 * Change a draft question response format without discarding its inactive format's authored data.
 * Configurations are retained in-memory for this editing session; only the active format is sent
 * to the backend. Database option IDs are intentionally omitted from cached formats because
 * switching and saving may replace those rows.
 *
 * @param {DraftQuestion} question
 * @param {DraftQuestion["question_type"]} type
 * @returns {DraftQuestion}
 */
/**
 * Ensure a FITB prompt contains stable placeholders while preserving an author's
 * visual underscore markers at their original positions.
 *
 * @param {string} sourcePrompt
 * @param {string} fallbackPrompt
 * @param {Array<{id?: string}>} cachedBlanks
 * @returns {{prompt: string, blankIds: string[]}}
 */
function buildSynchronizedFitbPrompt(sourcePrompt, fallbackPrompt, cachedBlanks) {
  let prompt = String(sourcePrompt ?? "").trim()
    || String(fallbackPrompt ?? "").trim()
    || createQuestionDraft("fill_in_the_blanks").prompt;
  let blankIds = extractPromptPlaceholders(prompt).ids;
  if (blankIds.length === 0) {
    const cachedIds = cachedBlanks.map(blank => String(blank.id ?? "")).filter(Boolean);
    if (/_{3,}/.test(prompt)) {
      let index = 0;
      prompt = prompt.replace(/_{3,}/g, () => {
        const id = cachedIds[index] ?? `blank_${index + 1}`;
        index += 1;
        return `[${id}]`;
      });
    } else {
      const idsToAppend = cachedIds.length > 0 ? cachedIds : ["blank_1"];
      prompt = `${prompt} ${idsToAppend.map(id => `[${id}]`).join(" ")}`.trim();
    }
    blankIds = extractPromptPlaceholders(prompt).ids;
  }
  return { prompt, blankIds: [...new Set(blankIds)] };
}

/**
 * Synchronize shared prompt text and cached FITB placeholders when restoring a
 * response-format editor after task exploration.
 *
 * @param {DraftQuestion} question
 * @param {DraftQuestion["question_type"]} type
 * @param {DraftQuestionTypeConfiguration} configuration
 * @returns {DraftQuestionTypeConfiguration}
 */
function synchronizeQuestionTypeConfiguration(question, type, configuration) {
  if (type === "fill_in_the_blanks") {
    const sourcePrompt = String(question.prompt ?? "").trim();
    const cachedPrompt = String(configuration.prompt ?? "").trim();
    const cachedBlanks = configuration.answer_config && "blanks" in configuration.answer_config
      ? configuration.answer_config.blanks
      : [];
    const { prompt, blankIds } = buildSynchronizedFitbPrompt(sourcePrompt, cachedPrompt, cachedBlanks);

    const existingById = new Map(cachedBlanks.map(blank => [String(blank.id ?? ""), blank]));
    const totalPoints = Number(question.points ?? configuration.points ?? 1);
    const defaultPoints = totalPoints / Math.max(blankIds.length, 1);
    const blanks = blankIds.map((id, index) => {
      const existing = existingById.get(id) ?? cachedBlanks[index];
      return existing
        ? {
            ...existing,
            id,
            points: Number(existing.points ?? defaultPoints),
            accepted_answers: [...(existing.accepted_answers ?? [""])],
            normalization: {
              ...DEFAULT_SHORT_ANSWER_NORMALIZATION,
              ...(existing.normalization ?? {}),
            },
          }
        : {
            id,
            points: defaultPoints,
            accepted_answers: [""],
            normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
          };
    });

    const priorAnswerIds = configuration.blankAnswerClientIds ?? {};
    const blankClientIds = blanks.map((_, index) =>
      configuration.blankClientIds?.[index] ?? createClientId("blk")
    );
    const blankAnswerClientIds = Object.fromEntries(
      blanks.map((blank, index) => [
        index,
        (blank.accepted_answers ?? [""]).map((_, answerIndex) =>
          priorAnswerIds[index]?.[answerIndex] ?? createClientId("ans")
        ),
      ])
    );

    return {
      ...configuration,
      prompt,
      answer_config: { blanks },
      points: blanks.reduce((sum, blank) => sum + Number(blank.points ?? 0), 0),
      blankClientIds,
      blankAnswerClientIds,
    };
  }

  const currentPrompt = String(question.prompt ?? "");
  const cachedTargetPrompt = String(configuration.prompt ?? "").trim();
  const normalizedCurrentPrompt = currentPrompt.trim();
  const cachedPromptSuffix = cachedTargetPrompt && normalizedCurrentPrompt.startsWith(cachedTargetPrompt)
    ? normalizedCurrentPrompt.slice(cachedTargetPrompt.length).trim()
    : null;
  // FITB initialization can append one generated placeholder to a prompt that had no gap.
  // Restore the original only when that placeholder is the entire suffix; preserve author edits.
  const onlyGeneratedTrailingPlaceholder = cachedPromptSuffix !== null
    && (cachedPromptSuffix === "" || /^\[[a-zA-Z0-9_-]+\]$/.test(cachedPromptSuffix));
  const prompt = question.question_type === "fill_in_the_blanks"
    ? onlyGeneratedTrailingPlaceholder
      ? cachedTargetPrompt
      : currentPrompt.replace(/\s*\[([a-zA-Z0-9_-]+)\]/g, " _____").replace(/\s+/g, " ").trim()
    : currentPrompt;

  return {
    ...configuration,
    ...(prompt.trim() ? { prompt } : {}),
    points: question.points ?? configuration.points,
  };
}

export function switchDraftQuestionType(question, type) {
  if (question.question_type === type) return question;

  /** @type {NonNullable<DraftQuestion["typeConfigurations"]>} */
  const configurations = {};
  for (const [cachedType, configuration] of Object.entries(question.typeConfigurations ?? {})) {
    if (configuration) {
      configurations[cachedType] = cloneQuestionTypeConfigurationForSwitch(configuration);
    }
  }

  configurations[question.question_type] = captureQuestionTypeConfigurationForSwitch(question);

  let targetConfiguration = configurations[type];
  if (!targetConfiguration) {
    const replacement = createQuestionDraft(type);
    if (type !== "fill_in_the_blanks") {
      replacement.prompt = question.prompt ?? "";
      replacement.points = question.points ?? replacement.points;
    }

    if (type === "fill_in_the_blanks") {
      const { prompt, blankIds } = buildSynchronizedFitbPrompt(question.prompt ?? "", replacement.prompt, []);
      const pointsPerBlank = blankIds.length > 0
        ? Number(question.points ?? 1) / blankIds.length
        : Number(question.points ?? 1);
      const blanks = blankIds.map((id) => ({
        id,
        points: pointsPerBlank,
        accepted_answers: [""],
        normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
      }));
      replacement.prompt = prompt;
      replacement.answer_config = { blanks };
      replacement.points = blanks.reduce((total, blank) => total + blank.points, 0);
    }

    let options = (replacement.options ?? []).map((option, index) => ({
      ...option,
      sort_order: index,
      clientId: createClientId("opt"),
    }));

    const sourceIsChoice = question.question_type === "single_choice"
      || question.question_type === "multiple_select"
      || question.question_type === "true_false";
    const targetIsChoice = type === "single_choice" || type === "multiple_select";
    if (sourceIsChoice && targetIsChoice && question.options.length > 0) {
      let correctSeen = false;
      options = question.options.map((option, index) => {
        const isCorrect = Boolean(option.is_correct) && (type !== "single_choice" || !correctSeen);
        if (isCorrect) correctSeen = true;
        return {
          option_text: option.option_text,
          is_correct: isCorrect,
          sort_order: index,
          clientId: createClientId("opt"),
        };
      });
      if (type === "single_choice" && !correctSeen && options.length > 0) {
        options[0].is_correct = true;
      }
    }

    const answerConfig = cloneQuestionAnswerConfigForTypeSwitch(replacement.answer_config ?? null);
    /** @type {DraftQuestionTypeConfiguration} */
    const freshConfiguration = {
      prompt: replacement.prompt,
      options,
      answer_config: answerConfig,
      points: replacement.points ?? question.points ?? 1,
      acceptedAnswerClientIds: type === "short_answer"
        ? (answerConfig?.accepted_answers ?? []).map(() => createClientId("ans"))
        : undefined,
      blankClientIds: type === "fill_in_the_blanks"
        ? (answerConfig?.blanks ?? []).map(() => createClientId("blk"))
        : undefined,
      blankAnswerClientIds: type === "fill_in_the_blanks"
        ? Object.fromEntries(
            (answerConfig?.blanks ?? []).map((blank, index) => [
              index,
              (blank.accepted_answers ?? []).map(() => createClientId("ans")),
            ])
          )
        : undefined,
    };
    targetConfiguration = freshConfiguration;
  }

  targetConfiguration = synchronizeQuestionTypeConfiguration(question, type, targetConfiguration);
  const restored = cloneQuestionTypeConfigurationForSwitch(targetConfiguration);
  configurations[type] = cloneQuestionTypeConfigurationForSwitch(restored);
  const blankPoints = restored.answer_config && "blanks" in restored.answer_config
    ? restored.answer_config.blanks.reduce((total, blank) => total + Number(blank.points ?? 0), 0)
    : restored.points;

  return {
    ...question,
    question_type: type,
    prompt: restored.prompt,
    options: restored.options.map((option) => ({ ...option })),
    answer_config: restored.answer_config,
    points: type === "fill_in_the_blanks" ? blankPoints : restored.points,
    acceptedAnswerClientIds: restored.acceptedAnswerClientIds
      ? [...restored.acceptedAnswerClientIds]
      : undefined,
    blankClientIds: restored.blankClientIds ? [...restored.blankClientIds] : undefined,
    blankAnswerClientIds: restored.blankAnswerClientIds
      ? Object.fromEntries(
          Object.entries(restored.blankAnswerClientIds).map(([index, ids]) => [index, [...ids]])
        )
      : undefined,
    typeConfigurations: configurations,
  };
}
