export type AssistantLocale = "en" | "fr" | "ar";

export function detectAssistantLocale(
  message: string,
  fallback?: AssistantLocale,
): AssistantLocale;
