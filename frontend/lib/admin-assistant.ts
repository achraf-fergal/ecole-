import { authFetch } from "@/lib/auth";

export interface CenterFaq {
  id: number;
  center_id: number;
  locale: string;
  category: string | null;
  question: string;
  answer: string;
  keywords: string[] | null;
  status: "draft" | "published";
  published_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface CenterWhatsAppChannel {
  waba_id: string;
  phone_number_id: string;
  display_phone_number: string | null;
  status: "pending" | "active" | "paused";
  registered_at?: string | null;
  verified_at: string | null;
  subscribed_at: string | null;
  subscribed_app_id: string | null;
  webhook_setup_confirmed_at: string | null;
}

async function parseResponse<T>(response: Response, fallback: string): Promise<T> {
  const payload = await response.json().catch(() => null) as {
    message?: string;
    errors?: Record<string, string[]>;
  } | null;
  if (!response.ok) {
    const fieldError = payload?.errors ? Object.values(payload.errors).flat()[0] : undefined;
    throw new Error(fieldError || payload?.message || fallback);
  }
  return payload as T;
}

function centerAdminPath(centerSlug: string, suffix: string): string {
  return "/api/centers/" + encodeURIComponent(centerSlug) + "/admin/assistant/" + suffix;
}

export interface AssistantConversationReply {
  id: number;
  conversation_id: number;
  conversation_status: string;
  direction: string;
  message_type: string;
  text: string;
  status: string;
  processing_status: string;
  failure_code: string | null;
  created_at: string;
}

export async function apiReplyToAssistantConversation(
  centerSlug: string,
  conversationId: number,
  text: string
): Promise<AssistantConversationReply> {
  const response = await authFetch(
    centerAdminPath(centerSlug, "conversations/" + conversationId + "/messages"),
    {
      method: "POST",
      body: JSON.stringify({ text }),
    }
  );
  const result = await parseResponse<{ data: AssistantConversationReply }>(response, "Failed to send staff reply.");
  return result.data;
}

export async function apiGetAssistantFaqs(centerSlug: string): Promise<CenterFaq[]> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs"));
  const result = await parseResponse<{ data: CenterFaq[] }>(response, "Failed to load FAQs.");
  return result.data;
}

export async function apiCreateAssistantFaq(
  centerSlug: string,
  payload: {
    locale: string;
    category?: string;
    question: string;
    answer: string;
    keywords: string[];
  }
): Promise<CenterFaq> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs"), {
    method: "POST",
    body: JSON.stringify(payload),
  });
  const result = await parseResponse<{ data: CenterFaq }>(response, "Failed to create FAQ.");
  return result.data;
}

export async function apiUpdateAssistantFaq(
  centerSlug: string,
  faqId: number,
  payload: {
    locale: string;
    category?: string;
    question: string;
    answer: string;
    keywords: string[];
  }
): Promise<CenterFaq> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs/" + faqId), {
    method: "PATCH",
    body: JSON.stringify(payload),
  });
  const result = await parseResponse<{ data: CenterFaq }>(response, "Failed to update FAQ.");
  return result.data;
}

export async function apiSetAssistantFaqPublished(
  centerSlug: string,
  faqId: number,
  publish: boolean
): Promise<CenterFaq> {
  const action = publish ? "publish" : "unpublish";
  const response = await authFetch(centerAdminPath(centerSlug, "faqs/" + faqId + "/" + action), {
    method: "POST",
    body: JSON.stringify({}),
  });
  const result = await parseResponse<{ data: CenterFaq }>(response, "Failed to update FAQ publication.");
  return result.data;
}

export async function apiGetWhatsAppChannel(centerSlug: string): Promise<CenterWhatsAppChannel | null> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel"));
  const result = await parseResponse<{ data: CenterWhatsAppChannel | null }>(response, "Failed to load WhatsApp configuration.");
  return result.data;
}

export async function apiSaveWhatsAppChannel(
  centerSlug: string,
  payload: {
    waba_id: string;
    phone_number_id: string;
    display_phone_number?: string;
    access_token?: string;
  }
): Promise<CenterWhatsAppChannel> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel"), {
    method: "PUT",
    body: JSON.stringify(payload),
  });
  const result = await parseResponse<{ data: CenterWhatsAppChannel }>(response, "Failed to save WhatsApp configuration.");
  return result.data;
}

export async function apiRegisterWhatsAppPhoneNumber(centerSlug: string, pin: string): Promise<{ registered: boolean; registered_at: string | null }> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel/register"), {
    method: "POST",
    body: JSON.stringify({ pin }),
  });
  const result = await parseResponse<{ data: { registered: boolean; registered_at: string | null } }>(response, "WhatsApp phone registration failed.");
  return result.data;
}

export async function apiVerifyWhatsAppChannel(centerSlug: string): Promise<CenterWhatsAppChannel> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel/verify"), {
    method: "POST",
    body: JSON.stringify({}),
  });
  const result = await parseResponse<{ data: CenterWhatsAppChannel }>(response, "WhatsApp verification failed.");
  return result.data;
}

export async function apiSubscribeAndVerifyWhatsAppWaba(centerSlug: string): Promise<CenterWhatsAppChannel> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel/verify-subscription"), {
    method: "POST",
    body: JSON.stringify({}),
  });
  const result = await parseResponse<{ data: CenterWhatsAppChannel }>(response, "WhatsApp WABA subscription check failed.");
  return result.data;
}

export async function apiConfirmWhatsAppWebhookSetup(centerSlug: string): Promise<CenterWhatsAppChannel> {
  const response = await authFetch(centerAdminPath(centerSlug, "whatsapp-channel/confirm-webhook-setup"), {
    method: "POST",
    body: JSON.stringify({}),
  });
  const result = await parseResponse<{ data: CenterWhatsAppChannel }>(response, "Meta App Dashboard webhook setup confirmation failed.");
  return result.data;
}
