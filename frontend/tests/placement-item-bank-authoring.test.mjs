import test from "node:test";
import assert from "node:assert/strict";
import {
  buildPlacementItemBankAnswerConfig,
  getPlacementItemBankBlankIds,
  getPlacementItemBankBlankPoints,
  readPlacementItemBankAnswerDraft,
} from "../lib/placement-item-bank-answer-authoring.mjs";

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
