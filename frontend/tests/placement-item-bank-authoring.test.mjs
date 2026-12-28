import test from "node:test";
import assert from "node:assert/strict";
import {
  buildPlacementItemBankAnswerConfig,
  getPlacementItemBankBlankIds,
  getPlacementItemBankBlankPoints,
  hasPlacementItemBankResponseData,
  hasPlacementItemBankStimulusData,
  readPlacementItemBankAnswerDraft,
} from "../lib/placement-item-bank-answer-authoring.mjs";

test("response format guard protects authored answers but ignores untouched defaults", () => {
  const emptyChoice = readPlacementItemBankAnswerDraft("single_choice", null);
  const defaultForm = {
    ...emptyChoice,
    options_text: ["Option A", "Option B"].join(String.fromCharCode(10)),
    correct_indexes: "0",
  };
  assert.equal(hasPlacementItemBankResponseData("single_choice", "", defaultForm, "short_answer"), false);

  const carriedTrueFalseDefaults = { ...defaultForm, options_text: ["True", "False"].join(String.fromCharCode(10)), correct_indexes: "0" };
  assert.equal(hasPlacementItemBankResponseData("single_choice", "", carriedTrueFalseDefaults, "fill_in_the_blanks"), false,
    "Generated True/False labels carried into the choice editor remain untouched defaults.");

  const changedTrueFalseAnswer = { ...carriedTrueFalseDefaults, correct_indexes: "1" };
  assert.equal(hasPlacementItemBankResponseData("single_choice", "", changedTrueFalseAnswer, "fill_in_the_blanks"), true,
    "Changing the generated True/False answer creates authored data that must be protected.");

  const authoredChoice = { ...defaultForm, options_text: ["goes", "go"].join(String.fromCharCode(10)), correct_indexes: "1" };
  assert.equal(hasPlacementItemBankResponseData("single_choice", "Choose the right verb.", authoredChoice, "short_answer"), true);
  assert.equal(hasPlacementItemBankResponseData("single_choice", "Choose the right verb.", authoredChoice, "multiple_select"), false,
    "Choice-to-choice conversion keeps the option rows.");
  assert.equal(hasPlacementItemBankResponseData("multiple_select", "Select all correct words.", {
    options_text: ["one", "two", "three"].join(String.fromCharCode(10)),
    correct_indexes: "0,1",
  }, "single_choice"), true,
  "Multiple-select to single-choice warns before dropping an additional correct answer.");
  assert.equal(hasPlacementItemBankResponseData("multiple_select", "Select the correct word.", {
    options_text: ["one", "two", "three"].join(String.fromCharCode(10)),
    correct_indexes: "0",
  }, "single_choice"), false,
  "Multiple-select to single-choice is safe when only one answer is selected.");

  const shortAnswer = {
    short_answer_answers_text: ["children", "Children"].join(String.fromCharCode(10)),
    short_answer_normalization: { case_sensitive: false, trim_whitespace: true, collapse_internal_whitespace: true, punctuation_sensitive: true, diacritic_sensitive: true },
  };
  assert.equal(hasPlacementItemBankResponseData("short_answer", "Type the plural.", shortAnswer, "single_choice"), true);

  const blankDraft = {
    blank_answers_by_id: { blank_1: "walk" },
    blank_points_by_id: { blank_1: "1" },
    blank_normalization_by_id: {},
  };
  const emptyBlankDraft = {
    blank_answers_by_id: {},
    blank_points_by_id: {},
    blank_normalization_by_id: {},
  };
  assert.equal(hasPlacementItemBankResponseData("fill_in_the_blanks", "", emptyBlankDraft, "short_answer"), false);
  assert.equal(hasPlacementItemBankResponseData("fill_in_the_blanks", "", blankDraft, "short_answer"), true,
    "Orphaned accepted answers are still protected even if the prompt placeholder was removed.");
  assert.equal(hasPlacementItemBankResponseData("fill_in_the_blanks", "We [blank_1] every day.", blankDraft, "short_answer"), true);

  assert.equal(hasPlacementItemBankResponseData("true_false", "The statement is true.", { correct_indexes: "0" }, "single_choice"), false,
    "True/False to Single choice can preserve both labels and the correct answer.");
  assert.equal(hasPlacementItemBankResponseData("true_false", "The statement is true.", { correct_indexes: "1" }, "multiple_select"), false,
    "True/False to Multiple select can preserve both labels and the correct answer.");
  assert.equal(hasPlacementItemBankResponseData("true_false", "", { correct_indexes: "0" }, "fill_in_the_blanks"), false,
    "The untouched default True/False answer on an empty new form does not block changing its task.");
  assert.equal(hasPlacementItemBankResponseData("true_false", "", { correct_indexes: "1" }, "fill_in_the_blanks"), true,
    "A deliberately changed False answer is protected even before the prompt is written.");
  assert.equal(hasPlacementItemBankResponseData("true_false", "The statement is true.", { correct_indexes: "0" }, "short_answer"), true,
    "Moving an authored True/False item to free text requires explicit confirmation.");
});


