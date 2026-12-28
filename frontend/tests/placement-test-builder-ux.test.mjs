import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";

const page = fs.readFileSync(new URL("../components/admin/placement-tests/placement-test-directory.tsx", import.meta.url), "utf8");
const questionEditor = fs.readFileSync(new URL("../components/admin/module-assessment/exercise-question-authoring.tsx", import.meta.url), "utf8");

test("placement test directory and builder are separate explicit states", () => {
  assert.match(page, /const \[isCreating, setIsCreating\] = useState\(false\)/);
  assert.match(page, /clearEditor\(\);\s*setIsCreating\(true\)/);
  assert.match(page, /!studentId && !selected && !isCreating/);
  assert.match(page, /!studentId && \(selected \|\| isCreating\)/);
  assert.match(page, /!studentId && !selected && !isCreating && tests\.length > 0 && <PlacementPilotWorkspace/);
  assert.match(page, /\(selected \|\| isCreating\) && <>\s*<button onClick=\{clearEditor\}/);
});

test("the active skill context owns question classification instead of a duplicate per-question selector", () => {
  assert.doesNotMatch(page, /Question \$\{index \+ 1\} assessment category/);
  assert.match(page, /data-placement-active-skill=\{activeSkill\}/);
  assert.match(page, /aria-label=\{\x60Question \$\{index \+ 1\} task type\x60\}/);
  assert.match(page, /Default for next question/);
  assert.doesNotMatch(page, /<div className="grid gap-2 sm:grid-cols-4">\s*\{skills.map\(skill => <div key=\{skill\}/);
});

test("new blank questions do not show validation errors before the author attempts to save question content", () => {
  assert.match(page, /const \[showQuestionValidation, setShowQuestionValidation\] = useState\(false\)/);
  assert.match(page, /showValidationErrors=\{showQuestionValidation\}/);
  assert.match(questionEditor, /showValidationErrors = true/);
  assert.match(questionEditor, /showValidationErrors \? validation\.errors\?\.\[path\] : undefined/);
});

test("readiness is compact during question authoring and expands on the blueprint review step", () => {
  assert.match(page, /<details open=\{builderStep === "blueprint"\}/);
  assert.match(page, /xl:grid-cols-\[minmax\(0,1fr\)_300px\]/);
  assert.match(page, /selected\.status === "published" \|\| results\.length > 0/);
});

test("question editing gives the response controls enough width at desktop and mobile breakpoints", () => {
  assert.match(questionEditor, /lg:grid-cols-\[minmax\(150px,0\.28fr\)_minmax\(0,1fr\)\]/);
  assert.match(questionEditor, /grid-cols-1 gap-2 sm:grid-cols-2 2xl:grid-cols-3/);
});
