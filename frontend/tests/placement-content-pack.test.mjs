import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const PACK_PATH = path.join(ROOT, "backend/database/content/placement/english-core-skills-a1-a2-pilot-draft-v0.2.json");
const pack = JSON.parse(readFileSync(PACK_PATH, "utf8"));

const expectedSkills = ["grammar", "vocabulary", "reading", "listening"];
const expectedLevels = ["A1", "A2"];
const allowedTasksBySkill = {
  grammar: new Set(["selected_response", "true_false", "gap_fill", "open_gap_fill", "short_answer", "other"]),
  vocabulary: new Set(["selected_response", "true_false", "word_in_context", "collocation_choice", "gap_fill", "open_gap_fill", "short_answer", "other"]),
  reading: new Set(["read_and_select", "extended_reading", "gap_fill", "open_gap_fill", "short_answer", "other"]),
  listening: new Set(["listen_and_select", "short_listening", "extended_listening", "gap_fill", "open_gap_fill", "short_answer", "other"]),
};

test("draft English A1-A2 pack has a balanced four-skill blueprint", () => {
  assert.equal(pack.version, "0.2.0");
  assert.equal(pack.pack_id, "english-core-skills-a1-a2-pilot-draft-v0.2");
  assert.equal(pack.status, "draft_for_expert_review");
  assert.equal(pack.language.code, "en");
  assert.deepEqual(pack.blueprint.skills, expectedSkills);
  assert.deepEqual(pack.blueprint.levels, expectedLevels);
  assert.equal(pack.blueprint.total_items, 16);
  assert.equal(pack.items.length, 16);

  for (const skill of expectedSkills) {
    const skillItems = pack.items.filter(item => item.assessment_skill === skill);
    assert.equal(skillItems.length, 4, `${skill} must have four draft items`);
    for (const level of expectedLevels) {
      assert.equal(skillItems.filter(item => item.target_cefr_code === level).length, 2, `${skill} must have two ${level} items`);
    }
  }

  for (const level of expectedLevels) {
    assert.equal(pack.items.filter(item => item.target_cefr_code === level).length, 8);
  }
});

