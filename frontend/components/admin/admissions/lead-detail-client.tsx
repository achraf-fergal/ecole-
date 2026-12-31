"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiCancelLeadStudentInvitation,
  apiCreateLeadActivity,
  apiCreateLeadStudentInvitation,
  apiGetCenterAdminLead,
  apiGetOlderLeadActivities,
  apiResendLeadStudentInvitation,
  apiUpdateCenterAdminLead,
  type CenterAdminLeadDetailResponse,
  type LeadStatus,
} from "@/lib/admin-leads";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { getHandoffStateMeta } from "@/components/admin/students/students-helpers.mjs";
import {
  formatCasablancaDateTime,
  fromCasablancaDateTimeLocal,
  getInvitationStatusMeta,
  getLeadActivityMeta,
  getLeadSourceLabel,
  getLeadStatusMeta,
  getRecommendedLeadAction,
  isFollowUpDue,
  isLeadEligibleForInvitation,
  mergeLeadActivities,
  toCasablancaDateTimeLocal,
} from "./admissions-helpers.mjs";
import LeadStatusBadge from "./lead-status-badge";

function toSafeTelHref(value: string | null): string | null {
  if (!value) return null;

  const normalized = value.trim().replace(/[^\d+]/g, "");

  if (!/^\+?\d{7,15}$/.test(normalized)) {
    return null;
  }

  return `tel:${normalized}`;
}

