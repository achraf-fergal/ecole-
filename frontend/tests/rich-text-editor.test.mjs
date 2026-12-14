import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import { getSchema } from "@tiptap/core";
import StarterKit from "@tiptap/starter-kit";
import Highlight from "@tiptap/extension-highlight";
import Link from "@tiptap/extension-link";
import TextAlign from "@tiptap/extension-text-align";
import { FontSize, TextStyle } from "@tiptap/extension-text-style";
import { EditorState, TextSelection } from "@tiptap/pm/state";
import { setBlockType, splitBlock } from "@tiptap/pm/commands";
import {
  applyBlockStyle,
  getActiveBlockStyle,
  getBlockStyleOptions,
  getBlockStyleTriggerLabel,
} from "../lib/rich-text-block-styles.mjs";

const schema = getSchema([
  StarterKit.configure({
    heading: { levels: [1, 2, 3, 4, 5, 6] },
    link: false,
  }),
  TextStyle,
  FontSize.configure({ types: ["textStyle"] }),
  TextAlign.configure({
    types: ["paragraph", "heading"],
    alignments: ["left", "center", "right", "justify"],
  }),
  Link,
  Highlight.configure({ multicolor: true }),
]);

/**
 * Lightweight Tiptap-compatible Editor harness backed by real ProseMirror EditorState
 * so block-style commands, selection preservation, and Enter/splitBlock behavior
 * can be verified deterministically in Node.
 */
function createHeadlessEditor(initialJson) {
  let state = EditorState.create({
    doc: schema.nodeFromJSON(initialJson),
    schema,
  });

  const dispatch = (tr) => {
    state = state.apply(tr);
  };

  const editor = {
    get state() {
      return state;
    },
    getJSON() {
      return state.doc.toJSON();
    },
    chain() {
      let currentTr = state.tr;
      const runCommand = (cmd) => {
        const tempState = EditorState.create({
          doc: currentTr.doc,
          selection: currentTr.selection,
          schema,
        });
        let ok = false;
        cmd(tempState, (tr) => {
          currentTr = tr;
          ok = true;
        });
        return ok;
      };
      const chainApi = {
        focus() {
          return chainApi;
        },
        setParagraph() {
          runCommand(setBlockType(schema.nodes.paragraph));
          return chainApi;
        },
        setHeading({ level }) {
          runCommand(setBlockType(schema.nodes.heading, { level }));
          return chainApi;
        },
        run() {
          dispatch(currentTr);
          return true;
        },
      };
      return chainApi;
    },
    pressEnter() {
      return splitBlock(state, dispatch);
    },
    setSelection(from, to = from) {
      const tr = state.tr.setSelection(TextSelection.create(state.doc, from, to));
      dispatch(tr);
    },
  };

  return editor;
}

test("Block Style options include Paragraph, Section Title (H3), Subheading (H4), Minor Heading (H5), and Document Title (H1)", () => {
  const options = getBlockStyleOptions("en");
  assert.deepEqual(
    options.map((o) => o.id),
    ["paragraph", "heading-3", "heading-4", "heading-5", "heading-1"]
  );
  assert.equal(options[1].label, "Section Title");
  assert.equal(options[1].tagLabel, "H3");
});

test("Paragraph -> H3 -> H4 -> Paragraph transitions work explicitly and preserve selection", () => {
  const editor = createHeadlessEditor({
    type: "doc",
    content: [
      { type: "paragraph", content: [{ type: "text", text: "Hello world" }] },
    ],
  });

  // Select "world" (positions 7..12)
  editor.setSelection(7, 12);
  assert.equal(getActiveBlockStyle(editor), "paragraph");

  // Paragraph -> H3
  applyBlockStyle(editor, "heading-3");
  assert.equal(editor.getJSON().content[0].type, "heading");
  assert.equal(editor.getJSON().content[0].attrs.level, 3);
  assert.equal(getActiveBlockStyle(editor), "heading-3");
  assert.equal(editor.state.selection.from, 7);
  assert.equal(editor.state.selection.to, 12);

  // H3 -> H4
  applyBlockStyle(editor, "heading-4");
  assert.equal(editor.getJSON().content[0].type, "heading");
  assert.equal(editor.getJSON().content[0].attrs.level, 4);
  assert.equal(getActiveBlockStyle(editor), "heading-4");
  assert.equal(editor.state.selection.from, 7);
  assert.equal(editor.state.selection.to, 12);

  // H4 -> Paragraph (explicit conversion)
  applyBlockStyle(editor, "paragraph");
  assert.equal(editor.getJSON().content[0].type, "paragraph");
  assert.equal(getActiveBlockStyle(editor), "paragraph");
  assert.equal(editor.state.selection.from, 7);
  assert.equal(editor.state.selection.to, 12);
});

