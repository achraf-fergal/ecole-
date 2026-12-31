import test from "node:test";
import assert from "node:assert/strict";
import { saveBeforePublish } from "../components/admin/course-final-exam/publish-flow.mjs";

test("publishing a dirty draft waits for the successful save", async () => {
  const calls = [];
  const result = await saveBeforePublish({
    dirty: true,
    hasDraft: false,
    save: async () => { calls.push("save"); return { id: 4 }; },
    publish: async () => { calls.push("publish"); return { version: 2 }; },
  });
  assert.deepEqual(calls, ["save", "publish"]);
  assert.deepEqual(result, { version: 2 });
});

test("a failed draft save never triggers publication", async () => {
  const calls = [];
  await assert.rejects(() => saveBeforePublish({
    dirty: true,
    hasDraft: false,
    save: async () => { calls.push("save"); throw new Error("network error"); },
    publish: async () => { calls.push("publish"); },
  }), /network error/);
  assert.deepEqual(calls, ["save"]);
});

test("a missing saved draft does not publish", async () => {
  let called = false;
  await assert.rejects(() => saveBeforePublish({ dirty: false, hasDraft: false, save: async () => true, publish: async () => { called = true; } }));
  assert.equal(called, false);
});
