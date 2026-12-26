import { createClientId } from "./exercise-authoring.mjs";

/**
 * @typedef {{ client_id: string; type: "heading" | "paragraph"; text: string }} ReadingTextBlockDraft
 * @typedef {{ client_id: string; type: "list"; items_text: string }} ReadingListBlockDraft
 * @typedef {ReadingTextBlockDraft | ReadingListBlockDraft} BankReadingBlockDraft
 */

/** @param {"heading" | "paragraph" | "list"} type @returns {BankReadingBlockDraft} */
export function createPlacementItemBankReadingBlock(type) {
  const client_id = createClientId("bank_reading_block");
  return type === "list"
    ? { client_id, type, items_text: "" }
    : { client_id, type, text: "" };
}

/** @param {{ blocks?: Array<{ type?: string; text?: unknown; items?: unknown[] }> } | null | undefined} readingContent
 * @returns {BankReadingBlockDraft[]}
 */
export function readPlacementItemBankReadingBlocks(readingContent) {
  if (!Array.isArray(readingContent?.blocks)) return [];

  return readingContent.blocks.flatMap(block => {
    if (!block || typeof block !== "object") return [];
    const client_id = createClientId("bank_reading_block");

    if (block.type === "list") {
      return [{
        client_id,
        type: "list",
        items_text: Array.isArray(block.items) ? block.items.map(item => String(item ?? "")).join("\n") : "",
      }];
    }

    if (block.type === "heading" || block.type === "paragraph") {
      return [{
        client_id,
        type: block.type,
        text: String(block.text ?? ""),
      }];
    }

    return [];
  });
}

/** @param {BankReadingBlockDraft[]} drafts
 * @returns {{ blocks: Array<{ type: "heading" | "paragraph"; text: string } | { type: "list"; items: string[] }> }}
 */
export function buildPlacementItemBankReadingContent(drafts) {
  const blocks = [];

  for (const draft of Array.isArray(drafts) ? drafts : []) {
    if (draft?.type === "list") {
      const items = String(draft.items_text ?? "")
        .split(/\r?\n/)
        .map(item => item.trim())
        .filter(Boolean);
      if (items.length > 0) blocks.push({ type: "list", items });
      continue;
    }

    if (draft?.type === "heading" || draft?.type === "paragraph") {
      const text = String(draft.text ?? "").trim();
      if (text.length > 0) blocks.push({ type: draft.type, text });
    }
  }

  if (blocks.length === 0) {
    throw new Error("Add at least one non-empty heading, paragraph or list item to the Reading passage.");
  }

  return { blocks };
}
