"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import { authFetch } from "@/lib/auth";
import { apiReplyToAssistantConversation } from "@/lib/admin-assistant";

type StatusFilter = "human_handoff" | "all" | "closed" | "bot";

type ConversationSummary = {
  id: number;
  channel: string;
  status: "bot" | "human_handoff" | "closed";
  locale: string | null;
  contact: string | null;
  last_activity_at: string | null;
  messages_count: number;
  last_message: {
    direction: string;
    message_type: string;
    text: string | null;
    status: string;
    created_at: string;
  } | null;
};

type ConversationDetails = {
  id: number;
  channel: string;
  status: "bot" | "human_handoff" | "closed";
  locale: string | null;
  contact: string | null;
  service_window_expires_at: string | null;
  messages: Array<{
    id: number;
    direction: string;
    message_type: string;
    text: string | null;
    status: string;
    processing_status: string;
    failure_code: string | null;
    created_at: string;
  }>;
};

type ApiPayload<T> = { data?: T; message?: string; errors?: Record<string, string[]> };

async function readApi<T>(response: Response, fallback: string): Promise<T> {
  const payload = await response.json().catch(() => null) as ApiPayload<T> | null;
  if (!response.ok || payload?.data === undefined) {
    const fieldError = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
    throw new Error(fieldError || payload?.message || fallback);
  }
  return payload.data;
}

