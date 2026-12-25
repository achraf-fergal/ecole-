import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import {
  DEFAULT_SHORT_ANSWER_NORMALIZATION,
  areAllBlanksAnswered,
  convertPromptSelectionToBlank,
  createQuestionDraft,
  extractFirstErrorQuestionIndex,
  findDuplicateAcceptedAnswerIndexes,
  findDuplicateOptionIndexes,
  generateUniqueBlankId,
  getBlankCompletionState,
  hasAuthoredResponseDataBeforeTypeChange,
  isQuestionAnswered,
  normalizeOptionLabel,
  normalizeShortAnswer,
  removeBlankFromPrompt,
  sumBlankPoints,
  sumExercisePoints,
  switchDraftQuestionType,
  syncBlankIdRenameInPrompt,
  toAttemptAnswerPayload,
  validateExerciseDraft,
  validateFitbPromptPlaceholders,
} from "../lib/exercise-authoring.mjs";

const normalizationFixtures = JSON.parse(
  fs.readFileSync(new URL("../../backend/tests/fixtures/exercise-normalization.json", import.meta.url), "utf8")
);

test("creates an editor shape for each supported question type", () => {
  assert.equal(createQuestionDraft("single_choice").options.length, 2);
  assert.equal(createQuestionDraft("true_false").options.length, 2);
  assert.equal(createQuestionDraft("multiple_select").options.filter((row) => row.is_correct).length, 2);
  assert.deepEqual(createQuestionDraft("short_answer").answer_config.accepted_answers, [""]);
});

test("true-false switches to choice formats without losing its labels or correct answer", () => {
  const source = createQuestionDraft("true_false");
  source.prompt = "The library opens at nine.";
  source.options = [
    { option_text: "True", is_correct: false, sort_order: 0 },
    { option_text: "False", is_correct: true, sort_order: 1 },
  ];

  assert.equal(hasAuthoredResponseDataBeforeTypeChange(source, "single_choice"), false,
    "True/False to single choice is lossless because the two labels and selected answer are preserved.");
  const singleChoice = switchDraftQuestionType(source, "single_choice");
  assert.equal(singleChoice.question_type, "single_choice");
  assert.deepEqual(singleChoice.options.map(option => ({
    option_text: option.option_text,
    is_correct: option.is_correct,
  })), [
    { option_text: "True", is_correct: false },
    { option_text: "False", is_correct: true },
  ]);

  const multipleSelect = switchDraftQuestionType(source, "multiple_select");
  assert.equal(multipleSelect.question_type, "multiple_select");
  assert.deepEqual(multipleSelect.options.map(option => ({
    option_text: option.option_text,
    is_correct: option.is_correct,
  })), [
    { option_text: "True", is_correct: false },
    { option_text: "False", is_correct: true },
  ]);
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(source, "short_answer"), true,
    "Moving the True/False answer key to a free-text format still requires confirmation.");
});

test("true-false converts to choice formats without losing labels or answer selection", () => {
  const source = createQuestionDraft("true_false");
  source.prompt = "The library opens at nine.";
  source.options = [
    { option_text: "True", is_correct: false, sort_order: 0 },
    { option_text: "False", is_correct: true, sort_order: 1 },
  ];

  assert.equal(hasAuthoredResponseDataBeforeTypeChange(source, "single_choice"), false,
    "True/False to single choice is lossless because the labels and answer selection are retained.");
  const singleChoice = switchDraftQuestionType(source, "single_choice");
  assert.deepEqual(singleChoice.options.map(option => ({
    option_text: option.option_text,
    is_correct: option.is_correct,
  })), [
    { option_text: "True", is_correct: false },
    { option_text: "False", is_correct: true },
  ]);

  const multipleSelect = switchDraftQuestionType(source, "multiple_select");
  assert.deepEqual(multipleSelect.options.map(option => ({
    option_text: option.option_text,
    is_correct: option.is_correct,
  })), [
    { option_text: "True", is_correct: false },
    { option_text: "False", is_correct: true },
  ]);
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(source, "short_answer"), true,
    "Moving a True/False answer key to free text still requires explicit confirmation.");
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(createQuestionDraft("true_false"), "short_answer"), true,
    "The default True answer is still an answer key and must not be silently discarded.");
});

test("option duplicate checks normalize Unicode and whitespace without folding case or accents", () => {
  assert.deepEqual(findDuplicateOptionIndexes([" café ", "cafe\u0301", "cafe", "Café"]), [1]);
  assert.deepEqual(findDuplicateOptionIndexes(["New   York", "New York"]), [1]);
});

