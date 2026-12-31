"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from "react";
import type { Editor } from "@tiptap/core";
import { TextSelection } from "@tiptap/pm/state";
import { useEditor, EditorContent } from "@tiptap/react";
import StarterKit from "@tiptap/starter-kit";
import Link from "@tiptap/extension-link";
import Highlight from "@tiptap/extension-highlight";
import TextAlign from "@tiptap/extension-text-align";
import { FontSize, TextStyle } from "@tiptap/extension-text-style";

import type { TipTapDocument, TipTapNode } from "@/lib/learning";
import { RichTextContent } from "@/components/learning/lesson-text-block";
import { createRichImageExtension } from "@/components/admin/lesson-editor/rich-text-extensions";
import styles from "./course-description-editor.module.css";

type Locale = "en" | "fr";

interface CourseDescriptionEditorProps {
  document: TipTapDocument;
  locale: Locale;
  disabled: boolean;
  onChange: (document: TipTapDocument, plainText: string) => void;
}

const EMPTY_DOCUMENT: TipTapDocument = {
  type: "doc",
  content: [{ type: "paragraph" }],
};

const FONT_SIZES = [
  { value: "14px", en: "Small · 14 px", fr: "Petit · 14 px" },
  { value: "16px", en: "Normal · 16 px", fr: "Normal · 16 px" },
  { value: "18px", en: "Large · 18 px", fr: "Grand · 18 px" },
  { value: "20px", en: "Larger · 20 px", fr: "Plus grand · 20 px" },
  { value: "24px", en: "Heading size · 24 px", fr: "Titre · 24 px" },
  { value: "28px", en: "Display size · 28 px", fr: "Affichage · 28 px" },
] as const;

function labels(locale: Locale) {
  return locale === "fr"
    ? {
        paragraph: "Paragraphe",
        headings: "Titres",
        text: "Texte",
        size: "Taille du texte",
        mixed: "Mixte",
        clearSize: "Réinitialiser la taille",
        align: "Alignement",
        left: "Gauche",
        center: "Centrer",
        right: "Droite",
        justify: "Justifier",
        bullet: "Liste à puces",
        ordered: "Liste numérotée",
        indent: "Augmenter le retrait",
        outdent: "Réduire le retrait",
        link: "Lien",
        image: "Image",
        preview: "Aperçu",
        edit: "Modifier",
        url: "Adresse du lien ou de l’image",
        applyLink: "Appliquer le lien",
        insertImage: "Insérer l’image",
        alt: "Texte alternatif",
        caption: "Légende",
        imageLayout: "Présentation de l’image sélectionnée",
        width: "Largeur",
        replace: "Remplacer l’image",
        remove: "Supprimer l’image",
        wrapText: "Habillage du texte",
        wrapNone: "Sans habillage",
        wrapStart: "Image à gauche, texte autour",
        wrapEnd: "Image à droite, texte autour",
        undo: "Annuler",
        redo: "Rétablir",
        hint: "Sélectionnez du texte, puis choisissez une mise en forme. Les listes et images restent adaptées aux écrans mobiles.",
        badUrl: "Utilisez une adresse HTTP ou HTTPS valide, sans identifiants.",
      }
    : {
        paragraph: "Paragraph",
        headings: "Headings",
        text: "Text",
        size: "Text size",
        mixed: "Mixed",
        clearSize: "Reset size",
        align: "Alignment",
        left: "Left",
        center: "Center",
        right: "Right",
        justify: "Justify",
        bullet: "Bulleted list",
        ordered: "Numbered list",
        indent: "Increase indent",
        outdent: "Decrease indent",
        link: "Link",
        image: "Image",
        preview: "Preview",
        edit: "Edit",
        url: "Link or image URL",
        applyLink: "Apply link",
        insertImage: "Insert image",
        alt: "Alternative text",
        caption: "Caption",
        imageLayout: "Selected image layout",
        width: "Width",
        replace: "Replace image",
        remove: "Remove image",
        wrapText: "Text wrapping",
        wrapNone: "No wrapping",
        wrapStart: "Image left, text around",
        wrapEnd: "Image right, text around",
        undo: "Undo",
        redo: "Redo",
        hint: "Select text, then choose a format. Lists and images stay responsive on small screens.",
        badUrl: "Enter a valid HTTP or HTTPS address without credentials.",
      };
}