function toWhatsAppHref(value: string | null): string | null {
  if (!value) return null;

  // Require international phone format.
  // Do not guess a country code from a local number.
  const trimmed = value.trim();

  if (!trimmed.startsWith("+")) {
    return null;
  }

  const digits = trimmed.replace(/\D/g, "");

  if (!/^[1-9]\d{7,14}$/.test(digits)) {
    return null;
  }

  return `https://wa.me/${digits}`;
}
export default function LeadDetailClient({ centerSlug, leadId }: { centerSlug: string; leadId: string }) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [detail, setDetail] = useState<CenterAdminLeadDetailResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const [loadingOlderActivities, setLoadingOlderActivities] = useState(false);
  const [timelineError, setTimelineError] = useState("");
  const [status, setStatus] = useState<LeadStatus>("new");
  const [assignedToUserId, setAssignedToUserId] = useState<string>("");
  const [nextFollowUpAt, setNextFollowUpAt] = useState<string>("");
  const [lostReason, setLostReason] = useState<string>("");
  const [savingUpdate, setSavingUpdate] = useState(false);
  const [saveMessage, setSaveMessage] = useState("");
  const [saveError, setSaveError] = useState("");

  const [noteBody, setNoteBody] = useState("");
  const [savingNote, setSavingNote] = useState(false);
  const [noteError, setNoteError] = useState("");

  const [inviteEmail, setInviteEmail] = useState("");
  const [inviteBusy, setInviteBusy] = useState(false);
  const [inviteMessage, setInviteMessage] = useState("");
  const [inviteError, setInviteError] = useState("");

  useEffect(() => {
    let active = true;
    void apiGetMe()
      .then((currentUser) => {
        if (active) setUser(currentUser);
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Authentication required.");
      })
      .finally(() => {
        if (active) setAuthResolved(true);
      });
    return () => {
      active = false;
    };
  }, []);

  const canManage = Boolean(
    user && hasCenterRole(user.centers.find((center) => center.slug === centerSlug), "center_admin")
  );

  const syncForm = useCallback((payload: CenterAdminLeadDetailResponse) => {
    setDetail(payload);
    setStatus(payload.lead.status);
    setAssignedToUserId(payload.lead.assigned_to ? String(payload.lead.assigned_to.id) : "");
    setNextFollowUpAt(toCasablancaDateTimeLocal(payload.lead.next_follow_up_at));
    setLostReason(payload.lead.lost_reason ?? "");
    setInviteEmail(payload.lead.latest_invitation?.email ?? payload.lead.email ?? "");
  }, []);
  async function handleLoadOlderActivities() {
    const activities = detail?.lead.activities ?? [];
  
    const oldestActivity =
      activities[activities.length - 1];
  
    if (!oldestActivity || loadingOlderActivities) {
      return;
    }
  
    setLoadingOlderActivities(true);
    setTimelineError("");
  
    try {
      const page = await apiGetOlderLeadActivities(
        centerSlug,
        leadId,
        {
          id: oldestActivity.id,
          created_at: oldestActivity.created_at,
        }
      );
  
      setDetail((previous) => {
        if (!previous) return previous;

        return {
          ...previous,
          lead: {
            ...previous.lead,
            activities: mergeLeadActivities(previous.lead.activities, page.data),
            activities_has_more: page.has_more,
          },
        };
      });
    } catch (reason: unknown) {
      setTimelineError(
        reason instanceof Error
          ? reason.message
          : "Could not load older activities."
      );
    } finally {
      setLoadingOlderActivities(false);
    }
  }
  const loadDetail = useCallback(async () => {
    setIsLoading(true);
    setError("");
    try {
      const response = await apiGetCenterAdminLead(centerSlug, leadId);
      syncForm(response);
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : "Failed to load lead details.");
    } finally {
      setIsLoading(false);
    }
  }, [centerSlug, leadId, syncForm]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) {
      return;
    }
    const timer = window.setTimeout(() => {
      void loadDetail();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [authResolved, canManage, loadDetail, user]);

  async function handleSaveUpdate(event: React.FormEvent) {
    event.preventDefault();
    setSavingUpdate(true);
    setSaveError("");
    setSaveMessage("");
    try {
      const original = detail?.lead;
      if (!original) return;

      const payload: Parameters<typeof apiUpdateCenterAdminLead>[2] = {};
      const nextAssignee = assignedToUserId ? Number(assignedToUserId) : null;
      const originalAssignee = original.assigned_to?.id ?? null;
      const nextLostReason = status === "lost" ? lostReason.trim() || null : null;

      if (status !== original.status) payload.status = status;
      if (nextAssignee !== originalAssignee) payload.assigned_to_user_id = nextAssignee;
      if (nextFollowUpAt !== toCasablancaDateTimeLocal(original.next_follow_up_at)) {
        if (nextFollowUpAt) {
          const parsedIso = fromCasablancaDateTimeLocal(nextFollowUpAt);
          if (!parsedIso) {
            setSaveError("Please enter a valid follow-up date and time in Africa/Casablanca.");
            return;
          }
          payload.next_follow_up_at = parsedIso;
        } else {
          payload.next_follow_up_at = null;
        }
      }
      if (nextLostReason !== original.lost_reason) payload.lost_reason = nextLostReason;

      if (Object.keys(payload).length === 0) {
        setSaveMessage("No changes to save.");
        return;
      }

      const response = await apiUpdateCenterAdminLead(centerSlug, leadId, payload);
      syncForm(response);
      setSaveMessage("Lead updated.");
    } catch (reason: unknown) {
      setSaveError(reason instanceof Error ? reason.message : "Could not update lead.");
    } finally {
      setSavingUpdate(false);
    }
  }

  async function handleAddNote(event: React.FormEvent) {
    event.preventDefault();
    const trimmed = noteBody.trim();
    if (!trimmed) {
      setNoteError("Please enter a note.");
      return;
    }
    setSavingNote(true);
    setNoteError("");
    try {
      const { activity } = await apiCreateLeadActivity(centerSlug, leadId, trimmed);
      setNoteBody("");
      setDetail((prev) =>
        prev
          ? {
              ...prev,
              lead: {
                ...prev.lead,
                activities: mergeLeadActivities([activity], prev.lead.activities).slice(0, 50),
                activities_has_more: prev.lead.activities_has_more || prev.lead.activities.length >= 50,
                activities_count: prev.lead.activities_count + 1,
              },
            }
          : prev
      );
    } catch (reason: unknown) {
      setNoteError(reason instanceof Error ? reason.message : "Could not add internal note.");
    } finally {
      setSavingNote(false);
    }
  }

  async function handleInviteAction(action: "create" | "resend" | "cancel") {
    setInviteBusy(true);
    setInviteError("");
    setInviteMessage("");
    try {
      if (action === "create") {
        const res = await apiCreateLeadStudentInvitation(centerSlug, leadId, inviteEmail.trim() || undefined);
        if (res.delivery_status === "failed") {
          setInviteError(res.delivery_error ?? "Invitation saved, but email delivery failed. Use Resend to try again.");
        } else {
          setInviteMessage("Student invitation sent.");
        }
      } else if (action === "resend") {
        const res = await apiResendLeadStudentInvitation(centerSlug, leadId, inviteEmail.trim() || undefined);
        if (res.delivery_status === "failed") {
          setInviteError(res.delivery_error ?? "Invitation saved, but email delivery failed. Use Resend to try again.");
        } else {
          setInviteMessage("Student invitation resent. Previous pending link invalidated.");
        }
      } else {
        await apiCancelLeadStudentInvitation(centerSlug, leadId);
        setInviteMessage("Student invitation cancelled.");
      }
      await loadDetail();
    } catch (reason: unknown) {
      setInviteError(reason instanceof Error ? reason.message : "Could not process student invitation.");
      await loadDetail().catch(() => undefined);
    } finally {
      setInviteBusy(false);
    }
  }

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading lead details…
      </div>
    );
  }

  if (!user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-slate-50 p-6">
        <div className="max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-lg font-black text-[#102b4c]">Sign in required</h1>
          <Link href="/login" className="mt-5 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white">
            Go to login
          </Link>
        </div>
      </main>
    );
  }

  const lead = detail?.lead ?? null;
  const phoneHref = lead
  ? toSafeTelHref(lead.phone)
  : null;