test("short-answer matching applies configured case, whitespace, punctuation, and diacritic rules", () => {
  const defaults = {
    case_sensitive: false,
    trim_whitespace: true,
    collapse_internal_whitespace: true,
    punctuation_sensitive: true,
    diacritic_sensitive: true,
  };
  assert.equal(normalizeShortAnswer("  I'M\tready ", defaults), "i'm ready");
  assert.notEqual(normalizeShortAnswer("I am.", defaults), normalizeShortAnswer("I am", defaults));
  assert.notEqual(normalizeShortAnswer("cafe", defaults), normalizeShortAnswer("café", defaults));
  assert.equal(normalizeShortAnswer("cafe", { ...defaults, diacritic_sensitive: false }), normalizeShortAnswer("café", { ...defaults, diacritic_sensitive: false }));
  assert.deepEqual(findDuplicateAcceptedAnswerIndexes(["I am", "i   am"], defaults), [1]);
});

test("JavaScript normalization matches shared cross-runtime Unicode fixtures", () => {
  for (const fixture of normalizationFixtures) {
    const actual = fixture.type === "option"
      ? normalizeOptionLabel(fixture.input)
      : normalizeShortAnswer(fixture.input, fixture.settings);
    assert.equal(actual, fixture.expected, fixture.name);
  }
});

test("attempt answer helpers use the type-specific API field and answered state", () => {
  assert.deepEqual(toAttemptAnswerPayload(1, "single_choice", 7), { question_id: 1, selected_option_id: 7 });
  assert.deepEqual(toAttemptAnswerPayload(2, "multiple_select", [5, 3]), { question_id: 2, selected_option_ids: [5, 3] });
  assert.deepEqual(toAttemptAnswerPayload(3, "short_answer", "hello"), { question_id: 3, text_answer: "hello" });
  assert.equal(isQuestionAnswered("multiple_select", []), false);
  assert.equal(isQuestionAnswered("multiple_select", [5]), true);
  assert.equal(isQuestionAnswered("short_answer", "  "), false);
  assert.equal(isQuestionAnswered("true_false", 0), true);
});

test("fill_in_the_blanks draft creation, completion state, payload, unique IDs, and placeholder validation", () => {
  const draft = createQuestionDraft("fill_in_the_blanks");
  assert.equal(draft.question_type, "fill_in_the_blanks");
  assert.equal(draft.prompt, "The capital of France is [blank_1].");
  assert.equal(draft.points, 1);
  assert.equal(draft.answer_config.blanks.length, 1);
  assert.equal(draft.answer_config.blanks[0].id, "blank_1");
  assert.equal(draft.answer_config.blanks[0].normalization.case_sensitive, false);

  // Completion state
  const blankIds = ["blank_1", "blank_2", "blank_3"];
  assert.equal(areAllBlanksAnswered([], { blank_1: "a" }), false);
  assert.equal(areAllBlanksAnswered(blankIds, {}), false);
  assert.equal(areAllBlanksAnswered(blankIds, { blank_1: "a" }), false);
  assert.equal(areAllBlanksAnswered(blankIds, { blank_1: "a", blank_2: "   ", blank_3: "c" }), false);
  assert.equal(areAllBlanksAnswered(blankIds, { blank_1: "a", blank_2: "b", blank_3: "c" }), true);

  assert.equal(getBlankCompletionState(blankIds, {}), "unanswered");
  assert.equal(getBlankCompletionState(blankIds, { blank_1: "a" }), "partial");
  assert.equal(getBlankCompletionState(blankIds, { blank_1: "a", blank_2: "b", blank_3: "c" }), "answered");
  assert.equal(isQuestionAnswered("fill_in_the_blanks", { blank_1: "a" }, blankIds), false);
  assert.equal(isQuestionAnswered("fill_in_the_blanks", { blank_1: "a", blank_2: "b", blank_3: "c" }, blankIds), true);

  // Payload
  assert.deepEqual(
    toAttemptAnswerPayload(10, "fill_in_the_blanks", { blank_1: "is", blank_2: "going" }),
    { question_id: 10, blank_answers: { blank_1: "is", blank_2: "going" } }
  );

  // Unique blank ID generation after deletion
  const blanksAfterDelete = [{ id: "blank_2" }, { id: "blank_3" }];
  const generated = generateUniqueBlankId(blanksAfterDelete, "I [blank_2] and [blank_3] and [blank_1]");
  assert.equal(generated, "blank_4");

  // Sum blank points
  assert.equal(sumBlankPoints([{ points: 0.5 }, { points: 1 }, { points: 1.5 }]), 3);
  assert.equal(sumBlankPoints([{ points: 0.5 }, { points: 0.75 }, { points: 1.25 }]), 2.5);
  assert.equal(sumExercisePoints([
    { question_type: "single_choice", points: 1.25 },
    { question_type: "fill_in_the_blanks", answer_config: { blanks: [{ points: 0.5 }, { points: 0.75 }] } },
  ]), 2.5);

  // Prompt placeholder validation
  assert.equal(
    validateFitbPromptPlaceholders("I [blank_1] to [blank_2].", [{ id: "blank_1" }, { id: "blank_2" }]).valid,
    true
  );
  assert.equal(
    validateFitbPromptPlaceholders("I [blank_3].", [{ id: "blank_1" }]).valid,
    false
  );
  assert.equal(
    validateFitbPromptPlaceholders("I [blank_1].", [{ id: "blank_1" }, { id: "blank_2" }]).valid,
    false
  );
  assert.equal(
    validateFitbPromptPlaceholders("[blank_1] and [blank_1].", [{ id: "blank_1" }]).valid,
    false
  );
});

