import test from "node:test";
import assert from "node:assert/strict";
import { DebouncedAutosave } from "../components/learning/course-final-exam-autosave.mjs";
import { submissionRecoveryState } from "../components/learning/course-final-exam-submission-recovery.mjs";

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

test("debounced answer changes coalesce into one save of the latest snapshot", async () => {
  const saved = [];
  const states = [];
  const autosave = new DebouncedAutosave(async (snapshot) => { saved.push(snapshot); }, (state) => states.push(state), 15);
  autosave.schedule({ answer: "first" });
  autosave.schedule({ answer: "latest" });
  await wait(35);
  assert.deepEqual(saved, [{ answer: "latest" }]);
  assert.equal(states.at(-1), "saved");
  autosave.dispose();
});

test("changes made during a save are queued and persisted after the in-flight request", async () => {
  const saved = [];
  let release;
  const autosave = new DebouncedAutosave(async (snapshot) => {
    saved.push(snapshot);
    if (snapshot.answer === "first") await new Promise((resolve) => { release = resolve; });
  }, () => {}, 5);
  autosave.schedule({ answer: "first" });
  await wait(10);
  autosave.schedule({ answer: "second" });
  await wait(10);
  release();
  await wait(20);
  assert.deepEqual(saved, [{ answer: "first" }, { answer: "second" }]);
  autosave.dispose();
});

test("a failed save is never marked saved and an explicit retry persists it", async () => {
  const saved = [];
  const states = [];
  let shouldFail = true;
  const autosave = new DebouncedAutosave(async (snapshot) => {
    if (shouldFail) throw new Error("offline");
    saved.push(snapshot);
  }, (state) => states.push(state), 5);
  const snapshot = { answer: "kept locally" };
  autosave.schedule(snapshot);
  await wait(15);
  assert.equal(states.at(-1), "error");
  assert.equal(states.includes("saved"), false);
  shouldFail = false;
  await autosave.retry(snapshot);
  assert.deepEqual(saved, [snapshot]);
  assert.equal(states.at(-1), "saved");
  autosave.dispose();
});

test("submit pause cancels pending saves and waits for an in-flight save", async () => {
  let release;
  const saved = [];
  const autosave = new DebouncedAutosave(async (snapshot) => {
    saved.push(snapshot);
    await new Promise((resolve) => { release = resolve; });
  }, () => {}, 5);
  autosave.schedule({ answer: "already sending" });
  await wait(10);
  autosave.schedule({ answer: "must be included in submit" });
  const paused = autosave.pauseForSubmit();
  release();
  await paused;
  await wait(15);
  assert.deepEqual(saved, [{ answer: "already sending" }]);
  autosave.dispose();
});

test("an unsuccessful submit can resume autosave for the still-active attempt", async () => {
  const states = [];
  const saved = [];
  const autosave = new DebouncedAutosave(async (payload) => saved.push(payload), (state) => states.push(state), 100);
  await autosave.pauseForSubmit();
  autosave.resume();
  autosave.schedule({ attemptId: 9, answers: ["recovered"] });
  await autosave.flush();
  assert.deepEqual(saved, [{ attemptId: 9, answers: ["recovered"] }]);
  assert.equal(states.at(-1), "saved");
  autosave.dispose();
});

test("ambiguous submission recovery distinguishes graded, active, and unknown server states", () => {
  assert.equal(submissionRecoveryState({ status: "graded" }), "graded");
  assert.equal(submissionRecoveryState({ status: "in_progress" }), "in_progress");
  assert.equal(submissionRecoveryState({ status: "submitted" }), "unknown");
  assert.equal(submissionRecoveryState(null), "unknown");
});

test("disposing autosave after a graded recovery prevents later answer writes", async () => {
  const saved = [];
  const autosave = new DebouncedAutosave(async (payload) => saved.push(payload), () => {}, 5);
  await autosave.pauseForSubmit();
  autosave.dispose();
  autosave.schedule({ attemptId: 12, answers: ["graded"] });
  await autosave.flush();
  assert.deepEqual(saved, []);
});
