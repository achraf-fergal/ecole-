"use client";

import { useEffect, useRef, useState } from "react";
import type { FormEvent } from "react";
import { detectAssistantLocale, type AssistantLocale } from "@/lib/assistant-locale.mjs";

type SiteLocale = "en" | "fr";

type AssistantSource = {
  type: "faq" | "course";
  id: number;
  label: string;
  href?: string;
};

type ChatMessage = {
  id: number;
  role: "user" | "assistant";
  text: string;
  sources?: AssistantSource[];
};

type AssistantResponse = {
  data?: {
    conversation_id?: string;
    message_id?: number;
    answer?: string;
    status?: string;
    sources?: AssistantSource[];
  };
};

type AssistantHistoryResponse = {
  data?: {
    conversation_id?: string;
    status?: string;
    messages?: Array<{ id: number; text: string | null }>;
  };
};

export default function AssistantChatWidget({
  centerSlug,
  locale,
}: {
  centerSlug: string;
  locale: SiteLocale;
}) {
  const [open, setOpen] = useState(false);
  const [value, setValue] = useState("");
  const conversationStorageKey = `ecole-assistant:${centerSlug}`;
  const [conversationId, setConversationId] = useState<string | null>(() => {
    if (typeof window === "undefined") return null;

    try {
      return window.sessionStorage.getItem(conversationStorageKey);
    } catch {
      return null;
    }
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [responseLocale, setResponseLocale] = useState<AssistantLocale>(locale);
  const nextId = useRef(1);
  const bottomRef = useRef<HTMLDivElement | null>(null);
  // Server-side id of the newest outbound message already shown, used as
  // the `after` cursor when polling for staff replies.
  const lastServerMessageId = useRef(0);
  const pollInFlight = useRef(false);

  const copy = responseLocale === "fr"
    ? {
        open: "Ouvrir l’assistant",
        close: "Fermer l’assistant",
        title: "Assistant du centre",
        info: "Informations du centre",
        welcome: "Bonjour ! Posez vos questions sur les cours, les tarifs et les inscriptions.",
        placeholder: "Écrivez votre question…",
        send: "Envoyer",
        sending: "Envoi…",
        error: "Le service est momentanément indisponible. Réessayez dans un instant.",
        sources: "Informations utilisées",
        note: "Vos messages peuvent être conservés pour le suivi (30 jours par défaut). Ne partagez pas de données sensibles.",
      }
    : responseLocale === "ar"
      ? {
          open: "فتح المساعد",
          close: "إغلاق المساعد",
          title: "مساعد المركز",
          info: "معلومات المركز",
          welcome: "مرحباً! اطرح أسئلتك حول الدورات والأسعار والمواعيد والتسجيل.",
          placeholder: "اكتب سؤالك هنا…",
          send: "إرسال",
          sending: "جارٍ الإرسال…",
          error: "الخدمة غير متاحة مؤقتاً. يرجى المحاولة مرة أخرى.",
          sources: "المعلومات المعتمدة",
          note: "قد تُحفظ رسائلك لمتابعة طلبك (30 يوماً افتراضياً). لا تشارك معلومات حساسة.",
        }
      : {
          open: "Open assistant",
          close: "Close assistant",
          title: "Center assistant",
          info: "Center information",
          welcome: "Hello! Ask about courses, fees, schedules or registration.",
          placeholder: "Type your question…",
          send: "Send",
          sending: "Sending…",
          error: "The assistant is temporarily unavailable. Please try again.",
          sources: "Information used",
          note: "Messages may be retained for follow-up (30 days by default). Do not share sensitive information.",
        };

  useEffect(() => {
    if (open) {
      bottomRef.current?.scrollIntoView({ behavior: "smooth", block: "end" });
    }
  }, [messages, open, busy]);

  // While the widget is open, poll for staff replies sent from the admin
  // handoff inbox so a human takeover on the website is actually visible
  // to the visitor (the POST endpoint only returns bot/canned answers).
  useEffect(() => {
    if (!open || !conversationId || !centerSlug) {
      return;
    }

    const activeConversationId = conversationId;
    const activeCenterSlug = centerSlug;
    let cancelled = false;

    async function pollForStaffReplies() {
      if (pollInFlight.current) {
        return;
      }
      pollInFlight.current = true;
      try {
        const params = new URLSearchParams({
          conversation_id: activeConversationId,
          after: String(lastServerMessageId.current),
        });
        const response = await fetch(
          "/api/public/centers/" + encodeURIComponent(activeCenterSlug) + "/assistant/messages?" + params.toString(),
          { method: "GET", credentials: "same-origin", headers: { Accept: "application/json" } }
        );
        if (cancelled) return;
        if (response.status === 404) {
          setConversationId(null);
          setMessages([]);
          try { window.sessionStorage.removeItem(conversationStorageKey); } catch { /* Storage is optional. */ }
          return;
        }
        if (!response.ok) return;
        const payload = await response.json().catch(() => null) as AssistantHistoryResponse | null;
        const incoming = payload?.data?.messages ?? [];
        if (incoming.length === 0) return;
        lastServerMessageId.current = Math.max(lastServerMessageId.current, ...incoming.map((item) => item.id));
        setMessages((current) => [
          ...current,
          ...incoming
            .filter((item) => typeof item.text === "string" && item.text.trim() !== "")
            .map((item) => ({ id: nextId.current++, role: "assistant" as const, text: item.text as string, sources: [] })),
        ]);
      } catch {
        // Polling failures are transient; the next tick retries.
      } finally {
        pollInFlight.current = false;
      }
    }

    void pollForStaffReplies();
    const timer = window.setInterval(() => { void pollForStaffReplies(); }, 15000);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, [open, conversationId, centerSlug, conversationStorageKey]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const message = value.trim();

    if (!centerSlug || message.length < 2 || busy) {
      return;
    }

    const requestLocale = detectAssistantLocale(message, responseLocale);
    const requestError = requestLocale === "ar"
      ? "الخدمة غير متاحة مؤقتاً. يرجى المحاولة مرة أخرى."
      : requestLocale === "fr"
        ? "Le service est momentanément indisponible. Réessayez dans un instant."
        : "The assistant is temporarily unavailable. Please try again.";
    setResponseLocale(requestLocale);
    const userMessageId = nextId.current++;
    setMessages((current) => [
      ...current,
      { id: userMessageId, role: "user", text: message },
    ]);
    setValue("");
    setError("");
    setBusy(true);

    try {
      const response = await fetch(
        "/api/public/centers/" + encodeURIComponent(centerSlug) + "/assistant/messages",
        {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            message,
            locale: requestLocale,
            conversation_id: conversationId,
          }),
        }
      );

      const payload = await response.json().catch(() => null) as AssistantResponse | null;

      if (!response.ok || typeof payload?.data?.answer !== "string"
        || typeof payload.data.conversation_id !== "string") {
        if (response.status === 404 && conversationId) {
          setConversationId(null);
          setMessages([]);
          try { window.sessionStorage.removeItem(conversationStorageKey); } catch { /* Storage is optional. */ }
        }
        throw new Error("Assistant request failed.");
      }

      if (typeof payload.data.message_id === "number") {
        lastServerMessageId.current = Math.max(lastServerMessageId.current, payload.data.message_id);
      }
      setConversationId(payload.data.conversation_id);
      try { window.sessionStorage.setItem(conversationStorageKey, payload.data.conversation_id); } catch { /* Storage is optional. */ }

      setMessages((current) => [
        ...current,
        {
          id: nextId.current++,
          role: "assistant",
          text: payload.data?.answer ?? "",
          sources: Array.isArray(payload.data?.sources) ? payload.data.sources : [],
        },
      ]);
    } catch {
      setError(requestError);
    } finally {
      setBusy(false);
    }
  }

  if (!centerSlug) {
    return null;
  }

  return (
    <div className="fixed bottom-5 right-5 z-[70] flex flex-col items-end gap-3">
      {open && (
        <section
          dir={responseLocale === "ar" ? "rtl" : "ltr"}
          aria-label={copy.title}
          className="flex h-[min(72vh,620px)] w-[min(92vw,390px)] flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl"
        >
          <header className="flex items-center justify-between bg-[#092443] px-4 py-3 text-white">
            <div>
              <h2 className="text-sm font-bold">{copy.title}</h2>
              <p className="mt-0.5 text-[11px] text-slate-300">
                {copy.info}
              </p>
            </div>
            <button
              type="button"
              onClick={() => setOpen(false)}
              aria-label={copy.close}
              className="rounded-lg p-2 text-xl leading-none transition hover:bg-white/10 focus:outline-none focus:ring-2 focus:ring-white"
            >
              <span aria-hidden="true">×</span>
            </button>
          </header>

          <div
            className="flex-1 space-y-3 overflow-y-auto bg-slate-50 p-4"
            aria-live="polite"
            aria-relevant="additions text"
          >
            {messages.length === 0 && (
              <div className="max-w-[90%] rounded-2xl rounded-tl-sm bg-white p-3 text-sm leading-6 text-slate-700 shadow-sm">
                {copy.welcome}
              </div>
            )}

            {messages.map((message) => (
              <div
                key={message.id}
                className={"flex " + (message.role === "user" ? "justify-end" : "justify-start")}
              >
                <div
                  className={
                    "max-w-[88%] rounded-2xl p-3 text-sm leading-6 " +
                    (message.role === "user"
                      ? "rounded-tr-sm bg-[#0e8988] text-white"
                      : "rounded-tl-sm bg-white text-slate-700 shadow-sm")
                  }
                >
                  <p dir="auto" className="whitespace-pre-wrap break-words">{message.text}</p>
                  {message.sources && message.sources.length > 0 && (
                    <div className="mt-3 border-t border-slate-200 pt-2">
                      <p className="mb-1 text-[11px] font-semibold text-slate-500">
                        {copy.sources}
                      </p>
                      <div className="space-y-1">
                        {message.sources.map((source) => (
                          <div key={source.type + "-" + source.id}>
                            {source.href ? (
                              <a
                                href={source.href}
                                className="text-xs font-medium text-[#0e8988] underline underline-offset-2"
                              >
                                {source.label}
                              </a>
                            ) : (
                              <p className="text-xs text-slate-500">{source.label}</p>
                            )}
                          </div>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              </div>
            ))}

            {busy && (
              <div className="max-w-[80%] rounded-2xl rounded-tl-sm bg-white px-3 py-2 text-xs text-slate-500 shadow-sm">
                {copy.sending}
              </div>
            )}
            {error && (
              <p role="alert" className="rounded-lg bg-red-50 p-3 text-xs text-red-700">
                {error}
              </p>
            )}
            <div ref={bottomRef} />
          </div>

          <div className="border-t border-slate-200 bg-white p-3">
            <p className="mb-2 text-[10px] text-slate-500">{copy.note}</p>
            <form onSubmit={submit} className="flex items-end gap-2">
              <label className="sr-only" htmlFor="assistant-message">
                {copy.placeholder}
              </label>
              <textarea
                id="assistant-message"
                value={value}
                onChange={(event) => setValue(event.target.value)}
                placeholder={copy.placeholder}
                rows={1}
                maxLength={1500}
                dir="auto"
                disabled={busy}
                className="max-h-28 min-h-11 flex-1 resize-y rounded-xl border border-slate-300 px-3 py-2.5 text-sm text-slate-800 outline-none focus:border-[#0e8988] focus:ring-2 focus:ring-[#0e8988]/20 disabled:bg-slate-100"
              />
              <button
                type="submit"
                disabled={busy || value.trim().length < 2}
                className="h-11 rounded-xl bg-[#0e8988] px-4 text-sm font-bold text-white transition hover:bg-[#0b7372] disabled:cursor-not-allowed disabled:opacity-50"
              >
                {copy.send}
              </button>
            </form>
          </div>
        </section>
      )}

      <button
        type="button"
        onClick={() => setOpen((current) => !current)}
        aria-label={open ? copy.close : copy.open}
        aria-expanded={open}
        className="flex h-14 w-14 items-center justify-center rounded-full bg-[#0e8988] text-2xl text-white shadow-xl transition hover:scale-105 hover:bg-[#0b7372] focus:outline-none focus:ring-4 focus:ring-[#0e8988]/30"
      >
        <span aria-hidden="true">{open ? "×" : "?"}</span>
      </button>
    </div>
  );
}