function selectionFontSize(editor: Editor): string {
  const { from, to, empty } = editor.state.selection;
  if (empty) {
    const current = editor.getAttributes("textStyle").fontSize;
    return typeof current === "string" && FONT_SIZES.some((item) => item.value === current)
      ? current
      : "16px";
  }

  const values = new Set<string>();
  editor.state.doc.nodesBetween(from, to, (node) => {
    if (!node.isText) return;
    const mark = node.marks.find((item) => item.type.name === "textStyle");
    const value = mark?.attrs.fontSize;
    values.add(typeof value === "string" ? value : "16px");
  });

  if (values.size > 1) return "mixed";
  const value = values.values().next().value;
  return typeof value === "string" && FONT_SIZES.some((item) => item.value === value)
    ? value
    : "16px";
}

function safeExternalUrl(value: string): string | null {
  try {
    const url = new URL(value.trim());
    if (!(["http:", "https:"].includes(url.protocol)) || url.username || url.password) return null;
    return url.toString();
  } catch {
    return null;
  }
}

function plainText(document: TipTapDocument): string {
  const visit = (node: TipTapNode): string => {
    if (!node || typeof node !== "object") return "";
    if ("text" in node && typeof node.text === "string") return node.text;
    if (!Array.isArray(node.content)) return "";
    const children = node.content.map(visit);
    return children.filter(Boolean).join(node.type === "listItem" ? " " : "\n");
  };

  return (document.content ?? []).map(visit).filter(Boolean).join("\n\n").trim();
}