test("skill changes warn before excluding authored Reading or Listening stimulus data", () => {
  const readingDraft = {
    stimulus_skill: "reading",
    stimulus_title: "Library passage",
    reading_blocks: [
      { type: "heading", text: "The library" },
      { type: "paragraph", text: "Mina borrows books." },
      { type: "list", items_text: ["She reads.", "She returns books."].join(String.fromCharCode(10)) },
    ],
  };
  assert.equal(hasPlacementItemBankStimulusData("reading", "grammar", readingDraft), true);
  assert.equal(hasPlacementItemBankStimulusData("reading", "vocabulary", readingDraft), true);
  assert.equal(hasPlacementItemBankStimulusData("reading", "reading", readingDraft), false,
    "Keeping Reading includes the authored passage in the next revision.");

  const listeningDraft = {
    stimulus_skill: "listening",
    stimulus_title: "Morning announcement",
    listening_transcript: "The library opens at nine.",
    has_local_audio_file: true,
  };
  assert.equal(hasPlacementItemBankStimulusData("listening", "grammar", listeningDraft), true);
  assert.equal(hasPlacementItemBankStimulusData("grammar", "listening", listeningDraft), false,
    "Switching back to the stimulus skill retains the current audio/transcript draft.");
  assert.equal(hasPlacementItemBankStimulusData("listening", "listening", listeningDraft), false);
  assert.equal(hasPlacementItemBankStimulusData("grammar", "vocabulary", {}), false,
    "A category switch without stimulus data does not interrupt authoring.");
});

test("short-answer authoring round-trips accepted answers and normalization without JSON editing", () => {
  const existing = {
    accepted_answers: ["children", "Children"],
    normalization: {
      case_sensitive: true,
      trim_whitespace: true,
      collapse_internal_whitespace: false,
      punctuation_sensitive: true,
      diacritic_sensitive: false,
    },
  };
  const draft = readPlacementItemBankAnswerDraft("short_answer", existing);
  assert.equal(draft.short_answer_answers_text, "children\nChildren");
  assert.deepEqual(buildPlacementItemBankAnswerConfig("short_answer", "Type the plural.", draft), existing);
});

test("fill-in-the-blanks authoring derives editable definitions from prompt placeholders", () => {
  const prompt = "We [blank_1] to [blank_2] every day.";
  const existing = {
    blanks: [
      { id: "blank_1", points: 2, accepted_answers: ["walk", "walked"], normalization: { case_sensitive: false } },
      { id: "blank_2", points: 1.5, accepted_answers: ["school"], normalization: { punctuation_sensitive: false } },
    ],
  };
  const draft = readPlacementItemBankAnswerDraft("fill_in_the_blanks", existing);
  assert.deepEqual(getPlacementItemBankBlankIds(prompt), ["blank_1", "blank_2"]);
  assert.deepEqual(buildPlacementItemBankAnswerConfig("fill_in_the_blanks", prompt, draft), {
    blanks: [
      { id: "blank_1", points: 2, accepted_answers: ["walk", "walked"], normalization: { case_sensitive: false, trim_whitespace: true, collapse_internal_whitespace: true, punctuation_sensitive: true, diacritic_sensitive: true } },
      { id: "blank_2", points: 1.5, accepted_answers: ["school"], normalization: { case_sensitive: false, trim_whitespace: true, collapse_internal_whitespace: true, punctuation_sensitive: false, diacritic_sensitive: true } },
    ],
  });
  assert.equal(getPlacementItemBankBlankPoints(prompt, draft), 3.5);
});

test("fill-in-the-blanks authoring rejects duplicate placeholders and missing accepted answers", () => {
  const draft = readPlacementItemBankAnswerDraft("fill_in_the_blanks", null);
  assert.throws(() => buildPlacementItemBankAnswerConfig("fill_in_the_blanks", "[blank_1] and [blank_1]", draft), /appears 2 times/);
  assert.throws(() => buildPlacementItemBankAnswerConfig("fill_in_the_blanks", "[blank_2]", draft), /accepted answer for blank \[blank_2\]/);
});

test("fill-in-the-blanks authoring requires placeholders and positive points", () => {
  const empty = readPlacementItemBankAnswerDraft("fill_in_the_blanks", null);
  assert.throws(() => buildPlacementItemBankAnswerConfig("fill_in_the_blanks", "No placeholder here.", empty), /at least one placeholder/);
  const draft = { ...empty, blank_answers_by_id: { blank_1: "go" }, blank_points_by_id: { blank_1: "0" } };
  assert.throws(() => buildPlacementItemBankAnswerConfig("fill_in_the_blanks", "[blank_1]", draft), /greater than zero/);
});