test("every item has a unique identity, compatible task, one answer key, and review metadata", () => {
  const ids = pack.items.map(item => item.item_code);
  const prompts = pack.items.map(item => item.payload.prompt);
  assert.equal(new Set(ids).size, ids.length, "Item codes must be unique.");
  assert.equal(new Set(prompts).size, prompts.length, "Question prompts must be unique.");

  for (const item of pack.items) {
    const payload = item.payload;
    assert.ok(item.item_code.startsWith("EN-"));
    assert.ok(expectedSkills.includes(item.assessment_skill));
    assert.ok(expectedLevels.includes(item.target_cefr_code));
    assert.equal(payload.assessment_skill, item.assessment_skill);
    assert.equal(payload.target_cefr_code, item.target_cefr_code);
    assert.equal(payload.question_type, "single_choice");
    assert.ok(allowedTasksBySkill[item.assessment_skill].has(payload.task_type), `${item.item_code} has an incompatible task type`);
    assert.ok(payload.learning_objective.length >= 10);
    assert.match(payload.cefr_descriptor, /CEFR Companion Volume \(2020\)/);
    assert.match(payload.cefr_descriptor, /p\. \d+/i);
    assert.match(payload.cefr_descriptor, new RegExp(item.cefr_reference.scale));
    assert.equal(item.cefr_reference.level, item.target_cefr_code);
    assert.equal(typeof item.cefr_reference.page, "number");
    assert.match(item.cefr_reference.source_url, /#page=/);
    assert.ok(item.distractor_rationale.length >= 40);
    assert.match(payload.cefr_descriptor, /working alignment hypothesis/i);
    assert.equal(payload.points, 1);
    assert.equal(payload.options.length, 4);
    assert.equal(payload.options.filter(option => option.is_correct).length, 1);
    assert.deepEqual(payload.options.map(option => option.sort_order), [0, 1, 2, 3]);
    assert.equal(new Set(payload.options.map(option => option.option_text)).size, 4);
    assert.ok(payload.explanation.length >= 20);
    assert.ok(payload.source_title.length >= 2);
    assert.ok(payload.attribution.length >= 20);
    assert.ok(payload.content_license.length >= 20);
    assert.ok(item.authoring_rationale.length >= 20);
    assert.equal(item.review_state, "draft");
    assert.equal(item.review_requirements.independent_reviewers_required, 2);
    assert.equal(item.review_requirements.author_may_not_review, true);
    assert.equal(item.review_requirements.must_review_same_immutable_revision, true);

    // Centre/language IDs are deliberately resolved at import time, never copied from test fixtures.
    assert.equal("language_id" in payload, false);
    assert.equal("target_cefr_level_template_id" in payload, false);
  }
});

test("CEFR references use the correct scales for the item construct and delivery mode", () => {
  const expectedScales = {
    "EN-G-A1-001": ["Grammatical accuracy", 132],
    "EN-G-A2-001": ["Grammatical accuracy", 132],
    "EN-V-A1-001": ["Vocabulary range", 131],
    "EN-V-A2-001": ["Vocabulary range", 131],
    "EN-R-A1-001": ["Reading correspondence", 55],
    "EN-R-A2-001": ["Overall reading comprehension", 54],
    "EN-L-A1-001": ["Listening to audio media and recordings", 59],
    "EN-L-A2-001": ["Listening to announcements and instructions", 58],
  };
  for (const [code, [scale, page]] of Object.entries(expectedScales)) {
    const item = pack.items.find(candidate => candidate.item_code === code);
    assert.ok(item, `Missing reference item ${code}`);
    assert.equal(item.cefr_reference.scale, scale);
    assert.equal(item.cefr_reference.page, page);
  }

  const shortNoticeItems = pack.items.filter(item => item.assessment_skill === "reading" && item.target_cefr_code === "A2");
  assert.equal(shortNoticeItems.length, 2);
  assert.ok(shortNoticeItems.every(item => item.task_type === "read_and_select"),
    "A short course notice must not be classified as extended reading.");

  const a1Listening = pack.items.filter(item => item.assessment_skill === "listening" && item.target_cefr_code === "A1");
  assert.ok(a1Listening.every(item => item.cefr_reference.scale === "Listening to audio media and recordings"),
    "A prerecorded voice message is not a live interlocutor interaction.");
});


test("Reading items use two shared, structured, original passages", () => {
  const readingItems = pack.items.filter(item => item.assessment_skill === "reading");
  assert.equal(readingItems.length, 4);

  const byTitle = new Map();
  for (const item of readingItems) {
    const stimulus = item.payload.stimulus;
    assert.equal(stimulus.kind, "reading_passage");
    assert.ok(Array.isArray(stimulus.reading_content?.blocks));
    assert.ok(stimulus.reading_content.blocks.length > 0);
    assert.equal(stimulus.content_license, pack.shared_stimuli.find(s => s.title === stimulus.title)?.content_license);
    byTitle.set(stimulus.title, [...(byTitle.get(stimulus.title) ?? []), item]);
  }
  assert.equal(byTitle.size, 2, "Each level uses one shared passage for two items.");
  for (const [title, items] of byTitle) {
    assert.equal(items.length, 2, `${title} must be shared by two related items`);
    assert.deepEqual(items[0].payload.stimulus, items[1].payload.stimulus);
  }
});

test("Listening scripts remain draft until private audio is recorded and verified", () => {
  const listeningItems = pack.items.filter(item => item.assessment_skill === "listening");
  assert.equal(listeningItems.length, 4);

  const listeningStimuli = pack.shared_stimuli.filter(stimulus => stimulus.kind === "listening_audio");
  assert.equal(listeningStimuli.length, 2);
  for (const stimulus of listeningStimuli) {
    assert.equal(stimulus.audio_status, "not_recorded");
    assert.ok(stimulus.transcript.length > 20);
    assert.ok(stimulus.recording_brief.length > 40);
  }

  for (const item of listeningItems) {
    assert.equal(item.payload.stimulus.kind, "listening_audio");
    assert.equal(typeof item.payload.stimulus.transcript, "string");
    assert.equal(item.payload.stimulus.audio_asset, undefined);
    assert.equal(item.review_state, "draft");
  }

  assert.ok(pack.blockers.some(blocker => /private audio/i.test(blocker)));
});

test("the pack does not smuggle in operational cut scores or validation claims", () => {
  assert.equal(pack.intended_use, "Expert content review and qualitative try-out only. Do not use for operational placement, certification, or student-facing live testing.");
  assert.match(pack.assessment_claim, /No score bands, pass marks, or CEFR cut scores/);
  assert.ok(pack.blockers.length >= 5);
  assert.ok(pack.sources.cefr_companion_volume_2020.startsWith("https://rm.coe.int/"));
  assert.ok(pack.sources.alte_manual_2026.startsWith("https://www.coe.int/"));
});
