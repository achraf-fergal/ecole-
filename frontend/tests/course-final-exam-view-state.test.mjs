import test from "node:test";
import assert from "node:assert/strict";

import {
  selectCurrentRevisionResult,
  activeAttemptRevisionNotice,
} from "../components/learning/course-final-exam-view-state.mjs";

function makeAttempt(id, revisionId, status = "graded") {
  return {
    id,
    status,
    course_final_exam_revision_id: revisionId,
  };
}

test("an old local graded attempt is not displayed as the current revision result", () => {
  const oldAttempt = makeAttempt(10, 1);

  const result = selectCurrentRevisionResult({
    localAttempt: oldAttempt,
    history: [],
    publishedRevisionId: 2,
    published: true,
  });

  assert.equal(result, null);
});

test("the result from the currently published revision is selected", () => {
  const oldAttempt = makeAttempt(10, 1);
  const currentAttempt = makeAttempt(20, 2);

  const result = selectCurrentRevisionResult({
    localAttempt: oldAttempt,
    history: [oldAttempt, currentAttempt],
    publishedRevisionId: 2,
    published: true,
  });

  assert.equal(result.id, 20);
});

test("a local graded result from the current revision takes priority", () => {
  const currentAttempt = makeAttempt(20, 2);

  const result = selectCurrentRevisionResult({
    localAttempt: currentAttempt,
    history: [],
    publishedRevisionId: 2,
    published: true,
  });

  assert.equal(result.id, 20);
});

test("an unpublished exam has no current revision result", () => {
  const oldAttempt = makeAttempt(10, 1);

  const result = selectCurrentRevisionResult({
    localAttempt: oldAttempt,
    history: [oldAttempt],
    publishedRevisionId: 1,
    published: false,
  });

  assert.equal(result, null);
});

test("an attempt from an old revision displays a newer-version notice", () => {
  const notice = activeAttemptRevisionNotice({
    activeAttempt: makeAttempt(10, 1, "in_progress"),
    availability: {
      enabled: true,
      published: true,
    },
    publishedRevisionId: 2,
  });

  assert.equal(notice, "newer_revision");
});

test("an existing attempt can continue while the exam is unavailable for new attempts", () => {
  const notice = activeAttemptRevisionNotice({
    activeAttempt: makeAttempt(10, 1, "in_progress"),
    availability: {
      enabled: false,
      published: true,
    },
    publishedRevisionId: 1,
  });

  assert.equal(notice, "unavailable");
});

test("a current active attempt needs no revision warning", () => {
  const notice = activeAttemptRevisionNotice({
    activeAttempt: makeAttempt(10, 2, "in_progress"),
    availability: {
      enabled: true,
      published: true,
    },
    publishedRevisionId: 2,
  });

  assert.equal(notice, null);
});
