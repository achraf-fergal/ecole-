"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import AssistantConversationInbox from "@/components/admin/assistant/assistant-conversation-inbox";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe } from "@/lib/auth";
import {
  apiCreateAssistantFaq,
  apiDeleteAssistantFaq,
  apiGetAssistantMetrics,
  apiGetAssistantFaqs,
  apiPublishAllAssistantFaqs,
  apiReindexAssistantFaqs,
  apiGetWhatsAppChannel,
  apiSaveWhatsAppChannel,
  apiRegisterWhatsAppPhoneNumber,
  apiSetAssistantFaqPublished,
  apiUpdateAssistantFaq,
  apiVerifyWhatsAppChannel,
  apiSubscribeAndVerifyWhatsAppWaba,
  apiConfirmWhatsAppWebhookSetup,
  type CenterFaq,
  type AssistantMetrics,
  type CenterWhatsAppChannel,
} from "@/lib/admin-assistant";

const emptyFaq = {
  locale: "en",
  category: "",
  question: "",
  answer: "",
  keywords: "",
};

export default function AssistantManagementClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const [user, setUser] = useState<import('@/lib/auth').AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [faqs, setFaqs] = useState<CenterFaq[]>([]);
  const [metrics, setMetrics] = useState<AssistantMetrics | null>(null);
  const [form, setForm] = useState(emptyFaq);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [channel, setChannel] = useState<CenterWhatsAppChannel | null>(null);
  const [wabaId, setWabaId] = useState("");
  const [phoneNumberId, setPhoneNumberId] = useState("");
  const [displayPhoneNumber, setDisplayPhoneNumber] = useState("");
  const [accessToken, setAccessToken] = useState("");
  const [registrationPin, setRegistrationPin] = useState("");
  const [registeringChannel, setRegisteringChannel] = useState(false);
  const [loading, setLoading] = useState(true);
  const [savingFaq, setSavingFaq] = useState(false);
  const [publishingAllFaqs, setPublishingAllFaqs] = useState(false);
  const [reindexingFaqs, setReindexingFaqs] = useState(false);
  const [deletingFaqId, setDeletingFaqId] = useState<number | null>(null);
  const [savingChannel, setSavingChannel] = useState(false);
  const [verifyingChannel, setVerifyingChannel] = useState(false);
  const [verifyingSubscription, setVerifyingSubscription] = useState(false);
  const [confirmingWebhookSetup, setConfirmingWebhookSetup] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const canManage = Boolean(
    user && hasCenterRole(user.centers.find((center) => center.slug === centerSlug), "center_admin")
  );

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [faqRows, channelData, metricsData] = await Promise.all([
        apiGetAssistantFaqs(centerSlug),
        apiGetWhatsAppChannel(centerSlug),
        apiGetAssistantMetrics(centerSlug),
      ]);
      setFaqs(faqRows);
      setChannel(channelData);
      setMetrics(metricsData);
      setWabaId(channelData?.waba_id ?? "");
      setPhoneNumberId(channelData?.phone_number_id ?? "");
      setDisplayPhoneNumber(channelData?.display_phone_number ?? "");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to load assistant settings.");
    } finally {
      setLoading(false);
    }
  }, [centerSlug]);

  useEffect(() => {
    let active = true;

    void apiGetMe()
      .then((currentUser) => {
        if (!active) return;

        if (!currentUser) {
          setError("Unauthenticated. Please sign in again.");
          return;
        }

        setUser(currentUser);

        const center = currentUser.centers.find((item) => item.slug === centerSlug);
        if (hasCenterRole(center, "center_admin")) {
          void load();
        }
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
  }, [centerSlug, load]);

  function editFaq(faq: CenterFaq) {
    setEditingId(faq.id);
    setForm({
      locale: faq.locale,
      category: faq.category ?? "",
      question: faq.question,
      answer: faq.answer,
      keywords: (faq.keywords ?? []).join(", "),
    });
    setNotice("");
  }

  function resetFaqForm() {
    setEditingId(null);
    setForm(emptyFaq);
  }

  async function saveFaq(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSavingFaq(true);
    setError("");
    setNotice("");

    const payload = {
      locale: form.locale.trim(),
      category: form.category.trim(),
      question: form.question.trim(),
      answer: form.answer.trim(),
      keywords: form.keywords.split(",").map((item) => item.trim()).filter(Boolean),
    };

    try {
      if (editingId) {
        await apiUpdateAssistantFaq(centerSlug, editingId, payload);
        setNotice("FAQ updated and returned to draft for review.");
      } else {
        await apiCreateAssistantFaq(centerSlug, payload);
        setNotice("FAQ saved as a draft.");
      }
      resetFaqForm();
      await load();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to save FAQ.");
    } finally {
      setSavingFaq(false);
    }
  }

  async function toggleFaqPublication(faq: CenterFaq) {
    setError("");
    setNotice("");
    try {
      await apiSetAssistantFaqPublished(centerSlug, faq.id, faq.status !== "published");
      setNotice(faq.status === "published" ? "FAQ unpublished." : "FAQ published.");
      await load();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to change FAQ publication.");
    }
  }

  async function publishAllDraftFaqs() {
    setPublishingAllFaqs(true);
    setError("");
    setNotice("");
    try {
      const publishedCount = await apiPublishAllAssistantFaqs(centerSlug);
      setNotice(publishedCount === 0
        ? "There are no draft FAQs to publish."
        : `Published ${publishedCount} FAQ${publishedCount === 1 ? "" : "s"}.`);
      await load();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to publish FAQ entries.");
    } finally {
      setPublishingAllFaqs(false);
    }
  }

  async function reindexPublishedFaqs() {
    setReindexingFaqs(true);
    setError("");
    setNotice("");
    try {
      const queuedCount = await apiReindexAssistantFaqs(centerSlug);
      setNotice(`Queued ${queuedCount} published FAQ${queuedCount === 1 ? "" : "s"} for indexing.`);
      await load();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to queue FAQ indexing.");
    } finally {
      setReindexingFaqs(false);
    }
  }

  async function deleteFaq(faq: CenterFaq) {
    if (!window.confirm(`Delete FAQ “${faq.question}”?`)) return;
    setDeletingFaqId(faq.id);
    setError("");
    setNotice("");
    try {
      await apiDeleteAssistantFaq(centerSlug, faq.id);
      setNotice("FAQ deleted.");
      await load();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to delete FAQ.");
    } finally {
      setDeletingFaqId(null);
    }
  }

  async function saveChannel(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSavingChannel(true);
    setError("");
    setNotice("");
    try {
      const saved = await apiSaveWhatsAppChannel(centerSlug, {
        waba_id: wabaId.trim(),
        phone_number_id: phoneNumberId.trim(),
        display_phone_number: displayPhoneNumber.trim(),
        access_token: accessToken.trim() || undefined,
      });
      setChannel(saved);
      setAccessToken("");
      setNotice("WhatsApp configuration saved as pending. Verify the number before using it.");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to save WhatsApp configuration.");
    } finally {
      setSavingChannel(false);
    }
  }

  async function registerChannel() {
    setRegisteringChannel(true);
    setError("");
    setNotice("");
    try {
      const result = await apiRegisterWhatsAppPhoneNumber(centerSlug, registrationPin.trim());
      setRegistrationPin("");
      setChannel((current) => current ? { ...current, registered_at: result.registered_at } : current);
      setNotice(result.registered
        ? "Meta registered the phone number. Verify it to activate the channel."
        : "Meta accepted the registration request. Verify the number before activation.");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "WhatsApp phone registration failed.");
    } finally {
      setRegisteringChannel(false);
    }
  }

  async function verifyChannel() {
    setVerifyingChannel(true);
    setError("");
    setNotice("");
    try {
      const verified = await apiVerifyWhatsAppChannel(centerSlug);
      setChannel(verified);
      setDisplayPhoneNumber(verified.display_phone_number ?? "");
      setNotice(verified.status === "active"
        ? "WhatsApp phone number verified and the channel is active."
        : "WhatsApp phone number verified. Complete WABA app subscription and webhook setup before activation.");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "WhatsApp verification failed.");
    } finally {
      setVerifyingChannel(false);
    }
  }

  async function verifySubscription() {
    setVerifyingSubscription(true);
    setError("");
    setNotice("");
    try {
      const verified = await apiSubscribeAndVerifyWhatsAppWaba(centerSlug);
      setChannel(verified);
      setNotice("Meta subscribed this app to the WABA and verified the app ID. Confirm the App Dashboard webhook setup to activate this channel.");
    } catch (reason) {
      const message = reason instanceof Error ? reason.message : "WABA subscription check failed.";
      await load();
      setError(message);
    } finally {
      setVerifyingSubscription(false);
    }
  }

  async function confirmWebhookSetup() {
    setConfirmingWebhookSetup(true);
    setError("");
    setNotice("");
    try {
      const confirmed = await apiConfirmWhatsAppWebhookSetup(centerSlug);
      setChannel(confirmed);
      setNotice("Webhook setup confirmation recorded. The channel is active.");
    } catch (reason) {
      const message = reason instanceof Error ? reason.message : "Webhook setup confirmation failed.";
      await load();
      setError(message);
    } finally {
      setConfirmingWebhookSetup(false);
    }
  }

  if (!authResolved || loading && canManage) {
    return <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">Loading assistant settings…</div>;
  }

  if (!user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-slate-50 p-6">
        <div className="max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-lg font-black text-[#102b4c]">Sign in required</h1>
          <p className="mt-2 text-sm text-slate-600">{error || "Please sign in as a center administrator."}</p>
          <a href="/login" className="mt-5 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white">Go to login</a>
        </div>
      </main>
    );
  }

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push("/admin/centers/" + encodeURIComponent(slug) + "/assistant")}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Assistant settings restricted</h1>
          <p className="mt-2 text-sm text-slate-600">Only center administrators can manage assistant knowledge and WhatsApp configuration.</p>
        </section>
      ) : (
        <div className="space-y-6">
          <header>
            <p className="text-xs font-extrabold uppercase tracking-widest text-[#0e8988]">{centerSlug}</p>
            <h1 className="mt-1 text-2xl font-black text-[#102b4c]">Public Assistant</h1>
            <p className="mt-1 text-sm text-slate-600">Manage approved public answers and connect the center’s WhatsApp number.</p>
          </header>

          <AssistantConversationInbox centerSlug={centerSlug} />

          {metrics && (
            <section aria-label="Assistant usage metrics" className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
              <div>
                <h2 className="text-lg font-black text-[#102b4c]">Assistant activity</h2>
                <p className="text-xs text-slate-500">Last {metrics.period_days} days for this center.</p>
              </div>
              <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {[
                  ["Conversations", metrics.conversations],
                  ["Human handoffs", metrics.human_handoffs],
                  ["Assistant replies", metrics.assistant_messages],
                  ["Gemini requests", metrics.gemini.requests],
                ].map(([label, value]) => (
                  <div key={label} className="rounded-xl bg-slate-50 p-3">
                    <p className="text-xs font-semibold text-slate-500">{label}</p>
                    <p className="mt-1 text-xl font-black text-[#102b4c]">{value}</p>
                  </div>
                ))}
              </div>
              <div className="flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-600">
                <span>Gemini errors: <strong>{metrics.gemini.failed_requests}</strong></span>
                <span>Verified-data fallbacks: <strong>{metrics.fallback_responses}</strong></span>
                <span>Tokens in/out: <strong>{metrics.gemini.input_tokens} / {metrics.gemini.output_tokens}</strong></span>
                <span>Average model latency: <strong>{metrics.gemini.average_latency_ms ?? "—"} ms</strong></span>
                <span>FAQ index: <strong>{Object.entries(metrics.faq_index).map(([status, count]) => `${status} ${count}`).join(" · ") || "No published FAQs"}</strong></span>
              </div>
              {metrics.tools.length > 0 && (
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[520px] text-left text-xs">
                    <thead className="text-slate-500"><tr><th className="py-2">Domain tool</th><th>Calls</th><th>Successful</th><th>Avg latency</th></tr></thead>
                    <tbody>{metrics.tools.map((tool) => <tr key={tool.tool} className="border-t border-slate-100 text-slate-700"><td className="py-2 font-semibold">{tool.tool}</td><td>{tool.invocations}</td><td>{tool.successful}</td><td>{tool.average_latency_ms ?? "—"} ms</td></tr>)}</tbody>
                  </table>
                </div>
              )}
            </section>
          )}

          {(error || notice) && (
            <div role={error ? "alert" : "status"} className={error ? "rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" : "rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800"}>
              {error || notice}
            </div>
          )}

          <section className="grid gap-6 xl:grid-cols-[minmax(0,1.25fr)_minmax(340px,0.75fr)]">
            <div className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h2 className="text-lg font-black text-[#102b4c]">FAQ knowledge</h2>
                  <p className="text-xs text-slate-500">Only published entries are visible to visitors and the assistant.</p>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button type="button" onClick={() => void reindexPublishedFaqs()} disabled={reindexingFaqs} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-50">{reindexingFaqs ? "Queueing index…" : "Reindex published"}</button>
                  <button type="button" onClick={() => void publishAllDraftFaqs()} disabled={publishingAllFaqs || !faqs.some((faq) => faq.status === "draft")} className="rounded-xl bg-emerald-700 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">{publishingAllFaqs ? "Publishing all…" : "Publish all drafts"}</button>
                  <button type="button" onClick={resetFaqForm} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">New FAQ</button>
                </div>
              </div>

              <div className="space-y-2">
                {faqs.length === 0 ? (
                  <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-500">No FAQ entries yet.</p>
                ) : faqs.map((faq) => (
                  <article key={faq.id} className="rounded-xl border border-slate-200 p-3">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="rounded-md bg-slate-100 px-2 py-1 text-[10px] font-bold uppercase text-slate-600">{faq.locale}</span>
                          <span className={faq.status === "published" ? "rounded-md bg-emerald-50 px-2 py-1 text-[10px] font-bold uppercase text-emerald-700" : "rounded-md bg-amber-50 px-2 py-1 text-[10px] font-bold uppercase text-amber-700"}>{faq.status}</span>
                          {faq.status === "published" && faq.index_status && <span className="rounded-md bg-sky-50 px-2 py-1 text-[10px] font-bold uppercase text-sky-700">index: {faq.index_status}</span>}
                          {faq.category && <span className="text-[11px] text-slate-500">{faq.category}</span>}
                        </div>
                        <h3 className="mt-2 text-sm font-bold text-[#102b4c]">{faq.question}</h3>
                        <p className="mt-1 whitespace-pre-wrap text-xs leading-5 text-slate-600">{faq.answer}</p>
                      </div>
                      <div className="flex shrink-0 flex-col gap-2">
                        <button type="button" onClick={() => editFaq(faq)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-700">Edit</button>
                        <button type="button" onClick={() => void toggleFaqPublication(faq)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-700">{faq.status === "published" ? "Unpublish" : "Publish"}</button>
                        <button type="button" onClick={() => void deleteFaq(faq)} disabled={deletingFaqId === faq.id} className="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-bold text-red-700 disabled:opacity-50">{deletingFaqId === faq.id ? "Deleting…" : "Delete"}</button>
                      </div>
                    </div>
                  </article>
                ))}
              </div>

              <form onSubmit={saveFaq} className="space-y-3 border-t border-slate-200 pt-5">
                <h3 className="font-bold text-[#102b4c]">{editingId ? "Edit FAQ" : "Add FAQ"}</h3>
                <div className="grid gap-3 sm:grid-cols-2">
                  <label className="text-xs font-semibold text-slate-600">
                    Locale
                    <input value={form.locale} onChange={(event) => setForm({ ...form, locale: event.target.value })} required maxLength={35} placeholder="en, fr, ar-MA" className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                  </label>
                  <label className="text-xs font-semibold text-slate-600">
                    Category
                    <input value={form.category} onChange={(event) => setForm({ ...form, category: event.target.value })} maxLength={80} placeholder="Registration, courses…" className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                  </label>
                </div>
                <label className="block text-xs font-semibold text-slate-600">
                  Question
                  <input value={form.question} onChange={(event) => setForm({ ...form, question: event.target.value })} required minLength={5} maxLength={500} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <label className="block text-xs font-semibold text-slate-600">
                  Official answer
                  <textarea value={form.answer} onChange={(event) => setForm({ ...form, answer: event.target.value })} required minLength={5} maxLength={5000} rows={4} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <label className="block text-xs font-semibold text-slate-600">
                  Keywords (comma-separated)
                  <input value={form.keywords} onChange={(event) => setForm({ ...form, keywords: event.target.value })} placeholder="registration, enrolment, sign up" className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <div className="flex flex-wrap gap-2">
                  <button disabled={savingFaq} type="submit" className="rounded-xl bg-[#092443] px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50">{savingFaq ? "Saving…" : "Save as draft"}</button>
                  {editingId && <button type="button" onClick={resetFaqForm} className="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-slate-700">Cancel edit</button>}
                </div>
                <p className="text-[11px] text-slate-500">Editing a published FAQ returns it to draft so it must be reviewed and published again.</p>
              </form>
            </div>

            <div className="h-fit space-y-4 rounded-2xl border border-slate-200 bg-white p-5">
              <div>
                <h2 className="text-lg font-black text-[#102b4c]">WhatsApp Cloud API</h2>
                <p className="text-xs text-slate-500">Connect one WhatsApp Business phone number for this center.</p>
              </div>

              <div className={channel?.status === "active" ? "rounded-xl bg-emerald-50 p-3 text-xs text-emerald-800" : "rounded-xl bg-amber-50 p-3 text-xs text-amber-800"}>
                Channel status: <strong>{channel?.status ?? "not configured"}</strong>
                {channel?.verified_at && <span> · Phone verified {new Date(channel.verified_at).toLocaleString()}</span>}
                {channel?.subscribed_at && <span> · WABA app subscription checked {new Date(channel.subscribed_at).toLocaleString()}</span>}
                {channel?.webhook_setup_confirmed_at && <span> · Dashboard webhook setup confirmed {new Date(channel.webhook_setup_confirmed_at).toLocaleString()}</span>}
              </div>

              <form onSubmit={saveChannel} className="space-y-3">
                <label className="block text-xs font-semibold text-slate-600">
                  WhatsApp Business Account ID (WABA ID)
                  <input value={wabaId} onChange={(event) => setWabaId(event.target.value)} required maxLength={64} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <label className="block text-xs font-semibold text-slate-600">
                  Phone Number ID
                  <input value={phoneNumberId} onChange={(event) => setPhoneNumberId(event.target.value)} required maxLength={64} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <label className="block text-xs font-semibold text-slate-600">
                  Display phone number
                  <input value={displayPhoneNumber} onChange={(event) => setDisplayPhoneNumber(event.target.value)} maxLength={40} placeholder="+212…" className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <label className="block text-xs font-semibold text-slate-600">
                  System User access token
                  <input type="password" autoComplete="new-password" value={accessToken} onChange={(event) => setAccessToken(event.target.value)} placeholder={channel ? "Leave blank to keep the stored token" : "Paste the Meta access token"} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
                </label>
                <button disabled={savingChannel} type="submit" className="w-full rounded-xl bg-[#092443] px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50">{savingChannel ? "Saving…" : "Save WhatsApp configuration"}</button>
              </form>

              <label className="block text-xs font-semibold text-slate-600">
                WhatsApp two-step verification PIN (6 digits)
                <input type="password" inputMode="numeric" maxLength={6} value={registrationPin} onChange={(event) => setRegistrationPin(event.target.value.replace(/\\D/g, "").slice(0, 6))} placeholder="••••••" className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-slate-800" />
              </label>
              <button type="button" disabled={!channel || Boolean(channel.registered_at) || registeringChannel || registrationPin.length !== 6} onClick={() => void registerChannel()} className="w-full rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-slate-700 disabled:opacity-40">{registeringChannel ? "Registering with Meta…" : channel?.registered_at ? "Phone number registered" : "Register phone number with Meta"}</button>
              <button type="button" disabled={!channel || !channel.registered_at || verifyingChannel} onClick={() => void verifyChannel()} className="w-full rounded-xl border border-[#0e8988] px-4 py-2.5 text-sm font-bold text-[#0e8988] disabled:opacity-40">{verifyingChannel ? "Verifying with Meta…" : "Verify phone number with Meta"}</button>
              <button type="button" disabled={!channel || !channel.verified_at || verifyingSubscription} onClick={() => void verifySubscription()} className="w-full rounded-xl border border-[#0e8988] px-4 py-2.5 text-sm font-bold text-[#0e8988] disabled:opacity-40">{verifyingSubscription ? "Subscribing and verifying this app…" : "Subscribe and verify this app on the WABA"}</button>
              <button type="button" disabled={!channel || !channel.subscribed_at || confirmingWebhookSetup} onClick={() => void confirmWebhookSetup()} className="w-full rounded-xl border border-[#0e8988] px-4 py-2.5 text-sm font-bold text-[#0e8988] disabled:opacity-40">{confirmingWebhookSetup ? "Confirming dashboard setup…" : "Confirm Meta App Dashboard webhook setup"}</button>

              <div className="rounded-xl bg-slate-50 p-3 text-[11px] leading-5 text-slate-600">
                <p className="font-bold text-slate-700">Required Meta App Dashboard steps</p>
                <p>In Meta App Dashboard, set the HTTPS callback URL to /api/webhooks/whatsapp, complete the GET challenge, and subscribe the messages webhook field. Then subscribe and verify this app on the WABA with the button above. Finally, confirm the Dashboard setup below; that last step records an administrator attestation because Graph API does not expose a check for the configured callback URL and messages field.</p>
              </div>
              <p className="text-[11px] leading-5 text-slate-500">The token is encrypted by Laravel and never returned to this page. Keep WHATSAPP_APP_ID, WHATSAPP_APP_SECRET and WHATSAPP_WEBHOOK_VERIFY_TOKEN on the backend only.</p>
            </div>
          </section>
        </div>
      )}
    </DashboardLayout>
  );
}