export default function AssistantConversationInbox({ centerSlug }: { centerSlug: string }) {
  const [items, setItems] = useState<ConversationSummary[]>([]);
  const [selected, setSelected] = useState<ConversationDetails | null>(null);
  const [loading, setLoading] = useState(true);
  const [detailLoading, setDetailLoading] = useState(false);
  const [savingStatus, setSavingStatus] = useState(false);
  const [statusFilter, setStatusFilter] = useState<StatusFilter>("human_handoff");
  const [replyText, setReplyText] = useState("");
  const [sendingReply, setSendingReply] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const endpoint = "/api/centers/" + encodeURIComponent(centerSlug) + "/admin/assistant/conversations";

  // readApi already unwraps the { data: ... } envelope, so the API
  // response here is the conversation array itself. The Array.isArray
  // guard keeps a shape surprise degrading to an empty list instead
  // of a crash (items.length on undefined).
  const fetchConversations = useCallback(async (): Promise<ConversationSummary[]> => {
    const response = await authFetch(endpoint + "?status=" + encodeURIComponent(statusFilter));
    const data = await readApi<ConversationSummary[]>(response, "Failed to load handoff conversations.");
    return Array.isArray(data) ? data : [];
  }, [endpoint, statusFilter]);

  const refresh = useCallback(async () => {
    setItems(await fetchConversations());
  }, [fetchConversations]);

  useEffect(() => {
    let active = true;
    void fetchConversations()
      .then((data) => { if (active) setItems(data); })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Failed to load conversations.");
      })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [fetchConversations]);

  async function openConversation(id: number) {
    setDetailLoading(true);
    setReplyText("");
    setError("");
    setNotice("");
    try {
      const response = await authFetch(endpoint + "/" + id);
      const data = await readApi<ConversationDetails>(response, "Failed to load conversation.");
      setSelected(data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to load conversation.");
    } finally {
      setDetailLoading(false);
    }
  }

  async function updateStatus(status: "bot" | "closed") {
    if (!selected) return;
    setSavingStatus(true);
    setError("");
    setNotice("");
    try {
      const response = await authFetch(endpoint + "/" + selected.id, {
        method: "PATCH",
        body: JSON.stringify({ status }),
      });
      await readApi<{ id: number; status: string }>(response, "Failed to update conversation.");
      setSelected(null);
      setNotice(status === "bot"
        ? "Conversation reopened and returned to automatic assistant handling."
        : "Conversation closed. It stays available under the Closed filter if you need to reopen it.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to update conversation.");
    } finally {
      setSavingStatus(false);
    }
  }

  async function sendReply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || replyText.trim() === "" || sendingReply) return;
    setSendingReply(true);
    setError("");
    setNotice("");
    try {
      const reply = await apiReplyToAssistantConversation(centerSlug, selected.id, replyText.trim());
      setSelected((current) => current ? {
        ...current,
        status: reply.conversation_status as ConversationDetails["status"],
        messages: [...current.messages, {
          id: reply.id,
          direction: reply.direction,
          message_type: reply.message_type,
          text: reply.text,
          status: reply.status,
          processing_status: reply.processing_status,
          failure_code: reply.failure_code,
          created_at: reply.created_at,
        }],
      } : current);
      setReplyText("");
      setNotice(selected.channel === "whatsapp"
        ? "Reply queued for WhatsApp delivery within the 24-hour service window."
        : "Reply saved. The website visitor receives it in the chat widget while it is open.");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Failed to send reply.");
    } finally {
      setSendingReply(false);
    }
  }

  return (
    <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
      <header className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
        <div>
          <h2 className="text-lg font-black text-[#102b4c]">Human handoff inbox</h2>
          <p className="mt-1 text-xs text-slate-500">Conversations waiting for a member of the center team. Closed conversations remain available under the Closed filter.</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <label className="text-xs font-bold text-slate-600">
            Status{" "}
            <select
              value={statusFilter}
              onChange={(event) => { setStatusFilter(event.target.value as StatusFilter); setSelected(null); setLoading(true); }}
              className="rounded-lg border border-slate-200 px-2 py-2 text-xs font-bold text-slate-700"
            >
              <option value="human_handoff">Waiting for human</option>
              <option value="all">All conversations</option>
              <option value="closed">Closed</option>
              <option value="bot">Bot handling</option>
            </select>
          </label>
          <button type="button" onClick={() => { setLoading(true); void refresh().catch((reason: unknown) => setError(reason instanceof Error ? reason.message : "Refresh failed.")).finally(() => setLoading(false)); }} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700">
            Refresh
          </button>
        </div>
      </header>

      {(error || notice) && (
        <div role={error ? "alert" : "status"} className={error ? "border-b border-red-100 bg-red-50 px-5 py-3 text-xs text-red-700" : "border-b border-emerald-100 bg-emerald-50 px-5 py-3 text-xs text-emerald-800"}>
          {error || notice}
        </div>
      )}

      <div className="grid min-h-64 lg:grid-cols-[minmax(260px,0.85fr)_minmax(0,1.4fr)]">
        <div className="border-b border-slate-200 lg:border-b-0 lg:border-r">
          {loading ? (
            <p className="p-5 text-sm text-slate-500">Loading conversations…</p>
          ) : items.length === 0 ? (
            <p className="p-5 text-sm text-slate-500">{statusFilter === "closed" ? "No closed conversations." : "No conversations currently need human intervention."}</p>
          ) : items.map((item) => (
            <button key={item.id} type="button" onClick={() => void openConversation(item.id)} className={"block w-full border-b border-slate-100 p-4 text-left transition hover:bg-slate-50 " + (selected?.id === item.id ? "bg-slate-50" : "")}>
              <div className="flex items-center justify-between gap-2">
                <span className="truncate text-sm font-bold text-[#102b4c]">{item.contact || "Website visitor"}</span>
                <span className="shrink-0 rounded-md bg-amber-50 px-2 py-1 text-[10px] font-bold uppercase text-amber-700">{item.channel}</span>
              </div>
              <p className="mt-1 truncate text-xs text-slate-500">{item.last_message?.text || "Non-text message"}</p>
              <p className="mt-2 text-[10px] text-slate-400">{item.last_activity_at ? new Date(item.last_activity_at).toLocaleString() : "No activity timestamp"}</p>
            </button>
          ))}
        </div>

        <div className="min-w-0 p-5">
          {!selected ? (
            <p className="text-sm text-slate-500">{detailLoading ? "Loading conversation…" : "Select a conversation to inspect its message history."}</p>
          ) : (
            <div className="space-y-4">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <h3 className="font-black text-[#102b4c]">{selected.contact || "Website visitor"}</h3>
                  <p className="mt-1 text-xs text-slate-500">{selected.channel} · {selected.locale || "unknown locale"} · {selected.status.replace("_", " ")}</p>
                  {selected.service_window_expires_at && <p className="mt-1 text-[11px] text-slate-400">WhatsApp service window ends {new Date(selected.service_window_expires_at).toLocaleString()}</p>}
                </div>
                <div className="flex flex-wrap gap-2">
                  {selected.status === "closed" ? (
                    <button type="button" disabled={savingStatus} onClick={() => void updateStatus("bot")} className="rounded-lg border border-[#0e8988] px-3 py-2 text-xs font-bold text-[#0e8988] disabled:opacity-50">Reopen (resume bot)</button>
                  ) : (
                    <>
                      {selected.status === "human_handoff" && (
                        <button type="button" disabled={savingStatus} onClick={() => void updateStatus("bot")} className="rounded-lg border border-[#0e8988] px-3 py-2 text-xs font-bold text-[#0e8988] disabled:opacity-50">Resume bot</button>
                      )}
                      <button type="button" disabled={savingStatus} onClick={() => void updateStatus("closed")} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-50">Close</button>
                    </>
                  )}
                </div>
              </div>

              <div className="max-h-[440px] space-y-3 overflow-y-auto rounded-xl bg-slate-50 p-3">
                {selected.messages.map((message) => (
                  <article key={message.id} className={"max-w-[92%] rounded-xl p-3 " + (message.direction === "inbound" ? "bg-white shadow-sm" : "ml-auto bg-[#e8f4f3]")}>
                    <div className="mb-1 flex flex-wrap items-center justify-between gap-2 text-[10px] text-slate-400">
                      <span>{message.direction} · {message.status}</span>
                      <time>{new Date(message.created_at).toLocaleString()}</time>
                    </div>
                    <p className="whitespace-pre-wrap break-words text-sm text-slate-700">{message.text || "[" + message.message_type + " message]"}</p>
                    {message.failure_code && <p className="mt-1 text-[10px] text-red-600">Failure: {message.failure_code}</p>}
                  </article>
                ))}
              </div>
              {selected.status === "closed" ? (
                <p className="text-[11px] text-slate-500">This conversation is closed and the assistant only sends the closed notice. Reopen it to resume bot handling or reply as staff.</p>
              ) : (
                <form onSubmit={(event) => void sendReply(event)} className="space-y-2">
                  <label className="block text-xs font-bold text-slate-600" htmlFor="assistant-staff-reply">
                    Reply as staff {selected.channel === "whatsapp" ? "(sent via WhatsApp within the 24-hour service window)" : "(delivered to the website chat widget)"}
                  </label>
                  <textarea
                    id="assistant-staff-reply"
                    value={replyText}
                    onChange={(event) => setReplyText(event.target.value)}
                    rows={3}
                    maxLength={4096}
                    placeholder="Write a reply for the visitor…"
                    className="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm text-slate-800 outline-none focus:border-[#0e8988] focus:ring-2 focus:ring-[#0e8988]/20"
                  />
                  <button type="submit" disabled={sendingReply || replyText.trim() === ""} className="rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white disabled:opacity-50">
                    {sendingReply ? "Sending…" : "Send reply"}
                  </button>
                </form>
              )}
            </div>
          )}
        </div>
      </div>
    </section>
  );
}
