"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";

import AuthCard from "@/components/auth/auth-card";
import { apiGetMe, apiLogout, apiResendVerification, type AuthUser } from "@/lib/auth";
import {
  apiAcceptStudentInvitation,
  apiGetStudentInvitation,
  type AcceptStudentInvitationResponse,
  type StudentInvitationPreview,
} from "@/lib/student-invitations";
import {
  buildInvitationAcceptPath,
  clearPendingInvitationRedirect,
  resolveInvitationAcceptanceViewState,
  savePendingInvitationRedirect,
} from "./student-invitation-helpers.mjs";

export default function StudentInvitationAcceptClient({ token }: { token: string }) {
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [invitation, setInvitation] = useState<StudentInvitationPreview | null>(null);
  const [user, setUser] = useState<AuthUser | null>(null);
  const [acceptResult, setAcceptResult] = useState<AcceptStudentInvitationResponse | null>(null);
  const [accepting, setAccepting] = useState(false);
  const [acceptError, setAcceptError] = useState("");
  const [resendingVerification, setResendingVerification] = useState(false);
  const [verificationMessage, setVerificationMessage] = useState("");

  const redirectPath = buildInvitationAcceptPath(token);

  const loadState = useCallback(async () => {
    setLoading(true);
    setLoadError("");
    try {
      const [inv, currentUser] = await Promise.all([
        apiGetStudentInvitation(token),
        apiGetMe().catch(() => null),
      ]);
      setInvitation(inv);
      setUser(currentUser);
      if (inv.status === "pending" && typeof window !== "undefined") {
        savePendingInvitationRedirect(token, window.sessionStorage);
      }
    } catch (reason: unknown) {
      setLoadError(reason instanceof Error ? reason.message : "Invalid invitation link.");
    } finally {
      setLoading(false);
    }
  }, [token]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void loadState();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [loadState]);

  async function handleAccept() {
    setAccepting(true);
    setAcceptError("");
    try {
      const result = await apiAcceptStudentInvitation(token);
      setAcceptResult(result);
      if (typeof window !== "undefined") {
        clearPendingInvitationRedirect(window.sessionStorage);
      }
    } catch (reason: unknown) {
      setAcceptError(reason instanceof Error ? reason.message : "Could not accept this invitation.");
    } finally {
      setAccepting(false);
    }
  }

  async function handleResendVerification() {
    setResendingVerification(true);
    setVerificationMessage("");
    try {
      const msg = await apiResendVerification();
      setVerificationMessage(msg);
    } catch (reason: unknown) {
      setVerificationMessage(reason instanceof Error ? reason.message : "Could not send verification email.");
    } finally {
      setResendingVerification(false);
    }
  }

  async function handleSwitchAccount() {
    await apiLogout().catch(() => undefined);
    setUser(null);
  }

  const viewState = resolveInvitationAcceptanceViewState({
    loading,
    loadError,
    invitation,
    user,
    acceptResult,
  });

  if (viewState === "loading") {
    return (
      <AuthCard eyebrow="STUDENT INVITATION" title="Checking invitation" description="Please wait a moment…">
        <p className="py-6 text-center text-sm text-slate-500">Loading invitation details…</p>
      </AuthCard>
    );
  }

  if (viewState === "not_found_or_invalid") {
    return (
      <AuthCard eyebrow="STUDENT INVITATION" title="Invitation unavailable" description="We could not verify this invitation link.">
        <p role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
          {loadError || "This student invitation link is invalid."}
        </p>
        <Link href="/courses" className="mt-5 inline-flex w-full items-center justify-center rounded-xl bg-[#092443] px-5 py-3 text-sm font-bold text-white">
          Browse courses
        </Link>
      </AuthCard>
    );
  }

  if (viewState === "expired" || viewState === "cancelled") {
    return (
      <AuthCard
        eyebrow="STUDENT INVITATION"
        title={viewState === "expired" ? "Invitation expired" : "Invitation cancelled"}
        description={invitation?.center?.name ? `Invitation from ${invitation.center.name}` : undefined}
      >
        <p className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
          {viewState === "expired"
            ? "This invitation has expired. Please contact the learning center to request a new invitation."
            : "This invitation has been cancelled by the learning center."}
        </p>
        <Link href="/courses" className="mt-5 inline-flex w-full items-center justify-center rounded-xl border border-slate-200 px-5 py-3 text-sm font-bold text-[#102b4c]">
          Back to courses
        </Link>
      </AuthCard>
    );
  }

  if (viewState === "accepted_success" || viewState === "already_accepted") {
    const centerName = acceptResult?.invitation.center?.name ?? invitation?.center?.name ?? "the learning center";
    return (
      <AuthCard
        eyebrow="STUDENT INVITATION"
        title={viewState === "already_accepted" ? "Invitation already accepted" : "Student account activated"}
        description={`Your student identity for ${centerName} is ready.`}
      >
        <div className="space-y-4">
          <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
            <p className="font-bold">
              {viewState === "already_accepted"
                ? "This invitation has already been accepted."
                : "Your student profile has been created."}
            </p>
            {acceptResult?.student_profile.student_code && (
              <p className="mt-1 text-xs">Student ID: {acceptResult.student_profile.student_code}</p>
            )}
            <p className="mt-2 text-xs text-emerald-800/90">
              Course enrollment is handled separately by the center once registration and payment are finalized.
            </p>
          </div>
          <Link href="/my-learning" className="inline-flex w-full items-center justify-center rounded-xl bg-[#092443] px-5 py-3 text-sm font-bold text-white">
            Go to My Learning
          </Link>
        </div>
      </AuthCard>
    );
  }

  return (
    <AuthCard
      eyebrow="STUDENT INVITATION"
      title={`Join ${invitation?.center?.name ?? "Learning Center"}`}
      description="Verify your email ownership and accept this student invitation."
    >
      <div className="space-y-4">
        <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600">
          <p>
            Invited email: <span className="font-bold text-[#102b4c]">{invitation?.email}</span>
          </p>
          {invitation?.requested_course && (
            <p className="mt-1">
              Requested course: <span className="font-semibold text-slate-800">{invitation.requested_course.title}</span>
            </p>
          )}
        </div>

        {viewState === "auth_required" && (
          <div className="space-y-3">
            <p className="text-sm text-slate-600">
              Sign in with <span className="font-bold">{invitation?.email}</span> or create a new account with that email to accept.
            </p>
            <Link
              href={`/login?redirect=${encodeURIComponent(redirectPath)}`}
              className="inline-flex w-full items-center justify-center rounded-xl bg-[#092443] px-5 py-3 text-sm font-bold text-white"
            >
              Sign in to accept
            </Link>
            <Link
              href={`/register?redirect=${encodeURIComponent(redirectPath)}${invitation?.email ? `&email=${encodeURIComponent(invitation.email)}` : ""}`}
              className="inline-flex w-full items-center justify-center rounded-xl border border-slate-200 px-5 py-3 text-sm font-bold text-[#102b4c]"
            >
              Create account
            </Link>
          </div>
        )}

        {viewState === "email_verification_required" && (
          <div className="space-y-3">
            <p className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
              Please verify your email address (<span className="font-bold">{user?.email}</span>) before accepting this invitation.
            </p>
            {verificationMessage && <p className="text-xs font-semibold text-[#0e8988]">{verificationMessage}</p>}
            <button
              type="button"
              disabled={resendingVerification}
              onClick={() => void handleResendVerification()}
              className="w-full rounded-xl bg-[#0e8988] px-5 py-3 text-sm font-bold text-white disabled:opacity-50"
            >
              {resendingVerification ? "Sending…" : "Resend verification email"}
            </button>
            <button
              type="button"
              onClick={() => void loadState()}
              className="w-full rounded-xl border border-slate-200 px-5 py-2.5 text-xs font-bold text-slate-700"
            >
              I verified my email — refresh
            </button>
          </div>
        )}

        {viewState === "email_mismatch" && (
          <div className="space-y-3">
            <p role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
              You are signed in as <span className="font-bold">{user?.email}</span>, but this invitation was sent to{" "}
              <span className="font-bold">{invitation?.email}</span>.
            </p>
            <button
              type="button"
              onClick={() => void handleSwitchAccount()}
              className="w-full rounded-xl bg-[#092443] px-5 py-3 text-sm font-bold text-white"
            >
              Sign out and switch account
            </button>
          </div>
        )}

        {viewState === "ready_to_accept" && (
          <div className="space-y-3">
            {acceptError && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-xs font-semibold text-rose-800">{acceptError}</p>}
            <button
              type="button"
              disabled={accepting}
              onClick={() => void handleAccept()}
              className="w-full rounded-xl bg-[#0e8988] px-5 py-3 text-sm font-bold text-white hover:bg-[#0b7271] disabled:opacity-50"
            >
              {accepting ? "Accepting invitation…" : "Accept Student Invitation"}
            </button>
          </div>
        )}
      </div>
    </AuthCard>
  );
}
