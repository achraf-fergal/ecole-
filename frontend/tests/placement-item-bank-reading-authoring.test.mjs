import test from "node:test";
import assert from "node:assert/strict";
import {
  buildPlacementItemBankReadingContent,
  createPlacementItemBankReadingBlock,
  readPlacementItemBankReadingBlocks,
} from "../lib/placement-item-bank-reading-authoring.mjs";

test("Reading blocks round-trip headings, paragraphs and lists in their original order", () => {
  const original = {
    blocks: [
      { type: "heading", text: "A day in the city" },
      { type: "paragraph", text: "Mina travels by bus every morning." },
      { type: "list", items: ["She buys a ticket.", "She reads on the journey."] },
      { type: "paragraph", text: "The trip takes twenty minutes." },
    ],
  };

  const draft = readPlacementItemBankReadingBlocks(original);
  assert.deepEqual(draft.map(block => block.type), ["heading", "paragraph", "list", "paragraph"]);
  assert.deepEqual(buildPlacementItemBankReadingContent(draft), original);
});

test("Reading authoring supports creating and editing each block kind", () => {
  const heading = createPlacementItemBankReadingBlock("heading");
  const paragraph = createPlacementItemBankReadingBlock("paragraph");
  const list = createPlacementItemBankReadingBlock("list");
  assert.equal(heading.type, "heading");
  assert.equal(paragraph.type, "paragraph");
  assert.equal(list.type, "list");

  assert.deepEqual(buildPlacementItemBankReadingContent([
    { ...heading, text: "Heading" },
    { ...paragraph, text: "Paragraph text" },
    { ...list, items_text: "First item\nSecond item" },
  ]), {
    blocks: [
      { type: "heading", text: "Heading" },
      { type: "paragraph", text: "Paragraph text" },
      { type: "list", items: ["First item", "Second item"] },
    ],
  });
});

test("Reading authoring drops empty editor rows and rejects an empty passage", () => {
  const content = buildPlacementItemBankReadingContent([
    { client_id: "heading", type: "heading", text: "  " },
    { client_id: "paragraph", type: "paragraph", text: " Keep this paragraph. " },
    { client_id: "list", type: "list", items_text: "First item\n\n Second item " },
  ]);
  assert.deepEqual(content, {
    blocks: [
      { type: "paragraph", text: "Keep this paragraph." },
      { type: "list", items: ["First item", "Second item"] },
    ],
  });
  assert.throws(() => buildPlacementItemBankReadingContent([]), /at least one non-empty heading, paragraph or list item/);
});
