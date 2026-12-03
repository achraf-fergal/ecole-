import test from "node:test";
import assert from "node:assert/strict";

import {
  resolveFinalExamCardState,
  resolveSidebarFinalExamState,
  resolveManualStepCompletionEvent,
  TEXT_STEP_INTERSECTION_POLICY,
} from "../components/learning/learning-final-exam-ui-state.mjs";

test("available final exam shows Start Final Exam action", () => {
  const state = resolveFinalExamCardState({
    detailedFinalExam: {
      status: "available",
      eligible: true,
      reasons: [],
      attempts_remaining: 2,
      availability: { enabled: true, published: true, published_revision_number: 1 },
      exam: { title: "Final Assessment" },
    },
  });

  assert.equal(state.status, "available");
  assert.equal(state.primaryAction, "start");
  assert.equal(state.title, "Final Assessment");
});

test("in_progress final exam shows Resume Exam action", () => {
  const state = resolveFinalExamCardState({
    detailedFinalExam: {
      status: "in_progress",
      eligible: true,
      reasons: [],
      attempts_remaining: 1,
      availability: { enabled: true, published: true, published_revision_number: 1 },
      exam: { title: "Final Assessment" },
    },
  });

  assert.equal(state.status, "in_progress");
  assert.equal(state.primaryAction, "resume");
});

test("locked final exam shows exact reasons and no start action", () => {
  const state = resolveFinalExamCardState({
    detailedFinalExam: {
      status: "locked",
      eligible: false,
      reasons: ["Pass the final assessment for Module 1."],
      attempts_remaining: 2,
      availability: { enabled: true, published: true, published_revision_number: 1 },
      exam: { title: "Final Assessment" },
    },
  });

  assert.equal(state.status, "locked");
  assert.equal(state.primaryAction, null);
  assert.deepEqual(state.reasons, ["Pass the final assessment for Module 1."]);
});

test("API failure surfaces retryable error while preserving overview summary", () => {
  const state = resolveFinalExamCardState({
    overviewFinalExam: {
      status: "available",
      title: "Final Assessment",
      revision_id: 4,
      attempts_remaining: 2,
      reasons: [],
    },
    detailedFinalExam: null,
    statusError: "Network timeout",
  });

  assert.equal(state.showRetry, true);
  assert.equal(state.status, "available");
  assert.equal(state.primaryAction, null);
});

test("no configured exam shows clear unavailable state", () => {
  const state = resolveFinalExamCardState({
    detailedFinalExam: {
      status: "unavailable",
      reason_code: "not_configured",
      eligible: false,
      reasons: ["No final exam is configured for this course."],
      attempts_remaining: null,
      availability: { enabled: false, published: false, published_revision_number: null },
      exam: null,
    },
  });

  assert.equal(state.status, "unavailable");
  assert.equal(state.unavailableReason, "No final exam is configured for this course.");
  assert.equal(state.primaryAction, null);
});

test("refreshed overview updates final exam status after final step completion", () => {
  const before = resolveSidebarFinalExamState({
    status: "locked",
    title: "Final Exam",
    revision_id: 1,
    attempts_remaining: 2,
    reasons: ["Complete the required learning steps in Lesson 2."],
  });
  const after = resolveSidebarFinalExamState({
    status: "available",
    title: "Final Exam",
    revision_id: 1,
    attempts_remaining: 2,
    reasons: [],
  });

  assert.equal(before.interactive, false);
  assert.equal(before.label, "Final exam · Locked");
  assert.equal(after.interactive, true);
  assert.equal(after.label, "Take Final Exam →");
});

test("sidebar and overview stay consistent when exam is unavailable", () => {
  const summary = {
    status: "unavailable",
    title: "Final Exam",
    revision_id: null,
    attempts_remaining: null,
    reasons: ["The course final exam is currently disabled by an administrator."],
  };

  const sidebar = resolveSidebarFinalExamState(summary);
  const overview = resolveFinalExamCardState({ overviewFinalExam: summary });

  assert.equal(sidebar.interactive, false);
  assert.equal(sidebar.label, "Final exam · Unavailable");
  assert.equal(overview.status, "unavailable");
  assert.equal(overview.primaryAction, null);
});

test("video tracking and text-step intersection policies block premature completion", () => {
  assert.equal(resolveManualStepCompletionEvent("video", "youtube"), null);
  assert.equal(resolveManualStepCompletionEvent("video", "cloudflare_stream"), null);
  assert.equal(resolveManualStepCompletionEvent("video", "google_drive"), "video_self_attested");
  assert.equal(TEXT_STEP_INTERSECTION_POLICY.minRatio, 0.75);
  assert.equal(TEXT_STEP_INTERSECTION_POLICY.dwellMs, 900);
});