test("exercise points are derived from question points and empty exercises are not publishable", () => {
  const question = createQuestionDraft("true_false");
  question.prompt = "The statement is true.";
  question.points = 3;
  question.options = [
    { ...question.options[0], option_text: "True", is_correct: true },
    { ...question.options[1], option_text: "False", is_correct: false },
  ];
  const draft = {
    title: "Points total",
    total_points: 2,
    passing_score: 70,
    max_attempts: null,
    questions: [question],
  };

  assert.equal(sumExercisePoints(draft.questions), 3);
  assert.equal(validateExerciseDraft(draft).valid, true);
  assert.equal(validateExerciseDraft(draft).errors.total_points, undefined);

  draft.total_points = 4;
  assert.equal(validateExerciseDraft(draft).valid, true);

  const emptyDraft = { ...draft, total_points: 0, questions: [] };
  assert.match(validateExerciseDraft(emptyDraft).errors.questions, /Add at least one question/);
  const zeroPointDraft = {
    ...draft,
    questions: [{ ...question, points: 0 }],
  };
  assert.match(validateExerciseDraft(zeroPointDraft).errors["questions.0.points"], /greater than zero/);
});

test("FITB inline blank conversion, rename sync, delete sync, and centralized draft validation", () => {
  const converted = convertPromptSelectionToBlank("I love Paris very much.", 7, 12, []);
  assert.equal(converted.prompt, "I love [blank_1] very much.");
  assert.equal(converted.blank.id, "blank_1");
  assert.deepEqual(converted.blank.accepted_answers, ["Paris"]);

  const renamed = syncBlankIdRenameInPrompt(converted.prompt, "blank_1", "city_1");
  assert.equal(renamed, "I love [city_1] very much.");

  const removed = removeBlankFromPrompt(renamed, "city_1", "Paris");
  assert.equal(removed, "I love Paris very much.");

  const invalidDraft = {
    title: "Test Quiz",
    passing_score: 70,
    max_attempts: null,
    questions: [
      createQuestionDraft("true_false"),
      createQuestionDraft("short_answer"),
    ],
  };
  invalidDraft.questions[0].prompt = "The sky is blue.";
  // questions[1] has empty prompt and empty accepted answer
  const validation = validateExerciseDraft(invalidDraft);
  assert.equal(validation.valid, false);
  assert.equal(validation.firstInvalidQuestionIndex, 1);
  assert.equal(extractFirstErrorQuestionIndex(validation.errors), 1);
});


