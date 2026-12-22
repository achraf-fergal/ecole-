export const INVITATION_REDIRECT_STORAGE_KEY = "pending_student_invitation_redirect";

export function buildInvitationAcceptPath(token) {
  return `/student-invitations/${encodeURIComponent(String(token || "").trim())}`;
}

export function sanitizeInvitationRedirect(raw) {
  if (typeof raw !== "string") return null;
  if (!raw.startsWith("/student-invitations/") || raw.startsWith("//") || raw.includes("\\")) {
    return null;
  }
  return raw;
}

export function savePendingInvitationRedirect(token, storage) {
  if (!storage || !token) return;
  try {
    storage.setItem(INVITATION_REDIRECT_STORAGE_KEY, buildInvitationAcceptPath(token));
  } catch {
    // Ignore storage errors in restricted environments.
  }
}

export function readPendingInvitationRedirect(storage) {
  if (!storage) return null;
  try {
    return sanitizeInvitationRedirect(storage.getItem(INVITATION_REDIRECT_STORAGE_KEY));
  } catch {
    return null;
  }
}

export function clearPendingInvitationRedirect(storage) {
  if (!storage) return;
  try {
    storage.removeItem(INVITATION_REDIRECT_STORAGE_KEY);
  } catch {
    // Ignore storage errors.
  }
}

export function normalizeEmail(email) {
  return typeof email === "string" ? email.trim().toLowerCase() : "";
}

export function resolveInvitationAcceptanceViewState({
  loading = false,
  loadError = "",
  invitation = null,
  user = null,
  acceptResult = null,
} = {}) {
  if (loading) {
    return "loading";
  }

  if (acceptResult) {
    return acceptResult.already_accepted ? "already_accepted" : "accepted_success";
  }

  if (loadError || !invitation) {
    return "not_found_or_invalid";
  }

  if (invitation.status === "accepted") {
    return "already_accepted";
  }

  if (invitation.status === "cancelled") {
    return "cancelled";
  }

  if (invitation.status === "expired") {
    return "expired";
  }

  if (!user) {
    return "auth_required";
  }

  if (!user.email_verified) {
    return "email_verification_required";
  }

  if (normalizeEmail(user.email) !== normalizeEmail(invitation.email)) {
    return "email_mismatch";
  }

  return "ready_to_accept";
}