test("Mixed selection across Paragraph and Heading reports 'mixed'", () => {
  const editor = createHeadlessEditor({
    type: "doc",
    content: [
      { type: "heading", attrs: { level: 3 }, content: [{ type: "text", text: "Title" }] },
      { type: "paragraph", content: [{ type: "text", text: "Body" }] },
    ],
  });

  editor.setSelection(2, 10);
  assert.equal(getActiveBlockStyle(editor), "mixed");
  assert.equal(getBlockStyleTriggerLabel("mixed", "en"), "Mixed styles");
});

test("Enter inside heading creates paragraph at end, and Enter twice exits empty heading to paragraph", () => {
  const editor = createHeadlessEditor({
    type: "doc",
    content: [
      { type: "heading", attrs: { level: 3 }, content: [{ type: "text", text: "Section" }] },
    ],
  });

  // Cursor at end of H3 ("Section" ends at pos 8)
  editor.setSelection(8);
  editor.pressEnter();
  let json = editor.getJSON();
  assert.equal(json.content.length, 2);
  assert.equal(json.content[0].type, "heading");
  assert.equal(json.content[0].attrs.level, 3);
  assert.equal(json.content[1].type, "paragraph");

  // Cursor inside an empty H3 -> Enter exits to paragraph
  const emptyHeadingEditor = createHeadlessEditor({
    type: "doc",
    content: [{ type: "heading", attrs: { level: 3 } }],
  });
  emptyHeadingEditor.setSelection(1);
  emptyHeadingEditor.pressEnter();
  json = emptyHeadingEditor.getJSON();
  assert.equal(json.content[1].type, "paragraph");
  assert.equal(getActiveBlockStyle(emptyHeadingEditor), "paragraph");
});

test("Legacy textStyle.fontSize JSON loads and round-trips without data loss, and new blocks emit no fontSize marks", () => {
  const legacyDoc = {
    type: "doc",
    content: [
      {
        type: "paragraph",
        content: [
          {
            type: "text",
            text: "Legacy sized text",
            marks: [{ type: "textStyle", attrs: { fontSize: "20px" } }],
          },
        ],
      },
    ],
  };

  const editor = createHeadlessEditor(legacyDoc);
  const roundTripped = editor.getJSON();
  assert.equal(
    roundTripped.content[0].content[0].marks[0].attrs.fontSize,
    "20px"
  );

  // New heading block via Block Style emits no fontSize marks
  const freshEditor = createHeadlessEditor({
    type: "doc",
    content: [{ type: "paragraph", content: [{ type: "text", text: "New section" }] }],
  });
  freshEditor.setSelection(1);
  applyBlockStyle(freshEditor, "heading-3");
  const serialized = JSON.stringify(freshEditor.getJSON());
  assert.equal(serialized.includes("fontSize"), false);
  assert.equal(serialized.includes("textStyle"), false);
});

test("Learner-facing LessonTextBlock uses semantic h1-h6 and shared lesson-prose typography", () => {
  const source = fs.readFileSync(
    new URL("../components/learning/lesson-text-block.tsx", import.meta.url),
    "utf8"
  );
  assert.match(source, /const HeadingTag = `h\$\{level\}`/);
  assert.match(source, /lesson-prose/);
  assert.equal(source.includes('role="heading"'), false);
  assert.equal(source.includes("aria-level={6}"), false);
});

test("RichTextEditor removes pixel font-size selector, adds BlockStyleSelector, and supports immediate preview", () => {
  const source = fs.readFileSync(
    new URL("../components/admin/lesson-editor/rich-text-editor.tsx", import.meta.url),
    "utf8"
  );
  assert.equal(source.includes("lesson-font-size"), false);
  assert.equal(source.includes("FONT_SIZE_OPTIONS"), false);
  assert.match(source, /BlockStyleSelector/);
  assert.match(source, /RichTextContent/);
  assert.match(source, /onDocumentChange/);
  assert.match(source, /lesson-prose/);
});

test("globals.css defines responsive shared .lesson-prose typography system", () => {
  const css = fs.readFileSync(new URL("../app/globals.css", import.meta.url), "utf8");
  assert.match(css, /\.lesson-prose\s*\{/);
  assert.match(css, /\.lesson-prose h1\s*\{/);
  assert.match(css, /\.lesson-prose h6\s*\{/);
  assert.match(css, /clamp\(/);
});