export default function CourseDescriptionEditor({ document, locale, disabled, onChange }: CourseDescriptionEditorProps) {
  const t = labels(locale);
  const [isPreview, setIsPreview] = useState(false);
  const [isLinkPanelOpen, setIsLinkPanelOpen] = useState(false);
  const [isImagePanelOpen, setIsImagePanelOpen] = useState(false);
  const [urlInput, setUrlInput] = useState("");
  const [altInput, setAltInput] = useState("");
  const [urlError, setUrlError] = useState("");
  const [selectionVersion, setSelectionVersion] = useState(0);
  const replacePositionRef = useRef<number | null>(null);
  const onChangeRef = useRef(onChange);
  const lastEditorDocumentRef = useRef(JSON.stringify(document));
  const savedTextSelectionRef = useRef<{
    from: number;
    to: number;
  } | null>(null);

  useEffect(() => {
    onChangeRef.current = onChange;
  }, [onChange]);

  const editor = useEditor({
    extensions: [
      StarterKit.configure({
        heading: { levels: [2, 3, 4, 5, 6] },
        link: false,
      }),
      TextStyle,
      FontSize.configure({ types: ["textStyle"] }),
      TextAlign.configure({
        types: ["paragraph", "heading"],
        alignments: ["left", "center", "right", "justify"],
      }),
      Link.configure({
        autolink: false,
        linkOnPaste: false,
        openOnClick: false,
        protocols: ["http", "https", "mailto"],
        isAllowedUri: (url, context) => /^(https?:\/\/|mailto:)/i.test(url) && context.defaultValidate(url),
      }),
      Highlight.configure({ multicolor: true }),
      createRichImageExtension(false),
    ],
    content: document ?? EMPTY_DOCUMENT,
    immediatelyRender: false,
    onSelectionUpdate: ({ editor: currentEditor }) => {
      setSelectionVersion((version) => version + 1);

      replacePositionRef.current = currentEditor.isActive("image")
        ? currentEditor.state.selection.from
        : null;
    },
    onTransaction: () => {
      setSelectionVersion((version) => version + 1);
    },
    onUpdate: ({ editor: currentEditor }) => {
      const next = currentEditor.getJSON() as TipTapDocument;
      lastEditorDocumentRef.current = JSON.stringify(next);
      onChangeRef.current(next, plainText(next));
    },
  });

  const rememberTextSelection = useCallback(() => {
    if (!editor) return;

    const selection = editor.state.selection;

    savedTextSelectionRef.current =
      selection instanceof TextSelection
        ? {
            from: selection.from,
            to: selection.to,
          }
        : null;
  }, [editor]);

  const restoreTextSelection = useCallback(() => {
    if (!editor) return;

    const saved = savedTextSelectionRef.current;

    if (!saved) {
      editor.commands.focus();
      return;
    }

    const maxPosition = editor.state.doc.content.size;

    const from = Math.max(
      1,
      Math.min(saved.from, maxPosition)
    );

    const to = Math.max(
      from,
      Math.min(saved.to, maxPosition)
    );

    editor
      .chain()
      .focus()
      .setTextSelection({ from, to })
      .run();

    savedTextSelectionRef.current = null;
  }, [editor]);

  useEffect(() => {
    if (!editor) return;
    const next = JSON.stringify(document ?? EMPTY_DOCUMENT);
    if (next === lastEditorDocumentRef.current) return;
    lastEditorDocumentRef.current = next;
    editor.commands.setContent(document ?? EMPTY_DOCUMENT, { emitUpdate: false });
  }, [document, editor]);

  useEffect(() => {
    editor?.setEditable(!disabled);
  }, [disabled, editor]);

  const activeFontSize = useMemo(
    () => (editor ? selectionFontSize(editor) : "16px"),
    // Tiptap selection changes are represented by this counter for toolbar updates.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [editor, selectionVersion]
  );

  const imageAttributes = editor?.getAttributes("image") ?? {};
  const imageSelected = Boolean(editor?.isActive("image"));

  const updateImage = useCallback((attributes: Record<string, unknown>) => {
    if (!editor) return;
    const position = replacePositionRef.current;
    if (position !== null) {
      editor.commands.command(({ tr, state, dispatch }) => {
        const node = state.doc.nodeAt(position);
        if (!node || node.type.name !== "image") return false;
        tr.setNodeMarkup(position, undefined, { ...node.attrs, ...attributes });
        dispatch?.(tr);
        return true;
      });
      return;
    }
    editor.chain().focus().updateAttributes("image", attributes).run();
  }, [editor]);

  const removeSelectedImage = useCallback(() => {
    if (!editor) return;

    const position = replacePositionRef.current;

    if (position === null) {
      editor.chain().focus().deleteSelection().run();
      return;
    }

    editor.commands.command(({ tr, state, dispatch }) => {
      const node = state.doc.nodeAt(position);

      if (!node || node.type.name !== "image") {
        return false;
      }

      tr.delete(position, position + node.nodeSize);

      dispatch?.(tr);

      return true;
    });

    replacePositionRef.current = null;
  }, [editor]);

  const applyLink = useCallback(() => {
    if (!editor || disabled) return;
    const value = urlInput.trim();
    if (!value) {
      editor.chain().focus().unsetLink().run();
      setIsLinkPanelOpen(false);
      setUrlError("");
      return;
    }

    const safeUrl = safeExternalUrl(value);
    if (!safeUrl) {
      setUrlError(t.badUrl);
      return;
    }

    editor.chain().focus().setLink({ href: safeUrl, target: "_blank", rel: "noopener noreferrer" }).run();
    setIsLinkPanelOpen(false);
    setUrlError("");
  }, [disabled, editor, t.badUrl, urlInput]);

  const insertImage = useCallback(() => {
    if (!editor || disabled) return;
    const safeUrl = safeExternalUrl(urlInput);
    if (!safeUrl) {
      setUrlError(t.badUrl);
      return;
    }

    const position = replacePositionRef.current;
    if (position !== null) {
      editor.commands.command(({ tr, state, dispatch }) => {
        const node = state.doc.nodeAt(position);
        if (!node || node.type.name !== "image") return false;
        tr.setNodeMarkup(position, undefined, {
          ...node.attrs,
          src: safeUrl,
          alt: altInput.trim(),
          width: null,
          height: null,
        });
        dispatch?.(tr);
        return true;
      });
    } else {
      editor.chain().focus().insertContent({
        type: "image",
        attrs: { src: safeUrl, alt: altInput.trim() || null },
      }).run();
    }

    replacePositionRef.current = null;
    setIsImagePanelOpen(false);
    setUrlInput("");
    setAltInput("");
    setUrlError("");
  }, [altInput, disabled, editor, t.badUrl, urlInput]);

  if (!editor) {
    return <div className="min-h-48 rounded-xl border border-slate-200 bg-slate-50 p-5 text-sm text-slate-500">{locale === "fr" ? "Préparation de l’éditeur…" : "Preparing editor…"}</div>;
  }

  return (
    <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
      <div className={`${styles.editorToolbar} justify-between`}>
        <div className={styles.editorToolbarControls} role="toolbar" aria-label={t.text}>
          <select
            aria-label={t.headings}
            value={editor.isActive("heading") ? String(editor.getAttributes("heading").level) : "paragraph"}
            disabled={disabled || isPreview}
            onFocus={rememberTextSelection}
            onPointerDown={rememberTextSelection}
            onChange={(event) => {
              const value = event.currentTarget.value;

              restoreTextSelection();

              if (value === "paragraph") {
                editor.chain().focus().setParagraph().run();
              } else {
                editor
                  .chain()
                  .focus()
                  .toggleHeading({
                    level: Number(value) as 2 | 3 | 4 | 5 | 6,
                  })
                  .run();
              }
            }}
            className="min-h-9 max-w-36 rounded-lg border border-slate-200 bg-white px-2 text-xs font-semibold text-slate-700"
          >
            <option value="paragraph">{t.paragraph}</option>
            {[2, 3, 4].map((level) => <option key={level} value={level}>{locale === "fr" ? `Titre ${level}` : `Heading ${level}`}</option>)}
          </select>

          <select
            aria-label={t.size}
            value={activeFontSize}
            disabled={disabled || isPreview}
            onFocus={rememberTextSelection}
            onPointerDown={rememberTextSelection}
            onChange={(event) => {
              const value = event.currentTarget.value;

              restoreTextSelection();

              if (value === "clear") {
                editor.chain().focus().unsetFontSize().run();
              } else if (value !== "mixed") {
                editor.chain().focus().setFontSize(value).run();
              }
            }}
            className="min-h-9 max-w-40 rounded-lg border border-slate-200 bg-white px-2 text-xs font-semibold text-slate-700"
          >
            {activeFontSize === "mixed" && <option value="mixed">{t.mixed}</option>}
            {FONT_SIZES.map((item) => <option key={item.value} value={item.value}>{item[locale]}</option>)}
            <option value="clear">{t.clearSize}</option>
          </select>

          <ToolbarButton label="Bold" active={editor.isActive("bold")} disabled={disabled || isPreview} onClick={() => editor.chain().focus().toggleBold().run()} onMouseDown={preserveSelection}><strong>B</strong></ToolbarButton>
          <ToolbarButton label="Italic" active={editor.isActive("italic")} disabled={disabled || isPreview} onClick={() => editor.chain().focus().toggleItalic().run()} onMouseDown={preserveSelection}><em>I</em></ToolbarButton>
          <ToolbarButton label="Underline" active={editor.isActive("underline")} disabled={disabled || isPreview} onClick={() => editor.chain().focus().toggleUnderline().run()} onMouseDown={preserveSelection}><u>U</u></ToolbarButton>
          <ToolbarButton label="Strikethrough" active={editor.isActive("strike")} disabled={disabled || isPreview} onClick={() => editor.chain().focus().toggleStrike().run()} onMouseDown={preserveSelection}><s>S</s></ToolbarButton>
          <ToolbarButton label={t.left} active={editor.isActive({ textAlign: "left" })} disabled={disabled || isPreview} onClick={() => editor.chain().focus().setTextAlign("left").run()} onMouseDown={preserveSelection}>↤</ToolbarButton>
          <ToolbarButton label={t.center} active={editor.isActive({ textAlign: "center" })} disabled={disabled || isPreview} onClick={() => editor.chain().focus().setTextAlign("center").run()} onMouseDown={preserveSelection}>↔</ToolbarButton>
          <ToolbarButton label={t.right} active={editor.isActive({ textAlign: "right" })} disabled={disabled || isPreview} onClick={() => editor.chain().focus().setTextAlign("right").run()} onMouseDown={preserveSelection}>↦</ToolbarButton>
          <ToolbarButton label={t.justify} active={editor.isActive({ textAlign: "justify" })} disabled={disabled || isPreview} onClick={() => editor.chain().focus().setTextAlign("justify").run()} onMouseDown={preserveSelection}>≋</ToolbarButton>
          <ToolbarButton label={t.bullet} active={editor.isActive("bulletList")} disabled={disabled || isPreview || !editor.can().toggleBulletList()} onClick={() => editor.chain().focus().toggleBulletList().run()} onMouseDown={preserveSelection}>• List</ToolbarButton>
          <ToolbarButton label={t.ordered} active={editor.isActive("orderedList")} disabled={disabled || isPreview || !editor.can().toggleOrderedList()} onClick={() => editor.chain().focus().toggleOrderedList().run()} onMouseDown={preserveSelection}>1. List</ToolbarButton>
          <ToolbarButton label={t.indent} disabled={disabled || isPreview || !editor.can().sinkListItem("listItem")} onClick={() => editor.chain().focus().sinkListItem("listItem").run()} onMouseDown={preserveSelection}>→</ToolbarButton>
          <ToolbarButton label={t.outdent} disabled={disabled || isPreview || !editor.can().liftListItem("listItem")} onClick={() => editor.chain().focus().liftListItem("listItem").run()} onMouseDown={preserveSelection}>←</ToolbarButton>
          <ToolbarButton label={t.link} active={editor.isActive("link") || isLinkPanelOpen} disabled={disabled || isPreview} onClick={() => {
            setUrlInput(String(editor.getAttributes("link").href ?? ""));
            setIsLinkPanelOpen((open) => !open);
            setIsImagePanelOpen(false);
          }} onMouseDown={preserveSelection}>↗</ToolbarButton>
          <ToolbarButton label={t.image} active={imageSelected || isImagePanelOpen} disabled={disabled || isPreview} onClick={() => {
            const selection = editor.state.selection;
            replacePositionRef.current = editor.isActive("image") ? selection.from : null;
            setAltInput(String(imageAttributes.alt ?? ""));
            setUrlInput("");
            setIsImagePanelOpen((open) => !open);
            setIsLinkPanelOpen(false);
          }} onMouseDown={preserveSelection}>▧</ToolbarButton>
          <ToolbarButton label={t.undo} disabled={disabled || isPreview || !editor.can().undo()} onClick={() => editor.chain().focus().undo().run()} onMouseDown={preserveSelection}>↶</ToolbarButton>
          <ToolbarButton label={t.redo} disabled={disabled || isPreview || !editor.can().redo()} onClick={() => editor.chain().focus().redo().run()} onMouseDown={preserveSelection}>↷</ToolbarButton>
        </div>
        <div className="flex shrink-0 gap-1 rounded-lg border border-slate-200 bg-white p-1">
          <button type="button" aria-pressed={!isPreview} onClick={() => setIsPreview(false)} className={`min-h-8 rounded-md px-2.5 text-xs font-bold ${!isPreview ? "bg-[#092443] text-white" : "text-slate-600 hover:bg-slate-50"}`}>{t.edit}</button>
          <button type="button" aria-pressed={isPreview} onClick={() => setIsPreview(true)} className={`min-h-8 rounded-md px-2.5 text-xs font-bold ${isPreview ? "bg-[#092443] text-white" : "text-slate-600 hover:bg-slate-50"}`}>{t.preview}</button>
        </div>
      </div>

      {imageSelected && !isPreview && (
        <div aria-label={t.imageLayout} className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-teal-50/70 px-3 py-2">
          <span className="text-[11px] font-bold text-teal-950">{t.imageLayout}</span>
          <label className="text-[11px] text-slate-600">
            {t.width}
            <select
              value={String(imageAttributes.widthPercent ?? 100)}
              onChange={(event) => updateImage({ widthPercent: Number(event.target.value), width: null, height: null })}
              className="ms-1 min-h-8 rounded-md border border-slate-200 bg-white px-2 text-xs"
            >
              {!([25, 50, 75, 100] as number[]).includes(Number(imageAttributes.widthPercent ?? 100)) && (
                <option value={Number(imageAttributes.widthPercent)}>{Number(imageAttributes.widthPercent)}%</option>
              )}
              {[25, 50, 75, 100].map((value) => <option key={value} value={value}>{value}%</option>)}
            </select>
          </label>
          {(["left", "center", "right", "full"] as const).map((alignment) => (
            <button
              key={alignment}
              type="button"
              aria-pressed={imageAttributes.alignment === alignment}
              onMouseDown={preserveSelection}
              onClick={() => updateImage({ alignment })}
              className={`min-h-8 rounded-md border px-2 text-xs font-semibold ${imageAttributes.alignment === alignment ? "border-teal-700 bg-white text-teal-900" : "border-slate-200 bg-white text-slate-700"}`}
            >
              {alignment === "left" ? t.left : alignment === "center" ? t.center : alignment === "right" ? t.right : "100%"}
            </button>
          ))}
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-xs font-semibold text-slate-600">
              {t.wrapText}
            </span>

            {(["none", "start", "end"] as const).map((wrap) => {
              const active = (imageAttributes.textWrap ?? "none") === wrap;

              return (
                <button
                  key={wrap}
                  type="button"
                  aria-pressed={active}
                  onMouseDown={preserveSelection}
                  onClick={() => {
                    const currentWidth = Number(imageAttributes.widthPercent ?? 100);

                    updateImage({
                      textWrap: wrap,
                      ...(wrap !== "none" && currentWidth > 45
                        ? {
                            widthPercent: 40,
                            width: null,
                            height: null,
                          }
                        : {}),
                    });
                  }}
                  className={`min-h-8 rounded-md border px-2.5 text-xs font-semibold transition ${
                    active
                      ? "border-teal-700 bg-teal-50 text-teal-900"
                      : "border-slate-200 bg-white text-slate-700 hover:border-teal-500"
                  }`}
                >
                  {wrap === "none"
                    ? t.wrapNone
                    : wrap === "start"
                      ? t.wrapStart
                      : t.wrapEnd}
                </button>
              );
            })}
          </div>
          <label className="min-w-36 flex-1 text-[11px] text-slate-600">
            {t.alt}
            <input value={String(imageAttributes.alt ?? "")} onChange={(event) => updateImage({ alt: event.target.value })} className="mt-1 min-h-8 w-full rounded-md border border-slate-200 bg-white px-2 text-xs" />
          </label>
          <label className="min-w-36 flex-1 text-[11px] text-slate-600">
            {t.caption}
            <input value={String(imageAttributes.caption ?? "")} onChange={(event) => updateImage({ caption: event.target.value })} className="mt-1 min-h-8 w-full rounded-md border border-slate-200 bg-white px-2 text-xs" />
          </label>
          <button type="button" onMouseDown={preserveSelection} onClick={() => {
            replacePositionRef.current = editor.state.selection.from;
            setUrlInput("");
            setAltInput(String(imageAttributes.alt ?? ""));
            setIsImagePanelOpen(true);
          }} className="min-h-8 rounded-md border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700">{t.replace}</button>
          <button type="button" onMouseDown={preserveSelection} onClick={removeSelectedImage} className="min-h-8 rounded-md border border-rose-200 bg-white px-2.5 text-xs font-semibold text-rose-700">{t.remove}</button>
        </div>
      )}

      {isLinkPanelOpen && !isPreview && (
        <div className="flex flex-wrap items-end gap-2 border-b border-slate-200 bg-slate-50 p-3">
          <label className="min-w-56 flex-1 text-xs font-semibold text-slate-700">
            {t.url}
            <input value={urlInput} onChange={(event) => setUrlInput(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm" placeholder="https://example.com" />
          </label>
          <button type="button" onMouseDown={preserveSelection} onClick={applyLink} className="min-h-10 rounded-lg bg-[#092443] px-3 text-xs font-bold text-white">{t.applyLink}</button>
          {urlError && <p role="alert" className="w-full text-xs text-rose-700">{urlError}</p>}
        </div>
      )}

      {isImagePanelOpen && !isPreview && (
        <div className="grid gap-2 border-b border-slate-200 bg-slate-50 p-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end">
          <label className="text-xs font-semibold text-slate-700">
            {t.url}
            <input value={urlInput} onChange={(event) => setUrlInput(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm" placeholder="https://example.com/image.webp" />
          </label>
          <label className="text-xs font-semibold text-slate-700">
            {t.alt}
            <input value={altInput} onChange={(event) => setAltInput(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm" />
          </label>
          <button type="button" onMouseDown={preserveSelection} onClick={insertImage} className="min-h-10 rounded-lg bg-[#0e8988] px-3 text-xs font-bold text-white">{t.insertImage}</button>
          {urlError && <p role="alert" className="text-xs text-rose-700 sm:col-span-3">{urlError}</p>}
        </div>
      )}

      <div className="min-h-64 p-3 sm:p-5">
        {isPreview ? (
          <RichTextContent content={editor.getJSON() as TipTapDocument} locale={locale} baseFontSize="base" className={styles.previewSurface} />
        ) : (
          <EditorContent
            editor={editor}
            className={styles.editorSurface}
            dir="auto"
          />
        )}
      </div>
      {!isPreview && <p className="border-t border-slate-100 bg-slate-50 px-3 py-2 text-[11px] text-slate-500 sm:px-5">{t.hint}</p>}
    </div>
  );
}

function preserveSelection(event: MouseEvent<HTMLButtonElement>) {
  event.preventDefault();
}

function ToolbarButton({
  label,
  active = false,
  disabled = false,
  onClick,
  onMouseDown,
  children,
}: {
  label: string;
  active?: boolean;
  disabled?: boolean;
  onClick: () => void;
  onMouseDown: (event: MouseEvent<HTMLButtonElement>) => void;
  children: ReactNode;
}) {
  return (
    <button
      type="button"
      aria-label={label}
      aria-pressed={active}
      disabled={disabled}
      onMouseDown={onMouseDown}
      onClick={onClick}
      className={`min-h-9 rounded-lg border px-2.5 text-xs font-semibold transition ${active ? "border-teal-200 bg-teal-50 text-teal-800" : "border-transparent text-slate-600 hover:border-slate-200 hover:bg-white"} disabled:cursor-not-allowed disabled:opacity-40`}
    >
      {children}
    </button>
  );
}
