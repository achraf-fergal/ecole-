import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";

const page = fs.readFileSync(new URL("../components/admin/placement-tests/placement-test-directory.tsx", import.meta.url), "utf8");
const stimulusAuthoring = fs.readFileSync(new URL("../components/admin/placement-tests/placement-stimulus-authoring.tsx", import.meta.url), "utf8");
const questionAuthoring = fs.readFileSync(new URL("../components/admin/module-assessment/exercise-question-authoring.tsx", import.meta.url), "utf8");
const types = fs.readFileSync(new URL("../lib/placement-tests.ts", import.meta.url), "utf8");
const model = fs.readFileSync(new URL("../../backend/app/Models/PlacementStimulus.php", import.meta.url), "utf8");
const migration = fs.readFileSync(new URL("../../backend/database/migrations/2026_12_22_000001_create_placement_stimuli_and_media_assets.php", import.meta.url), "utf8");

test("each saved passage or audio appears as a reusable group with its linked-question count", () => {
  assert.match(stimulusAuthoring, /linkedQuestionCounts\?: Record<number, number>/);
  assert.match(stimulusAuthoring, /linkedQuestionCounts\?\.\[item\.id\]/);
  assert.match(stimulusAuthoring, /linked questions?/i);
  assert.match(stimulusAuthoring, /Add question for this \{item\.kind/);
  assert.match(stimulusAuthoring, /aria-label=\{\x60Add question for \$\{item\.title\}\x60\}/);
  assert.match(page, /linkedQuestionCounts=\{/);
});

test("adding a question from a material card pre-links it and focuses the new question", () => {
  assert.match(stimulusAuthoring, /onAddQuestionForStimulus\?: \(stimulusId: number\) => void/);
  assert.match(page, /const addPlacementQuestion = \(stimulusId: number \| null = null\)/);
  assert.match(page, /placement_stimulus_id: stimulusId/);
  assert.match(page, /setSelectedSkillQuestionId\(questionId\)/);
  assert.match(page, /onAddQuestionForStimulus=\{/);
});

test("every question keeps exactly one optional stimulus reference while one stimulus can have many questions", () => {
  assert.match(types, /placement_stimulus_id\?: number \| null/);
  assert.match(model, /public function questions\(\): HasMany/);
  assert.match(migration, /\$table->unsignedBigInteger\('placement_stimulus_id'\)->nullable\(\)/);
  assert.match(migration, /questions_placement_stimulus_fk/);
});

test("the question-level material selector remains available for reassignment", () => {
  assert.match(page, /shared stimulus/);
  assert.match(page, /allowedStimuli\.map\(stimulus => <option/);
});


test("adding a question from its passage or audio card scrolls to and focuses the new prompt", () => {
  assert.match(page, /const \[questionToFocusId, setQuestionToFocusId\] = useState<string \| null>\(null\)/);
  assert.match(page, /setQuestionToFocusId\(questionId\)/);
  assert.match(page, /focusQuestionId=\{questionToFocusId\}/);
  assert.match(questionAuthoring, /focusQuestionId\?: string \| null/);
  assert.match(questionAuthoring, /scrollIntoView\(\{ block: "center", behavior: "smooth" \}\)/);
  assert.match(questionAuthoring, /data-question-prompt/);
});

test("stimulus guidance explains separate materials per passage or recording and reusable question groups", () => {
  assert.match(stimulusAuthoring, /each distinct passage or recording as its own material/i);
  assert.match(stimulusAuthoring, /one material can be shared by multiple questions/i);
  assert.match(stimulusAuthoring, /another card for a different passage or audio clip/i);
});