test("response format change guard distinguishes populated answers from untouched editor defaults", () => {
  const emptyChoice = createQuestionDraft("single_choice");
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(emptyChoice, "short_answer"), false,
    "An untouched option editor must not trigger a destructive-change warning.");

  const authoredChoice = {
    ...emptyChoice,
    prompt: "Choose the correct form.",
    options: [
      { option_text: "goes", is_correct: true, sort_order: 0 },
      { option_text: "go", is_correct: false, sort_order: 1 },
    ],
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(authoredChoice, "short_answer"), true,
    "Populated option text and answer key must be protected before switching to a text response.");
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(authoredChoice, "multiple_select"), false,
    "Single-choice to multiple-select retains the same option rows in the current authoring model.");

  const multiWithTwoCorrect = {
    ...createQuestionDraft("multiple_select"),
    options: [
      { option_text: "First", is_correct: true, sort_order: 0 },
      { option_text: "Second", is_correct: true, sort_order: 1 },
      { option_text: "Third", is_correct: false, sort_order: 2 },
    ],
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(multiWithTwoCorrect, "single_choice"), true,
    "Multiple-select to single-choice warns when the second correct answer would be removed.");
  const multiWithOneCorrect = {
    ...multiWithTwoCorrect,
    options: multiWithTwoCorrect.options.map((option, index) => ({ ...option, is_correct: index === 0 })),
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(multiWithOneCorrect, "single_choice"), false,
    "Multiple-select to single-choice needs no warning when exactly one answer is already correct.");

  const authoredShort = {
    ...createQuestionDraft("short_answer"),
    answer_config: {
      accepted_answers: ["children"],
      normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION },
    },
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(authoredShort, "single_choice"), true);

  const customNormalization = {
    ...createQuestionDraft("short_answer"),
    answer_config: {
      accepted_answers: [""],
      normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION, case_sensitive: true },
    },
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(customNormalization, "single_choice"), true,
    "Custom normalization is authored response configuration even before an accepted answer is filled in.");

  const untouchedBlanks = createQuestionDraft("fill_in_the_blanks");
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(untouchedBlanks, "single_choice"), false,
    "The untouched starter placeholder is not treated as authored content.");
  const authoredBlanks = {
    ...untouchedBlanks,
    prompt: "We [blank_1] to [blank_2] every day.",
    answer_config: {
      blanks: [
        { id: "blank_1", points: 1, accepted_answers: ["walk"], normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION } },
        { id: "blank_2", points: 1, accepted_answers: [""], normalization: { ...DEFAULT_SHORT_ANSWER_NORMALIZATION } },
      ],
    },
  };
  assert.equal(hasAuthoredResponseDataBeforeTypeChange(authoredBlanks, "single_choice"), true,
    "Authored blank placeholders and accepted answers must be protected.");
});

test("switching back to a cached FITB response syncs the latest authored prompt and creates its blank", () => {
  const original = {
    ...createQuestionDraft("single_choice"),
    prompt: "",
    options: [
      { option_text: "goes", is_correct: true, sort_order: 0 },
      { option_text: "go", is_correct: false, sort_order: 1 },
    ],
  };

  // The author inspects task families before writing the question prompt.
  const initialFitb = switchDraftQuestionType(original, "fill_in_the_blanks");
  const backToChoice = switchDraftQuestionType(initialFitb, "single_choice");
  const authoredChoice = {
    ...backToChoice,
    prompt: "Choose the correct form: She ___ to school every day.",
  };

  // Later the task changes back to Open gap-fill. The cached FITB config must
  // be synchronized with the shared prompt rather than restoring its empty starter.
  const restoredFitb = switchDraftQuestionType(authoredChoice, "fill_in_the_blanks");
  assert.equal(restoredFitb.prompt, "Choose the correct form: She [blank_1] to school every day.",
    "An underscore gap is converted to a placeholder in place rather than appending a blank at the end.");
  assert.deepEqual(restoredFitb.answer_config.blanks.map(blank => blank.id), ["blank_1"]);
  assert.deepEqual(restoredFitb.answer_config.blanks[0].accepted_answers, [""]);
  assert.equal(restoredFitb.blankClientIds.length, 1);
  assert.equal(restoredFitb.blankAnswerClientIds[0].length, 1);

  const toChoiceAgain = switchDraftQuestionType(restoredFitb, "single_choice");
  assert.equal(toChoiceAgain.prompt, "Choose the correct form: She _____ to school every day.",
    "Switching away restores a readable student-facing gap at the same prompt position.");
});

test("restoring a generated FITB placeholder does not discard extra prompt text", () => {
  const sourcePrompt = "Choose the correct form of the verb.";
  const sourceQuestion = {
    ...createQuestionDraft("single_choice"),
    prompt: sourcePrompt,
  };

  const fitb = switchDraftQuestionType(sourceQuestion, "fill_in_the_blanks");
  assert.equal(fitb.prompt, `${sourcePrompt} [blank_1]`);

  const restored = switchDraftQuestionType(fitb, "single_choice");
  assert.equal(restored.prompt, sourcePrompt,
    "Switching back removes only the placeholder automatically appended for FITB.");

  const editedFitb = {
    ...fitb,
    prompt: `${sourcePrompt} [blank_1] Add a supporting instruction.`,
  };
  const restoredWithEdit = switchDraftQuestionType(editedFitb, "single_choice");
  assert.equal(restoredWithEdit.prompt, `${sourcePrompt} _____ Add a supporting instruction.`,
    "Text added after the generated placeholder is preserved when changing response format.");
});

