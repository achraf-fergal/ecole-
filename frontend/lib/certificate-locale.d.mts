export type CertificateLocale = "en" | "fr" | "ar";

export function normalizeCertificateLocale(
  value: string | string[] | null | undefined
): CertificateLocale;
