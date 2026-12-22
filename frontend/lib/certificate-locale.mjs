export function normalizeCertificateLocale(value) {
  const candidate = Array.isArray(value) ? value[0] : value;
  const language = candidate?.trim().toLowerCase().split(/[-_]/, 1)[0];

  return language === "fr" || language === "ar" ? language : "en";
}
