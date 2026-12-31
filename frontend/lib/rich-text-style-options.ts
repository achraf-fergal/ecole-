export type ImageAlignment = "left" | "center" | "right" | "full";
export type ImageTextWrap = "none" | "start" | "end";
export type ImageFrame = "rounded" | "none" | "border" | "shadow" | "card";
export type ImageLayout = "left" | "center" | "right" | "full" | "wrap-start" | "wrap-end";

export const IMAGE_FRAMES: readonly ImageFrame[] = ["rounded", "none", "border", "shadow", "card"];
export const IMAGE_LAYOUTS: readonly ImageLayout[] = ["left", "center", "right", "full", "wrap-start", "wrap-end"];
export const WRAPPED_MAX_WIDTH_PERCENT = 45;

export function safeImageAlignment(v: unknown): ImageAlignment {
  return v === "left" || v === "right" || v === "full" ? v : "center";
}
export function safeImageTextWrap(v: unknown): ImageTextWrap {
  return v === "start" || v === "end" ? v : "none";
}
export function safeImageFrame(v: unknown): ImageFrame {
  return IMAGE_FRAMES.includes(v as ImageFrame) ? (v as ImageFrame) : "rounded";
}
/** Missing/invalid values fall back to 100 (Number(null) === 0 must NOT become 20). */
export function safeImageWidthPercent(v: unknown): number {
  return typeof v === "number" && Number.isInteger(v) && v > 0 ? Math.max(20, Math.min(100, v)) : 100;
}

export function imageWidthCss(attrs: Record<string, unknown> | null | undefined): string {
  const wrap = safeImageTextWrap(attrs?.textWrap);
  const alignment = safeImageAlignment(attrs?.alignment);
  const percent = safeImageWidthPercent(attrs?.widthPercent);
  if (wrap !== "none") return `${Math.min(percent, WRAPPED_MAX_WIDTH_PERCENT)}%`;
  if (alignment === "full") return "100%";
  const px = attrs?.width;
  if (typeof px === "number" && Number.isInteger(px) && px >= 50 && px <= 3000) return `${px}px`;
  return `${percent}%`;
}

/** One control instead of two (alignment + wrap) so they can never contradict each other. */
export function imageLayoutFromAttrs(attrs: Record<string, unknown> | null | undefined): ImageLayout {
  const wrap = safeImageTextWrap(attrs?.textWrap);
  if (wrap === "start") return "wrap-start";
  if (wrap === "end") return "wrap-end";
  return safeImageAlignment(attrs?.alignment);
}
export function imageAttrsFromLayout(layout: ImageLayout, currentWidthPercent: number): Record<string, unknown> {
  const capped = currentWidthPercent > WRAPPED_MAX_WIDTH_PERCENT
    ? { widthPercent: 40, width: null, height: null }
    : {};
  switch (layout) {
    case "wrap-start": return { textWrap: "start", alignment: "left", ...capped };
    case "wrap-end":   return { textWrap: "end", alignment: "right", ...capped };
    default:           return { textWrap: "none", alignment: layout };
  }
}

/** Palette checked by hand at >= 4.5:1 on white. Re-verify with a contrast tool if you change it. */
export const TEXT_COLORS = [
  { value: "#102b4c", label: { en: "Navy", fr: "Bleu nuit" } },
  { value: "#475569", label: { en: "Slate gray", fr: "Gris ardoise" } },
  { value: "#0b6f6e", label: { en: "Teal", fr: "Sarcelle" } },
  { value: "#1d4ed8", label: { en: "Blue", fr: "Bleu" } },
  { value: "#7e22ce", label: { en: "Purple", fr: "Violet" } },
  { value: "#b91c1c", label: { en: "Red", fr: "Rouge" } },
  { value: "#b45309", label: { en: "Orange", fr: "Orange" } },
  { value: "#15803d", label: { en: "Green", fr: "Vert" } },
] as const;

const TEXT_COLOR_SET = new Set<string>(TEXT_COLORS.map((c) => c.value));

export function normalizeCssColor(value: string | null | undefined): string | null {
  if (!value) return null;
  const v = value.trim().toLowerCase();
  const hex6 = /^#([0-9a-f]{6})$/.exec(v);
  if (hex6) return `#${hex6[1]}`;
  const hex3 = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(v);
  if (hex3) return `#${hex3[1]}${hex3[1]}${hex3[2]}${hex3[2]}${hex3[3]}${hex3[3]}`;
  const rgb = /^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/.exec(v);
  if (!rgb) return null;
  const parts = rgb.slice(1).map(Number);
  if (parts.some((n) => n > 255)) return null;
  return `#${parts.map((n) => n.toString(16).padStart(2, "0")).join("")}`;
}

/** Only palette colors are ever stored or rendered. */
export function safeTextColor(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const normalized = normalizeCssColor(value);
  return normalized && TEXT_COLOR_SET.has(normalized) ? normalized : null;
}