test("changing question response formats preserves inactive option, short-answer, and blank configurations", () => {
  const choice = {
    ...createQuestionDraft("multiple_select"),
    clientId: "question-choice",
    prompt: "Select every correct form.",
    explanation: "Two forms are acceptable.",
    points: 3,
    options: [
      { option_text: "has", is_correct: true, sort_order: 0, clientId: "choice-opt-1" },
      { option_text: "have", is_correct: true, sort_order: 1, clientId: "choice-opt-2" },
      { option_text: "having", is_correct: false, sort_order: 2, clientId: "choice-opt-3" },
    ],
  };

  const shortAnswer = switchDraftQuestionType(choice, "short_answer");
  assert.equal(shortAnswer.prompt, choice.prompt);
  assert.equal(shortAnswer.explanation, choice.explanation);
  assert.equal(shortAnswer.points, choice.points);
  assert.deepEqual(shortAnswer.answer_config.accepted_answers, [""]);
  const restoredChoice = switchDraftQuestionType(shortAnswer, "multiple_select");
  assert.deepEqual(
    restoredChoice.options.map(({ option_text, is_correct }) => ({ option_text, is_correct })),
    choice.options.map(({ option_text, is_correct }) => ({ option_text, is_correct })),
  );
  assert.equal(restoredChoice.points, 3);
  assert.deepEqual(restoredChoice.answer_config, choice.answer_config ?? null);

  const authoredShortAnswer = {
    ...createQuestionDraft("short_answer"),
    clientId: "question-short",
    prompt: "Type the plural of child.",
    explanation: "Irregular plural form.",
    points: 2,
    answer_config: {
      accepted_answers: ["children", "Children"],
      normalization: {
        case_sensitive: false,
        trim_whitespace: true,
        collapse_internal_whitespace: true,
        punctuation_sensitive: true,
        diacritic_sensitive: true,
      },
    },
    acceptedAnswerClientIds: ["short-answer-1", "short-answer-2"],
  };
  const changedToChoice = switchDraftQuestionType(authoredShortAnswer, "single_choice");
  const restoredShortAnswer = switchDraftQuestionType(changedToChoice, "short_answer");
  assert.deepEqual(restoredShortAnswer.answer_config, authoredShortAnswer.answer_config);
  assert.deepEqual(restoredShortAnswer.acceptedAnswerClientIds, authoredShortAnswer.acceptedAnswerClientIds);
  assert.equal(restoredShortAnswer.prompt, authoredShortAnswer.prompt);
  assert.equal(restoredShortAnswer.explanation, authoredShortAnswer.explanation);

  const authoredBlanks = {
    ...createQuestionDraft("fill_in_the_blanks"),
    clientId: "question-blanks",
    prompt: "We [blank_1] to school every day.",
    points: 4,
    answer_config: {
      blanks: [{
        id: "blank_1",
        points: 4,
        accepted_answers: ["walk", "walked"],
        normalization: {
          case_sensitive: false,
          trim_whitespace: true,
          collapse_internal_whitespace: true,
          punctuation_sensitive: true,
          diacritic_sensitive: true,
        },
      }],
    },
    blankClientIds: ["blank-client-1"],
    blankAnswerClientIds: { 0: ["blank-answer-1", "blank-answer-2"] },
  };
  const changedFromBlanks = switchDraftQuestionType(authoredBlanks, "true_false");
  const restoredBlanks = switchDraftQuestionType(changedFromBlanks, "fill_in_the_blanks");
  assert.deepEqual(restoredBlanks.answer_config, authoredBlanks.answer_config);
  assert.deepEqual(restoredBlanks.blankClientIds, authoredBlanks.blankClientIds);
  assert.deepEqual(restoredBlanks.blankAnswerClientIds, authoredBlanks.blankAnswerClientIds);
  assert.equal(restoredBlanks.prompt, authoredBlanks.prompt);
  assert.equal(restoredBlanks.points, 4);
});