const whatsappHref = lead
  ? toWhatsAppHref(lead.phone)
  : null;
  const selectableStatuses = lead
    ? Array.from(new Set([lead.status, ...lead.allowed_transitions])).filter((item) => item !== "converted" || item === lead.status)
    : [];
  const recommendedAction = getRecommendedLeadAction(lead);
  const followUpDue = lead ? isFollowUpDue(lead.next_follow_up_at, lead.status) : false;

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/admissions`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Admissions access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">Only active center administrators can view lead details.</p>
        </section>
      ) : isLoading ? (
        <div className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">
          Loading lead details…
        </div>
      ) : error || !lead ? (
        <section role="alert" className="rounded-2xl border border-rose-200 bg-white p-6 text-sm text-rose-800">
          <p>{error || "Lead not found."}</p>
          <div className="mt-4 flex gap-3">
            <button type="button" onClick={() => void loadDetail()} className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white">
              Retry
            </button>
            <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`} className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-700">
              Back to Admissions
            </Link>
          </div>
        </section>
      ) : (
        <div className="space-y-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <Link
              href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`}
              className="text-sm font-bold text-[#0e8988] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
            >
              ← Back to Admissions Inbox
            </Link>
            <LeadStatusBadge status={lead.status} />
          </div>

          {/* Compact Lead Record Header */}
          <section
            aria-labelledby="lead-record-heading"
            className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:p-6"
          >
            <div className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-[#0e8988]">
                  <span>Lead #{lead.id}</span>
                  <span aria-hidden="true">·</span>
                  <span>{getLeadSourceLabel(lead.source)}</span>
                </div>
                <h1 id="lead-record-heading" className="mt-1 break-words text-2xl font-black text-[#102b4c]">
                  {lead.name}
                </h1>
                <p className="mt-1 text-xs text-slate-600">
                  Requested: <strong className="text-slate-800">{lead.course ? `${lead.course.title} (${lead.course.status})` : "General inquiry"}</strong>
                </p>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                {phoneHref && (
                  <a
                    href={phoneHref}
                    aria-label={`Call ${lead.name}`}
                    className="inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-bold text-[#0e8988] hover:bg-teal-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                  >
                    Call
                  </a>
                )}
                {whatsappHref && (
                  <a
                    href={whatsappHref}
                    target="_blank"
                    rel="noopener noreferrer"
                    aria-label={`Open WhatsApp for ${lead.name}`}
                    className="inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-bold text-emerald-700 hover:bg-emerald-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                  >
                    WhatsApp
                  </a>
                )}
                {lead.email && (
                  <a
                    href={`mailto:${lead.email}`}
                    aria-label={`Send email to ${lead.name}`}
                    className="inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-bold text-[#0e8988] hover:bg-teal-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                  >
                    Email
                  </a>
                )}
                {followUpDue && (
                  <span className="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-bold text-amber-900">
                    Follow-up due
                  </span>
                )}
              </div>
            </div>

            <dl className="mt-4 grid gap-3 border-t border-slate-100 pt-4 text-xs sm:grid-cols-2 lg:grid-cols-4">
              <div>
                <dt className="font-bold text-slate-500 uppercase">Assigned Staff</dt>
                <dd className="mt-0.5 font-semibold text-slate-800">{lead.assigned_to?.name ?? "Unassigned"}</dd>
              </div>
              <div>
                <dt className="font-bold text-slate-500 uppercase">Created</dt>
                <dd className="mt-0.5 font-semibold text-slate-800">
                  <time dateTime={lead.created_at}>{formatCasablancaDateTime(lead.created_at)}</time>
                </dd>
              </div>
              <div>
                <dt className="font-bold text-slate-500 uppercase">Next Follow-Up (Casablanca)</dt>
                <dd className="mt-0.5 font-semibold text-slate-800">
                  {lead.next_follow_up_at ? (
                    <time dateTime={lead.next_follow_up_at}>{formatCasablancaDateTime(lead.next_follow_up_at)}</time>
                  ) : (
                    "Not scheduled"
                  )}
                </dd>
              </div>
              <div>
                <dt className="font-bold text-slate-500 uppercase">Preferred Contact</dt>
                <dd className="mt-0.5 font-semibold capitalize text-slate-800">{lead.preferred_contact_method || "—"}</dd>
              </div>
            </dl>

            {recommendedAction && (
              <div className="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs">
                <div>
                  <span className="font-extrabold text-[#092443]">Next step: {recommendedAction.label}</span>
                  <span className="ml-2 text-slate-600">{recommendedAction.description}</span>
                </div>
              </div>
            )}
          </section>

          <div className="grid gap-6 lg:grid-cols-3">
            {/* Left column: Contact details + original message + notes + timeline */}
            <div className="min-w-0 space-y-6 lg:col-span-2">
              <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <h2 className="text-base font-black text-[#102b4c]">Contact & Request Details</h2>
                <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                  <div className="min-w-0">
                    <dt className="text-xs font-bold text-slate-500">Phone</dt>
                    <dd className="mt-1 break-words font-semibold text-slate-800">
                      {lead.phone || <span className="font-normal text-slate-400">Not provided</span>}
                    </dd>
                  </div>
                  <div className="min-w-0">
                    <dt className="text-xs font-bold text-slate-500">Email</dt>
                    <dd className="mt-1 break-all font-semibold text-slate-800">
                      {lead.email || <span className="font-normal text-slate-400">Not provided</span>}
                    </dd>
                  </div>
                </dl>

                <div className="mt-5 border-t border-slate-100 pt-5">
                  <h3 className="text-xs font-bold uppercase tracking-wider text-slate-500">Original request message</h3>
                  <p className="mt-2 whitespace-pre-wrap break-words rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-700">
                    {lead.message || "No message provided."}
                  </p>
                </div>
              </section>

              {/* Internal note form */}
              <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <h2 className="text-base font-black text-[#102b4c]">Internal Notes</h2>
                <form onSubmit={(event) => void handleAddNote(event)} className="mt-3 space-y-3">
                  <div>
                    <label htmlFor="lead-note-body" className="block text-xs font-bold text-slate-600">
                      Add internal note
                    </label>
                    <textarea
                      id="lead-note-body"
                      rows={3}
                      value={noteBody}
                      onChange={(event) => setNoteBody(event.target.value)}
                      placeholder="Add a call summary, follow-up outcome, or internal note…"
                      className="mt-1 w-full rounded-xl border border-slate-200 p-3 text-sm focus:border-[#0e8988] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                    />
                  </div>
                  {noteError && <p role="alert" className="text-xs font-semibold text-rose-700">{noteError}</p>}
                  <button
                    type="submit"
                    disabled={savingNote}
                    className="rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-bold text-white hover:bg-[#0b7271] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] disabled:opacity-50"
                  >
                    {savingNote ? "Saving note…" : "Add internal note"}
                  </button>
                </form>
              </section>

              {/* Activity timeline */}
              <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-base font-black text-[#102b4c]">Activity Timeline</h2>
                  <span className="text-xs font-semibold text-slate-500">
                    {lead.activities_count} {lead.activities_count === 1 ? "event" : "events"}
                  </span>
                </div>
                {lead.activities.length === 0 ? (
                  <p className="mt-3 rounded-xl border border-dashed border-slate-200 p-5 text-center text-sm text-slate-500">
                    No internal activities recorded yet.
                  </p>
                ) : (
                  <ol className="mt-4 space-y-3">
                    {lead.activities.map((activity) => {
                      const meta = getLeadActivityMeta(activity);
                      return (
                        <li key={activity.id} className="rounded-xl border border-slate-100 bg-slate-50 p-4">
                          <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div className="flex flex-wrap items-center gap-2">
                              <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${meta.badgeClass}`}>
                                {meta.label}
                              </span>
                              <span className="font-bold text-[#102b4c]">
                                {activity.actor?.name ?? "System"}
                              </span>
                            </div>
                            <time dateTime={activity.created_at} className="text-slate-500">
                              {formatCasablancaDateTime(activity.created_at)}
                            </time>
                          </div>
                          {meta.detailText && (
                            <p className="mt-2 whitespace-pre-wrap break-words text-sm text-slate-700">
                              {meta.detailText}
                            </p>
                          )}
                        </li>
                      );
                    })}
                  </ol>
                )}
                {timelineError && (
                  <div role="alert" className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
                    <span>{timelineError}</span>
                    <button
                      type="button"
                      onClick={() => void handleLoadOlderActivities()}
                      className="font-bold underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-700"
                    >
                      Retry
                    </button>
                  </div>
                )}
                {lead.activities_has_more && (
                  <div className="mt-5 flex justify-center">
                    <button
                      type="button"
                      onClick={() => void handleLoadOlderActivities()}
                      disabled={loadingOlderActivities}
                      className="rounded-xl border border-slate-200 px-5 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] disabled:opacity-50"
                    >
                      {loadingOlderActivities ? "Loading older activities…" : "Load older activities"}
                    </button>
                  </div>
                )}
              </section>
            </div>

            {/* Right column: Student Invitation + Workflow controls */}
            <aside className="space-y-6">
              <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <div className="flex items-center justify-between gap-2">
                  <h2 className="text-base font-black text-[#102b4c]">Student Invitation</h2>
                  {lead.latest_invitation && (
                    <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${getInvitationStatusMeta(lead.latest_invitation.status).badgeClass}`}>
                      {getInvitationStatusMeta(lead.latest_invitation.status).label}
                    </span>
                  )}
                </div>

                {lead.status === "converted" ? (
                  <div className="mt-3 space-y-3">
                    <div className="space-y-1.5 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs text-emerald-900">
                      <p className="font-bold">Student identity converted</p>
                      {lead.converted_student && (
                        <p>
                          Student ID: <span className="font-bold">{lead.converted_student.student_code}</span>
                          {lead.converted_student.user ? ` · ${lead.converted_student.user.name}` : ""}
                        </p>
                      )}
                      <p>
                        {lead.latest_invitation?.accepted_at
                          ? `Accepted on ${formatCasablancaDateTime(lead.latest_invitation.accepted_at)}.`
                          : "Lead has been converted to a student profile."}
                      </p>
                    </div>

                    {lead.enrollment_handoff && (
                      <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="font-bold text-slate-700">Course enrollment handoff</span>
                          <span className={`inline-flex rounded-full border px-2 py-0.5 text-[10px] font-bold ${getHandoffStateMeta(lead.enrollment_handoff.state).badgeClass}`}>
                            {getHandoffStateMeta(lead.enrollment_handoff.state).label}
                          </span>
                        </div>

                        {lead.enrollment_handoff.active_enrollment ? (
                          <p className="text-slate-600">
                            {lead.enrollment_handoff.learning_access_active
                              ? "Learning access is active."
                              : "Enrollment recorded; learning access depends on course publication."}
                            {lead.enrollment_handoff.active_enrollment.cohort
                              ? ` Group: ${lead.enrollment_handoff.active_enrollment.cohort.name}.`
                              : ""}
                          </p>
                        ) : (
                          <p className="text-slate-600">
                            Not enrolled yet. Course enrollment and learning access are activated from Students management.
                          </p>
                        )}

                        {lead.converted_student && (
                          <Link
                            href={`/admin/centers/${encodeURIComponent(centerSlug)}/students?student=${lead.converted_student.id}${lead.course ? `&course=${lead.course.id}` : ""}`}
                            className="mt-1 inline-flex rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                          >
                            {lead.enrollment_handoff.state === "active_enrollment"
                              ? "View Student Enrollments →"
                              : "Manage Student & Enroll →"}
                          </Link>
                        )}
                      </div>
                    )}
                  </div>
                ) : !isLeadEligibleForInvitation(lead.status) ? (
                  <p className="mt-3 text-xs text-slate-500">
                    Leads marked as {getLeadStatusMeta(lead.status).label.toLowerCase()} cannot be invited until reopened.
                  </p>
                ) : (
                  <div className="mt-4 space-y-3">
                    {lead.latest_invitation && (
                      <div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
                        <p>
                          Invited email: <span className="font-bold text-slate-800">{lead.latest_invitation.email}</span>
                        </p>
                        <p className="mt-1">
                          {lead.latest_invitation.status === "pending"
                            ? `Expires ${formatCasablancaDateTime(lead.latest_invitation.expires_at)}`
                            : lead.latest_invitation.status === "cancelled"
                              ? `Cancelled ${formatCasablancaDateTime(lead.latest_invitation.cancelled_at)}`
                              : `Expired ${formatCasablancaDateTime(lead.latest_invitation.expires_at)}`}
                        </p>
                        {lead.latest_invitation.delivery_status === "failed" && (
                          <p className="mt-1.5 font-semibold text-rose-700">
                            Email delivery failed: {lead.latest_invitation.email_error || "Use Resend to try again."}
                          </p>
                        )}
                      </div>
                    )}

                    <div>
                      <label htmlFor="invite-email" className="block text-xs font-bold text-slate-600">
                        Invitation email {!lead.email && <span className="text-rose-600">*</span>}
                      </label>
                      <input
                        id="invite-email"
                        type="email"
                        value={inviteEmail}
                        onChange={(event) => setInviteEmail(event.target.value)}
                        placeholder="student@example.com"
                        className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-[#0e8988] focus:outline-none"
                      />
                    </div>

                    {inviteError && <p role="alert" className="text-xs font-semibold text-rose-700">{inviteError}</p>}
                    {inviteMessage && <p role="status" className="text-xs font-semibold text-emerald-700">{inviteMessage}</p>}

                    <div className="flex flex-wrap gap-2">
                      {(!lead.latest_invitation || lead.latest_invitation.status !== "pending") && (
                        <button
                          type="button"
                          disabled={inviteBusy}
                          onClick={() => void handleInviteAction(lead.latest_invitation ? "resend" : "create")}
                          className="rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-bold text-white hover:bg-[#0b7271] disabled:opacity-50"
                        >
                          {inviteBusy ? "Sending…" : lead.latest_invitation ? "Resend" : "Invite Student"}
                        </button>
                      )}

                      {lead.latest_invitation?.status === "pending" && (
                        <>
                          <button
                            type="button"
                            disabled={inviteBusy}
                            onClick={() => void handleInviteAction("resend")}
                            className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64] disabled:opacity-50"
                          >
                            {inviteBusy ? "Working…" : "Resend"}
                          </button>
                          <button
                            type="button"
                            disabled={inviteBusy}
                            onClick={() => void handleInviteAction("cancel")}
                            className="rounded-xl border border-rose-200 px-4 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                          >
                            Cancel
                          </button>
                        </>
                      )}
                    </div>
                  </div>
                )}
              </section>

              <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
                <h2 className="text-base font-black text-[#102b4c]">Lead Management</h2>
                <form onSubmit={(event) => void handleSaveUpdate(event)} className="mt-4 space-y-4">
                  <div>
                    <label htmlFor="lead-status" className="block text-xs font-bold text-slate-600">
                      Status
                    </label>
                    <select
                      id="lead-status"
                      value={status}
                      disabled={lead.status === "converted"}
                      onChange={(event) => setStatus(event.target.value as LeadStatus)}
                      className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm disabled:bg-slate-100"
                    >
                      {selectableStatuses.map((item) => (
                        <option key={item} value={item}>
                          {getLeadStatusMeta(item).label}
                        </option>
                      ))}
                    </select>
                  </div>

                  <div>
                    <label htmlFor="lead-assignee" className="block text-xs font-bold text-slate-600">
                      Assigned staff
                    </label>
                    <select
                      id="lead-assignee"
                      value={assignedToUserId}
                      onChange={(event) => setAssignedToUserId(event.target.value)}
                      className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">Unassigned</option>
                      {(detail?.staff_options ?? []).map((member) => (
                        <option key={member.id} value={String(member.id)}>
                          {member.name}
                        </option>
                      ))}
                    </select>
                  </div>

                  <div>
                    <label htmlFor="lead-follow-up" className="block text-xs font-bold text-slate-600">
                      Next follow-up (Africa/Casablanca) {status === "follow_up" && <span className="text-rose-600">*</span>}
                    </label>
                    <input
                      id="lead-follow-up"
                      type="datetime-local"
                      value={nextFollowUpAt}
                      onChange={(event) => setNextFollowUpAt(event.target.value)}
                      className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-[#0e8988] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                    />
                  </div>

                  {status === "lost" && (
                    <div>
                      <label htmlFor="lead-lost-reason" className="block text-xs font-bold text-slate-600">
                        Lost reason <span className="text-rose-600">*</span>
                      </label>
                      <input
                        id="lead-lost-reason"
                        type="text"
                        value={lostReason}
                        onChange={(event) => setLostReason(event.target.value)}
                        placeholder="Why was this lead lost?"
                        className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm"
                      />
                    </div>
                  )}

                  {saveError && <p role="alert" className="text-xs font-semibold text-rose-700">{saveError}</p>}
                  {saveMessage && <p role="status" className="text-xs font-semibold text-emerald-700">{saveMessage}</p>}

                  <button
                    type="submit"
                    disabled={savingUpdate}
                    className="w-full rounded-xl bg-[#092443] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#123b64] disabled:opacity-50"
                  >
                    {savingUpdate ? "Saving…" : "Save changes"}
                  </button>
                </form>
              </section>
            </aside>
          </div>
        </div>
      )}
    </DashboardLayout>
  );
}
