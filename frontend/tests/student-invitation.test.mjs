import test from "node:test";
import assert from "node:assert/strict";

import {
  getInvitationStatusMeta,
  isLeadEligibleForInvitation,
} from "../components/admin/admissions/admissions-helpers.mjs";
import {
  buildInvitationAcceptPath,
  clearPendingInvitationRedirect,
  readPendingInvitationRedirect,
  resolveInvitationAcceptanceViewState,
  sanitizeInvitationRedirect,
  savePendingInvitationRedirect,
} from "../components/auth/student-invitation-helpers.mjs";

function makeMemoryStorage() {
  const map = new Map();
  return {
    getItem: (key) => map.get(key) ?? null,
    setItem: (key, value) => map.set(key, String(value)),
    removeItem: (key) => map.delete(key),
  };
}

test("invitation status metadata and lead eligibility cover all states", () => {
  assert.equal(getInvitationStatusMeta("pending").label, "Invitation Pending");
  assert.equal(getInvitationStatusMeta("accepted").label, "Invitation Accepted");
  assert.equal(getInvitationStatusMeta("expired").label, "Invitation Expired");
  assert.equal(getInvitationStatusMeta("cancelled").label, "Invitation Cancelled");

  assert.equal(isLeadEligibleForInvitation("new"), true);
  assert.equal(isLeadEligibleForInvitation("awaiting_payment"), true);
  assert.equal(isLeadEligibleForInvitation("converted"), false);
  assert.equal(isLeadEligibleForInvitation("lost"), false);
  assert.equal(isLeadEligibleForInvitation("invalid"), false);
  assert.equal(isLeadEligibleForInvitation("duplicate"), false);
});

test("invitation redirect token persistence and sanitization across auth redirects", () => {
  const storage = makeMemoryStorage();
  savePendingInvitationRedirect("tok_abc123", storage);
  assert.equal(readPendingInvitationRedirect(storage), "/student-invitations/tok_abc123");

  assert.equal(sanitizeInvitationRedirect("/student-invitations/tok_abc123"), "/student-invitations/tok_abc123");
  assert.equal(sanitizeInvitationRedirect("https://evil.example/steal"), null);
  assert.equal(sanitizeInvitationRedirect("//evil.example"), null);
  assert.equal(buildInvitationAcceptPath("tok_abc123"), "/student-invitations/tok_abc123");

  clearPendingInvitationRedirect(storage);
  assert.equal(readPendingInvitationRedirect(storage), null);
});

test("resolveInvitationAcceptanceViewState handles all acceptance and error states", () => {
  const pendingInv = { status: "pending", email: "student@example.com" };

  assert.equal(resolveInvitationAcceptanceViewState({ loading: true }), "loading");
  assert.equal(resolveInvitationAcceptanceViewState({ loadError: "Not found" }), "not_found_or_invalid");
  assert.equal(resolveInvitationAcceptanceViewState({ invitation: { status: "expired" } }), "expired");
  assert.equal(resolveInvitationAcceptanceViewState({ invitation: { status: "cancelled" } }), "cancelled");
  assert.equal(resolveInvitationAcceptanceViewState({ invitation: { status: "accepted" } }), "already_accepted");
  assert.equal(resolveInvitationAcceptanceViewState({ invitation: pendingInv, user: null }), "auth_required");
  assert.equal(
    resolveInvitationAcceptanceViewState({
      invitation: pendingInv,
      user: { email: "student@example.com", email_verified: false },
    }),
    "email_verification_required"
  );
  assert.equal(
    resolveInvitationAcceptanceViewState({
      invitation: pendingInv,
      user: { email: "other@example.com", email_verified: true },
    }),
    "email_mismatch"
  );
  assert.equal(
    resolveInvitationAcceptanceViewState({
      invitation: pendingInv,
      user: { email: "STUDENT@example.com", email_verified: true },
    }),
    "ready_to_accept"
  );
  assert.equal(
    resolveInvitationAcceptanceViewState({
      invitation: pendingInv,
      acceptResult: { already_accepted: false },
    }),
    "accepted_success"
  );
});
