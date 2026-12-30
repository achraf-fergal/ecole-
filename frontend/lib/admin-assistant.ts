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
  index_status?: "not_indexed" | "pending" | "indexed" | "failed";
  indexed_at?: string | null;
  indexing_error?: string | null;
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

export interface AssistantMetrics {
  period_days: number;
  conversations: number;
  human_handoffs: number;
  assistant_messages: number;
  fallback_responses: number;
  gemini: {
    requests: number;
    successful_requests: number;
    failed_requests: number;
    input_tokens: number;
    output_tokens: number;
    average_latency_ms: number | null;
  };
  tools: Array<{
    tool: string;
    invocations: number;
    successful: number;
    average_latency_ms: number | null;
  }>;
  faq_index: Record<string, number>;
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

export async function apiGetAssistantFaqs(centerSlug: string): Promise<CenterFaq[]> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs"));
  const result = await parseResponse<{ data: CenterFaq[] }>(response, "Failed to load FAQs.");
  return result.data;
}

export async function apiGetAssistantMetrics(centerSlug: string): Promise<AssistantMetrics> {
  const response = await authFetch(centerAdminPath(centerSlug, "metrics"));
  const result = await parseResponse<{ data: AssistantMetrics }>(response, "Failed to load assistant metrics.");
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

export async function apiPublishAllAssistantFaqs(centerSlug: string): Promise<number> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs/publish-all"), {
    method: "POST",
    body: JSON.stringify({}),
  });
  const result = await parseResponse<{ data: { published_count: number } }>(response, "Failed to publish FAQ entries.");
  return result.data.published_count;
}

export async function apiDeleteAssistantFaq(centerSlug: string, faqId: number): Promise<void> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs/" + faqId), { method: "DELETE" });
  await parseResponse<{ message: string }>(response, "Failed to delete FAQ.");
}

export async function apiReindexAssistantFaqs(centerSlug: string, failedOnly = false): Promise<number> {
  const response = await authFetch(centerAdminPath(centerSlug, "faqs/reindex"), {
    method: "POST",
    body: JSON.stringify({ failed_only: failedOnly }),
  });
  const result = await parseResponse<{ data: { queued_count: number } }>(response, "Failed to queue FAQ indexing.");
  return result.data.queued_count;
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
