import type { Editor } from "@tiptap/core";
import {
  applyBlockStyle as applyBlockStyleImpl,
  getActiveBlockStyle as getActiveBlockStyleImpl,
  getBlockStyleOptions as getBlockStyleOptionsImpl,
  getBlockStyleTriggerLabel as getBlockStyleTriggerLabelImpl,
} from "./rich-text-block-styles.mjs";

export type BlockStyleId =
  | "paragraph"
  | "heading-1"
  | "heading-2"
  | "heading-3"
  | "heading-4"
  | "heading-5"
  | "heading-6";

export type ActiveBlockStyle = BlockStyleId | "mixed" | "other";

export interface BlockStyleOption {
  id: BlockStyleId;
  level?: 1 | 2 | 3 | 4 | 5 | 6;
  label: string;
  description: string;
  tagLabel: string;
  previewClassName: string;
}

export function getBlockStyleOptions(locale: "en" | "fr" = "en"): BlockStyleOption[] {
  return getBlockStyleOptionsImpl(locale) as BlockStyleOption[];
}

export function getActiveBlockStyle(editor: Editor): ActiveBlockStyle {
  return getActiveBlockStyleImpl(editor) as ActiveBlockStyle;
}

export function getBlockStyleTriggerLabel(
  activeStyle: ActiveBlockStyle,
  locale: "en" | "fr" = "en"
): string {
  return getBlockStyleTriggerLabelImpl(activeStyle, locale);
}

export function applyBlockStyle(editor: Editor, styleId: BlockStyleId): boolean {
  return applyBlockStyleImpl(editor, styleId);
}
