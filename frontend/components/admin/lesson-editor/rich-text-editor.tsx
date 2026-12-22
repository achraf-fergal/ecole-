"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { EditorContent, useEditor } from "@tiptap/react";
import type { Editor } from "@tiptap/core";
import { NodeSelection } from "@tiptap/pm/state";
import FileHandler from "@tiptap/extension-file-handler";
import Link from "@tiptap/extension-link";
import Highlight from "@tiptap/extension-highlight";
import TextAlign from "@tiptap/extension-text-align";
import { FontSize, TextStyle } from "@tiptap/extension-text-style";
import StarterKit from "@tiptap/starter-kit";
import {
  getLessonAssetAccess,
  type LearningLessonAsset,
  type LearningRouteParams,
  type TipTapDocument,
} from "@/lib/learning";
import { uploadAdminLessonAsset } from "@/lib/admin-learning";
import { RichTextContent } from "@/components/learning/lesson-text-block";
import BlockStyleSelector from "./block-style-selector";
import { PaletteColor, createRichImageExtension } from "./rich-text-extensions";
import TextColorPicker from "./text-color-picker";
import {
  IMAGE_FRAMES,
  IMAGE_LAYOUTS,
  WRAPPED_MAX_WIDTH_PERCENT,
  imageAttrsFromLayout,
  imageLayoutFromAttrs,
  safeTextColor,
  type ImageLayout,
} from "@/lib/rich-text-style-options";
import styles from "./rich-text-editor.module.css";

interface RichTextEditorProps {
  initialDocument: TipTapDocument;
  isSubmitting: boolean;
  saveLabel: string;
  onCancel: () => boolean | void;
  onDirtyChange: (dirty: boolean) => void;
  onSave: (document: TipTapDocument) => Promise<void> | void;
  onDocumentChange?: (document: TipTapDocument) => void;
  locale?: "en" | "fr";
  routeParams?: LearningRouteParams;
  imageAssets?: LearningLessonAsset[];
  onImageAssetUploaded?: (asset: LearningLessonAsset) => void;
}

const EMPTY_DOCUMENT: TipTapDocument = {
  type: "doc",
  content: [{ type: "paragraph" }],
};

function editorLabels(locale: "en" | "fr") {
  return locale === "fr"
    ? {
        writeTab: "Écrire",
        previewTab: "Aperçu",
        previewEmpty: "Commencez à écrire pour voir l’aperçu apprenant en direct.",
        toolbarLabel: "Mise en forme du texte",
        alignLeft: "Aligner à gauche",
        alignCenter: "Centrer",
        alignRight: "Aligner à droite",
        justify: "Justifier",
        indent: "Augmenter le retrait",
        outdent: "Réduire le retrait",
        selectedImage: "Image sélectionnée",
        width: "Largeur",
        left: "Gauche",
        center: "Centre",
        right: "Droite",
        full: "Pleine largeur",
        alt: "Texte alternatif",
        caption: "Légende",
        replaceImage: "Remplacer l’image",
        removeImage: "Supprimer l’image",
        wrapText: "Habillage du texte",
        wrapNone: "Sans habillage",
        wrapStart: "Image à gauche, texte autour",
        wrapEnd: "Image à droite, texte autour",
        layout: "Position",
        layoutLeft: "Gauche",
        layoutCenter: "Centre",
        layoutRight: "Droite",
        layoutFull: "Pleine largeur",
        layoutWrapStart: "Habillage · image à gauche",
        layoutWrapEnd: "Habillage · image à droite",
        frame: "Cadre",
        frameRounded: "Arrondi",
        frameNone: "Aucun",
        frameBorder: "Bordure",
        frameShadow: "Ombre",
        frameCard: "Carte",
        moveUp: "Monter",
        moveDown: "Descendre",
        wrapHint: "Le texte épouse l’image à partir du paragraphe qui la suit.",
        insertImageInline: "Insérer une image dans le texte",
        close: "Fermer",
        optionalAlt: "Texte alternatif (facultatif)",
        describeImage: "Décrivez l’image pour les apprenants",
        uploadNewImage: "Importer une image",
        inserting: "Insertion…",
        uploadAndInsert: "Importer et insérer",
        pickLessonImage: "Choisir parmi les images de la leçon",
        imageUrl: "Ou insérer avec une adresse d’image",
        insertUrl: "Insérer l’adresse",
        link: "Lien",
        linkUrl: "Adresse du lien",
        applyLink: "Appliquer le lien",
        removeLink: "Supprimer le lien",
        badImageUrl: "Saisissez une adresse d’image HTTP ou HTTPS valide, sans identifiants.",
        badLink: "Les liens doivent commencer par http://, https:// ou mailto:.",
        linkPrompt: "Adresse du lien (https://, http:// ou mailto:)",
        missingLesson: "Identifiant de leçon manquant pour importer l’image.",
        badFileType: "Choisissez une image JPEG, PNG ou WebP.",
        fileTooLarge: "Les images ne peuvent pas dépasser 8 Mo.",
        previewFailed: "L’image a été importée, mais son aperçu protégé est inaccessible.",
        uploadFailed: "Échec de l’importation de l’image.",
        noContent: "Ajoutez du texte ou une image avant d’enregistrer ce bloc.",
        saveFailed: "Échec de l’enregistrement de ce bloc de texte.",
        prepare: "Préparation de l’éditeur de texte…",
        savedAsStructured: "La mise en forme est enregistrée comme contenu structuré.",
        cancel: "Annuler",
        saving: "Enregistrement…",
      }
    : {
        writeTab: "Write",
        previewTab: "Preview",
        previewEmpty: "Start writing to see the live learner preview.",
        toolbarLabel: "Text formatting",
        alignLeft: "Align left",
        alignCenter: "Align center",
        alignRight: "Align right",
        justify: "Justify",
        indent: "Indent list item",
        outdent: "Outdent list item",
        selectedImage: "Selected image",
        width: "Width",
        left: "Left",
        center: "Center",
        right: "Right",
        full: "Full width",
        alt: "Alternative text",
        caption: "Caption",
        replaceImage: "Replace image",
        removeImage: "Remove image",
        wrapText: "Text wrapping",
        wrapNone: "No wrapping",
        wrapStart: "Image left, text around",
        wrapEnd: "Image right, text around",
        layout: "Position",
        layoutLeft: "Left",
        layoutCenter: "Center",
        layoutRight: "Right",
        layoutFull: "Full width",
        layoutWrapStart: "Wrap · image left",
        layoutWrapEnd: "Wrap · image right",
        frame: "Frame",
        frameRounded: "Rounded",
        frameNone: "None",
        frameBorder: "Border",
        frameShadow: "Shadow",
        frameCard: "Card",
        moveUp: "Move up",
        moveDown: "Move down",
        wrapHint: "Text wraps around the image starting from the paragraph that follows it.",
        insertImageInline: "Insert Image Inline",
        close: "Close",
        optionalAlt: "Alt text (optional)",
        describeImage: "Describe the image for learners",
        uploadNewImage: "Upload New Image",
        inserting: "Inserting…",
        uploadAndInsert: "Upload & Insert",
        pickLessonImage: "Or Pick from Lesson Images",
        imageUrl: "Or Insert by Image URL",
        insertUrl: "Insert URL",
        link: "Link",
        linkUrl: "Link URL",
        applyLink: "Apply link",
        removeLink: "Remove link",
        badImageUrl: "Enter a valid HTTP or HTTPS image address without credentials.",
        badLink: "Links must begin with http://, https://, or mailto:.",
        linkPrompt: "Link URL (https://, http://, or mailto:)",
        missingLesson: "Missing lesson identifier for image upload.",
        badFileType: "Choose a JPEG, PNG, or WebP image.",
        fileTooLarge: "Images must be 8 MB or smaller.",
        previewFailed: "Image uploaded, but its protected preview could not be opened.",
        uploadFailed: "Failed to upload image.",
        noContent: "Add some text or an image before saving this block.",
        saveFailed: "Failed to save this text block.",
        prepare: "Preparing rich text editor…",
        savedAsStructured: "Formatting is saved as structured lesson content.",
        cancel: "Cancel",
        saving: "Saving…",
      };
}

const NODE_ATTRIBUTES: Record<string, string[]> = {
  doc: [],
  paragraph: ["textAlign"],
  heading: ["level", "textAlign"],
  blockquote: [],
  bulletList: [],
  orderedList: ["start", "type"],
  listItem: [],
  text: [],
  hardBreak: [],
  codeBlock: ["language"],
  horizontalRule: [],
  image: [
    "src",
    "alt",
    "title",
    "assetId",
    "width",
    "height",
    "alignment",
    "widthPercent",
    "caption",
    "textWrap",
    "frame",
  ],
};

const MARK_ATTRIBUTES: Record<string, string[]> = {
  bold: [],
  italic: [],
  underline: [],
  strike: [],
  code: [],
  highlight: ["color"],
  link: ["href", "target", "rel", "class", "title"],
  textStyle: ["fontSize", "color"],
};

const BLOCK_NODE_TYPES = new Set([
  "paragraph",
  "heading",
  "blockquote",
  "bulletList",
  "orderedList",
  "codeBlock",
  "horizontalRule",
  "image",
]);

function isValidChildNode(
  parentType: string,
  childType: string,
  childIndex: number,
): boolean {
  switch (parentType) {
    case "doc":
    case "blockquote":
      return BLOCK_NODE_TYPES.has(childType);
    case "paragraph":
    case "heading":
      return childType === "text" || childType === "hardBreak";
    case "bulletList":
    case "orderedList":
      return childType === "listItem";
    case "listItem":
      return childIndex === 0
        ? childType === "paragraph"
        : BLOCK_NODE_TYPES.has(childType);
    case "codeBlock":
      return childType === "text";
    default:
      return false;
  }
}

function validateDocumentShape(
  value: unknown,
  depth = 0,
  parentType?: string,
  childIndex = 0,
): string | null {
  if (depth > 20) {
    return "This document is nested too deeply to edit safely.";
  }

  if (typeof value !== "object" || value === null || Array.isArray(value)) {
    return "This text block does not contain a valid Tiptap document.";
  }

  const node = value as Record<string, unknown>;
  const type = node.type;
  if (typeof type !== "string" || !Object.hasOwn(NODE_ATTRIBUTES, type)) {
    return "This text block uses a node the editor does not support. Its content was left untouched.";
  }

  if (depth === 0 && type !== "doc") {
    return "This text block does not contain a valid Tiptap document.";
  }

  if (type === "doc" && depth !== 0) {
    return "This text block contains a nested document the editor cannot preserve.";
  }

  if (
    parentType !== undefined &&
    !isValidChildNode(parentType, type, childIndex)
  ) {
    return "This text block contains nodes in an unsupported structure.";
  }

  if (
    type === "doc" &&
    (!Array.isArray(node.content) || node.content.length === 0)
  ) {
    return "This text block has no content to edit.";
  }

  const allowedKeys = new Set(["type", "attrs", "content", "text", "marks"]);
  if (Object.keys(node).some((key) => !allowedKeys.has(key))) {
    return "This text block contains document data the editor cannot round-trip safely.";
  }

  if (node.attrs !== undefined) {
    if (
      typeof node.attrs !== "object" ||
      node.attrs === null ||
      Array.isArray(node.attrs)
    ) {
      return "This text block contains unsupported node attributes.";
    }

    const attrs = node.attrs as Record<string, unknown>;
    const allowedAttributes = NODE_ATTRIBUTES[type];
    if (Object.keys(attrs).some((key) => !allowedAttributes.includes(key))) {
      return "This text block contains node attributes the editor cannot preserve.";
    }

    if (
      type === "heading"
      && attrs.level !== undefined
      && (!Number.isInteger(attrs.level) || ![1, 2, 3, 4, 5, 6].includes(Number(attrs.level)))
    ) {
      return "This text block contains an unsupported heading level.";
    }

    if (
      ["paragraph", "heading"].includes(type)
      && attrs.textAlign !== undefined
      && attrs.textAlign !== null
      && !["left", "center", "right", "justify"].includes(String(attrs.textAlign))
    ) {
      return "This text block contains an unsupported text alignment.";
    }

    if (
      type === "orderedList"
      && attrs.start !== undefined
      && (!Number.isInteger(attrs.start) || Number(attrs.start) < 1)
    ) {
      return "This text block contains an unsupported list start value.";
    }

    if (
      type === "orderedList"
      && attrs.type !== undefined
      && attrs.type !== null
      && (
        typeof attrs.type !== "string"
        || !["1", "a", "A", "i", "I"].includes(attrs.type)
      )
    ) {
      return "This text block contains an unsupported ordered list style.";
    }

    if (
      type === "codeBlock"
      && attrs.language !== undefined
      && attrs.language !== null
      && typeof attrs.language !== "string"
    ) {
      return "This text block contains an unsupported code language.";
    }

    if (type === "image") {
      if (
        attrs.src !== undefined &&
        attrs.src !== null &&
        typeof attrs.src !== "string"
      ) {
        return "This text block contains an invalid image source.";
      }
      if (
        attrs.alt !== undefined &&
        attrs.alt !== null &&
        typeof attrs.alt !== "string"
      ) {
        return "This text block contains an invalid image alt text.";
      }
      if (
        attrs.title !== undefined &&
        attrs.title !== null &&
        typeof attrs.title !== "string"
      ) {
        return "This text block contains an invalid image title.";
      }
      if (
        attrs.assetId !== undefined &&
        attrs.assetId !== null &&
        (!Number.isInteger(attrs.assetId) || Number(attrs.assetId) < 1)
      ) {
        return "This text block contains an invalid image asset reference.";
      }
      if (attrs.src !== undefined && attrs.src !== null && (typeof attrs.src !== "string" || !safeExternalImageUrl(attrs.src))) {
        return "Images must use an HTTP or HTTPS URL.";
      }
      if (attrs.alignment !== undefined && attrs.alignment !== null && !["left", "center", "right", "full"].includes(String(attrs.alignment))) {
        return "This text block contains an unsupported image alignment.";
      }
      if (
        attrs.textWrap !== undefined &&
        attrs.textWrap !== null &&
        !["none", "start", "end"].includes(String(attrs.textWrap))
      ) {
        return "This text block contains an unsupported image text wrapping mode.";
      }
      if (
        attrs.frame !== undefined &&
        attrs.frame !== null &&
        !["rounded", "none", "border", "shadow", "card"].includes(String(attrs.frame))
      ) {
        return "This text block contains an unsupported image frame.";
      }
      if (attrs.widthPercent !== undefined && attrs.widthPercent !== null && (!Number.isInteger(attrs.widthPercent) || Number(attrs.widthPercent) < 20 || Number(attrs.widthPercent) > 100)) {
        return "This text block contains an unsupported image width.";
      }
      for (const dimension of ["width", "height"]) {
        const value = attrs[dimension];
        if (value !== undefined && value !== null && (!Number.isInteger(value) || Number(value) < 50 || Number(value) > 3000)) {
          return "This text block contains unsupported image dimensions.";
        }
      }
      for (const attribute of ["alt", "title", "caption"]) {
        const value = attrs[attribute];
        if (value !== undefined && value !== null && (typeof value !== "string" || value.length > 2000)) {
          return "Image text must be plain text.";
        }
      }
    }
  }

  if (type === "text") {
    if (
      typeof node.text !== "string" ||
      node.text.length === 0 ||
      Object.hasOwn(node, "content")
    ) {
      return "This text block contains an invalid text node.";
    }
  } else if (Object.hasOwn(node, "text")) {
    return "This text block contains text data in an unsupported location.";
  }

  const contentNodeTypes = new Set([
    "doc",
    "paragraph",
    "heading",
    "blockquote",
    "bulletList",
    "orderedList",
    "listItem",
    "codeBlock",
  ]);
  const hasContent = Object.hasOwn(node, "content");
  let children: unknown[] = [];

  if (hasContent) {
    if (!contentNodeTypes.has(type) || !Array.isArray(node.content)) {
      return "This text block contains children on a node that cannot preserve them.";
    }

    children = node.content;
  }

  if (
    ["blockquote", "bulletList", "orderedList", "listItem"].includes(type) &&
    children.length === 0
  ) {
    return "This text block contains a node that requires child content.";
  }

  if (
    type === "listItem" &&
    (typeof children[0] !== "object" ||
      children[0] === null ||
      Array.isArray(children[0]) ||
      (children[0] as Record<string, unknown>).type !== "paragraph")
  ) {
    return "Each list item must begin with a paragraph.";
  }

  if (
    parentType === "codeBlock" &&
    Array.isArray(node.marks) &&
    node.marks.length > 0
  ) {
    return "Code blocks cannot contain marked text.";
  }

  if (hasContent) {
    for (const [index, child] of children.entries()) {
      const error = validateDocumentShape(child, depth + 1, type, index);
      if (error) return error;
    }
  }

  if (Object.hasOwn(node, "marks")) {
    if (
      !["text", "hardBreak"].includes(type) ||
      !Array.isArray(node.marks)
    ) {
      return "This text block contains formatting in an unsupported location.";
    }

    const markTypes: string[] = [];
    for (const markValue of node.marks) {
      if (
        typeof markValue !== "object" ||
        markValue === null ||
        Array.isArray(markValue)
      ) {
        return "This text block contains invalid text formatting.";
      }

      const mark = markValue as Record<string, unknown>;
      const markType = mark.type;
      if (typeof markType !== "string" || !Object.hasOwn(MARK_ATTRIBUTES, markType)) {
        return "This text block uses formatting the editor does not support. Its content was left untouched.";
      }

      if (Object.keys(mark).some((key) => !["type", "attrs"].includes(key))) {
        return "This text block contains formatting data the editor cannot round-trip safely.";
      }

      if (markType === "link" && mark.attrs === undefined) {
        return "This text block contains a link without a destination.";
      }

      if (mark.attrs !== undefined) {
        if (
          typeof mark.attrs !== "object" ||
          mark.attrs === null ||
          Array.isArray(mark.attrs)
        ) {
          return "This text block contains unsupported formatting attributes.";
        }

        const attrs = mark.attrs as Record<string, unknown>;
        if (Object.keys(attrs).some((key) => !MARK_ATTRIBUTES[markType].includes(key))) {
          return "This text block contains formatting attributes the editor cannot preserve.";
        }

        if (
          markType === "link" &&
          (typeof attrs.href !== "string" ||
            !/^(https?:\/\/|mailto:)/i.test(attrs.href) ||
            (/^https?:\/\//i.test(attrs.href) && !safeExternalImageUrl(attrs.href)))
        ) {
          return "This text block contains a link format the editor cannot preserve.";
        }

        if (
          markType === "textStyle"
          && attrs.fontSize !== undefined
          && attrs.fontSize !== null
          && !["14px", "16px", "18px", "20px", "24px", "28px"].includes(String(attrs.fontSize))
        ) {
          return "This text block contains an unsupported font size.";
        }

        if (
          markType === "textStyle"
          && attrs.color !== undefined
          && attrs.color !== null
          && !safeTextColor(attrs.color)
        ) {
          return "This text block contains an unsupported text color.";
        }

        if (
          Object.values(attrs).some((attribute) =>
            attribute !== null && typeof attribute !== "string"
          )
        ) {
          return "This text block contains formatting values the editor cannot preserve.";
        }
      }

      markTypes.push(markType);
    }

    if (
      new Set(markTypes).size !== markTypes.length ||
      (markTypes.includes("code") && markTypes.length > 1)
    ) {
      return "This text block combines formatting that the editor does not support.";
    }
  }

  return null;
}

function toolbarButtonClass(active: boolean, disabled = false): string {
  return [
    "inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2 text-xs font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[#0e8988]",
    active
      ? "border-teal-300 bg-teal-50 text-teal-900"
      : "border-transparent text-slate-600 hover:border-slate-200 hover:bg-white hover:text-[#102b4c]",
    disabled ? "cursor-not-allowed opacity-40" : "",
  ].join(" ");
}

function safeExternalImageUrl(value: string): string | null {
  try {
    const url = new URL(value.trim());
    if ((url.protocol !== "https:" && url.protocol !== "http:") || url.username || url.password) return null;
    return url.toString();
  } catch {
    return null;
  }
}

function safeExternalLinkUrl(value: string): string | null {
  try {
    const url = new URL(value.trim());
    if (url.username || url.password || !["https:", "http:", "mailto:"].includes(url.protocol)) {
      return null;
    }
    if (url.protocol !== "mailto:" && !url.hostname) return null;
    return url.toString();
  } catch {
    return null;
  }
}

function hasImageNode(doc: TipTapDocument): boolean {
  const stack = [...(doc.content ?? [])];
  while (stack.length > 0) {
    const node = stack.pop();
    if (!node) continue;
    if (node.type === "image") return true;
    if (Array.isArray(node.content)) {
      stack.push(...node.content);
    }
  }
  return false;
}

type UploadedLessonImage = {
  src: string;
  alt?: string;
  title?: string;
  assetId: number;
  asset: LearningLessonAsset;
};

async function uploadLessonImage(
  routeParams: LearningRouteParams,
  file: File,
  altText?: string,
  locale: "en" | "fr" = "en"
): Promise<UploadedLessonImage> {
  const t = editorLabels(locale);
  if (routeParams.lessonId === undefined || routeParams.lessonId === null) {
    throw new Error(t.missingLesson);
  }
  if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    throw new Error(t.badFileType);
  }
  if (file.size > 8 * 1024 * 1024) {
    throw new Error(t.fileTooLarge);
  }

  const formData = new FormData();
  formData.append("file", file);
  formData.append("asset_type", "image");
  if (altText?.trim()) formData.append("alt_text", altText.trim());

  const asset = await uploadAdminLessonAsset(
    routeParams.centerSlug,
    routeParams.courseSlug,
    routeParams.lessonId,
    formData
  );
  const access = await getLessonAssetAccess(routeParams, asset.id);
  if (!("url" in access) || typeof access.url !== "string") {
    throw new Error(t.previewFailed);
  }

  return {
    src: access.url,
    alt: altText?.trim() || asset.alt_text || asset.title || asset.original_filename || undefined,
    title: asset.title || undefined,
    assetId: asset.id,
    asset,
  };
}

/** Moves a top-level block (the image) one position up or down inside the document. */
function moveTopLevelNode(editor: Editor, pos: number, direction: -1 | 1): number | null {
  const { state, view } = editor;
  const node = state.doc.nodeAt(pos);
  if (!node) return null;
  const $pos = state.doc.resolve(pos);
  if ($pos.depth !== 0) return null;
  const sibling = state.doc.maybeChild($pos.index() + direction);
  if (!sibling) return null;
  const tr = state.tr.delete(pos, pos + node.nodeSize);
  const insertAt = direction === -1 ? pos - sibling.nodeSize : pos + sibling.nodeSize;
  tr.insert(insertAt, node);
  tr.setSelection(NodeSelection.create(tr.doc, insertAt)).scrollIntoView();
  view.dispatch(tr);
  return insertAt;
}

export default function RichTextEditor({
  initialDocument,
  isSubmitting,
  saveLabel,
  onCancel,
  onDirtyChange,
  onSave,
  onDocumentChange,
  locale = "en",
  routeParams,
  imageAssets = [],
  onImageAssetUploaded,
}: RichTextEditorProps) {
  const t = editorLabels(locale);
  const compatibilityError = validateDocumentShape(initialDocument);
  const [validationError, setValidationError] = useState<string | null>(null);
  const [isSavePending, setIsSavePending] = useState(false);
  const [editorMode, setEditorMode] = useState<"write" | "preview">("write");
  const [liveDocument, setLiveDocument] = useState<TipTapDocument>(() =>
    compatibilityError ? EMPTY_DOCUMENT : initialDocument
  );
  const [isImagePanelOpen, setIsImagePanelOpen] = useState(false);
  const [isLinkPanelOpen, setIsLinkPanelOpen] = useState(false);
  const [linkUrlInput, setLinkUrlInput] = useState("");
  const [linkPanelError, setLinkPanelError] = useState<string | null>(null);
  const [imageUrlInput, setImageUrlInput] = useState("");
  const [imageAltInput, setImageAltInput] = useState("");
  const [imageFile, setImageFile] = useState<File | null>(null);
  const [isInsertingImage, setIsInsertingImage] = useState(false);
  const [imagePanelError, setImagePanelError] = useState<string | null>(null);
  const [selectionVersion, setSelectionVersion] = useState(0);
  const dirtyRef = useRef(false);
  const isHydratingImagesRef = useRef(false);
  const isTransferUploadInProgressRef = useRef(false);
  const activeImagePositionRef = useRef<number | null>(null);
  const replacementImagePositionRef = useRef<number | null>(null);
  const isEditorSaving = isSubmitting || isSavePending;
  const transferContextRef = useRef({ routeParams, isEditorSaving, isInsertingImage, locale, onImageAssetUploaded });

  useEffect(() => {
    transferContextRef.current = { routeParams, isEditorSaving, isInsertingImage, locale, onImageAssetUploaded };
  }, [isEditorSaving, isInsertingImage, locale, onImageAssetUploaded, routeParams]);

  const activeImageAssets = imageAssets.filter(
    (asset) => asset.asset_type === "image" && asset.status === "active"
  );
  const handleTransferredImages = useCallback((
    targetEditor: Editor,
    files: File[],
    position?: number
  ) => {
    const context = transferContextRef.current;
    if (!context.routeParams || context.isEditorSaving || context.isInsertingImage || isTransferUploadInProgressRef.current) return;
    const imageFiles = files.filter((file) => file.type.startsWith("image/"));
    if (imageFiles.length === 0) return;

    isTransferUploadInProgressRef.current = true;
    setImagePanelError(null);
    setIsImagePanelOpen(true);
    setIsInsertingImage(true);
    void (async () => {
      const uploadedImages: Array<{ src: string; alt?: string; title?: string; assetId: number }> = [];
      let firstError: string | null = null;

      try {
        for (const file of imageFiles) {
          try {
            const uploaded = await uploadLessonImage(context.routeParams!, file, undefined, context.locale);
            uploadedImages.push({
              src: uploaded.src,
              alt: uploaded.alt,
              title: uploaded.title,
              assetId: uploaded.assetId,
            });
            context.onImageAssetUploaded?.(uploaded.asset);
          } catch (error: unknown) {
            firstError ??= error instanceof Error ? error.message : editorLabels(context.locale).uploadFailed;
          }
        }

        if (uploadedImages.length > 0 && !targetEditor.isDestroyed) {
          targetEditor.commands.insertContentAt(
            position ?? targetEditor.state.selection.from,
            uploadedImages.map((image) => ({ type: "image", attrs: image }))
          );
        }
        if (firstError) setImagePanelError(firstError);
      } catch (error: unknown) {
        setImagePanelError(error instanceof Error ? error.message : editorLabels(context.locale).uploadFailed);
      } finally {
        isTransferUploadInProgressRef.current = false;
        setIsInsertingImage(false);
      }
    })();
  }, []);

  const editor = useEditor({
    extensions: [
      StarterKit.configure({
        heading: { levels: [1, 2, 3, 4, 5, 6] },
        link: false,
      }),
      TextStyle,
      FontSize.configure({ types: ["textStyle"] }),
      PaletteColor,
      TextAlign.configure({
        types: ["paragraph", "heading"],
        alignments: ["left", "center", "right", "justify"],
      }),
      Link.extend({
        addAttributes() {
          return {
            ...(this.parent?.() ?? {}),
            title: { default: null },
          };
        },
      }).configure({
        autolink: false,
        linkOnPaste: false,
        openOnClick: false,
        protocols: ["http", "https", "mailto"],
        isAllowedUri: (url, context) =>
          /^(https?:\/\/|mailto:)/i.test(url) &&
          context.defaultValidate(url),
      }),
      Highlight.configure({ multicolor: true }),
      createRichImageExtension(true),
      // FileHandler retains these callbacks and invokes them only for user paste/drop events after mount.
      // eslint-disable-next-line react-hooks/refs
      ...(routeParams ? [FileHandler.configure({
        allowedMimeTypes: ["image/jpeg", "image/png", "image/webp"],
        consumePasteEvent: true,
        onPaste: (targetEditor, files) => handleTransferredImages(targetEditor, files),
        onDrop: (targetEditor, files, position) => handleTransferredImages(targetEditor, files, position),
      })] : []),
    ],
    content: compatibilityError ? EMPTY_DOCUMENT : initialDocument,
    immediatelyRender: false,
    onSelectionUpdate: ({ editor: currentEditor }) => {
      setSelectionVersion((version) => version + 1);
      const selection = currentEditor.state.selection;
      if (selection instanceof NodeSelection && selection.node.type.name === "image") {
        activeImagePositionRef.current = selection.from;
      } else if (!currentEditor.isActive("image")) {
        activeImagePositionRef.current = null;
      }
    },
    onTransaction: () => setSelectionVersion((version) => version + 1),
    editorProps: {
      attributes: {
        class: `lesson-prose ${styles.proseMirror}`,
      },
    },
    onUpdate: ({ editor: currentEditor }) => {
      if (isHydratingImagesRef.current) return;
      const nextDoc = currentEditor.getJSON() as TipTapDocument;
      setLiveDocument(nextDoc);
      onDocumentChange?.(nextDoc);
      setValidationError(null);
      if (!dirtyRef.current) {
        dirtyRef.current = true;
        onDirtyChange(true);
      }
    },
  }, [handleTransferredImages]);

  useEffect(() => {
    editor?.setEditable(!isEditorSaving && !isInsertingImage);
  }, [editor, isEditorSaving, isInsertingImage]);

  useEffect(() => {
    if (!editor || !routeParams) return;

    const assetNodes: Array<{ pos: number; assetId: number }> = [];
    editor.state.doc.descendants((node, pos) => {
      if (node.type.name === "image" && typeof node.attrs.assetId === "number") {
        assetNodes.push({ pos, assetId: node.attrs.assetId });
      }
    });

    if (assetNodes.length === 0) return;

    let cancelled = false;
    const uniqueAssetIds = Array.from(new Set(assetNodes.map((item) => item.assetId)));

    Promise.all(
      uniqueAssetIds.map(async (assetId) => {
        try {
          const access = await getLessonAssetAccess(routeParams, assetId);
          if ("url" in access && typeof access.url === "string") {
            return [assetId, access.url] as const;
          }
        } catch {
          // Leave existing src intact if refreshing fails.
        }
        return null;
      })
    ).then((results) => {
      if (cancelled || editor.isDestroyed) return;
      const urlMap = new Map<number, string>();
      for (const entry of results) {
        if (entry) urlMap.set(entry[0], entry[1]);
      }
      if (urlMap.size === 0) return;

      const tr = editor.state.tr;
      let changed = false;
      editor.state.doc.descendants((node, pos) => {
        if (node.type.name === "image" && typeof node.attrs.assetId === "number") {
          const freshUrl = urlMap.get(node.attrs.assetId);
          if (freshUrl && node.attrs.src !== freshUrl) {
            tr.setNodeMarkup(pos, undefined, { ...node.attrs, src: freshUrl });
            changed = true;
          }
        }
      });

      if (changed) {
        tr.setMeta("addToHistory", false);
        isHydratingImagesRef.current = true;
        try {
          editor.view.dispatch(tr);
        } finally {
          isHydratingImagesRef.current = false;
        }
      }
    });

    return () => {
      cancelled = true;
    };
  }, [editor, routeParams]);

  const handleCancel = useCallback(() => {
    if (onCancel() === false) return;

    dirtyRef.current = false;
    onDirtyChange(false);
  }, [onCancel, onDirtyChange]);

  const handleSave = useCallback(async () => {
    if (!editor || compatibilityError || isEditorSaving) return;

    const json = editor.getJSON() as TipTapDocument;
    if (editor.isEmpty && !hasImageNode(json)) {
      setValidationError(t.noContent);
      return;
    }

    setIsSavePending(true);
    editor.setEditable(false);
    try {
      await onSave(json);
    } catch (error: unknown) {
      setValidationError(
        error instanceof Error ? error.message : t.saveFailed
      );
    } finally {
      setIsSavePending(false);
    }
  }, [compatibilityError, editor, isEditorSaving, onSave, t.noContent, t.saveFailed]);

  const applyLink = useCallback(() => {
    if (!editor || isEditorSaving) return;
    const href = linkUrlInput.trim();
    if (!href) {
      editor.chain().focus().unsetLink().run();
      setIsLinkPanelOpen(false);
      setLinkPanelError(null);
      return;
    }

    const safeHref = safeExternalLinkUrl(href);
    if (!safeHref) {
      setLinkPanelError(t.badLink);
      return;
    }

    setValidationError(null);
    setLinkPanelError(null);
    editor.chain().focus().setLink({ href: safeHref, target: "_blank", rel: "noopener noreferrer" }).run();
    setIsLinkPanelOpen(false);
  }, [editor, isEditorSaving, linkUrlInput, t.badLink]);

  const insertImageNode = useCallback(
    (attrs: { src: string; alt?: string; title?: string; assetId?: number }) => {
      if (!editor) return;
      const replacePosition = replacementImagePositionRef.current;
      if (replacePosition !== null) {
        const replaced = editor.commands.command(({ tr, state, dispatch }) => {
          const node = state.doc.nodeAt(replacePosition);
          if (!node || node.type.name !== "image") return false;
          tr.setNodeMarkup(replacePosition, undefined, {
            ...node.attrs,
            ...attrs,
          alt: attrs.alt ?? null,
          title: attrs.title ?? null,
          assetId: attrs.assetId ?? null,
            width: null,
            height: null,
          });
          dispatch?.(tr);
          return true;
        });
        if (!replaced) {
          editor.chain().focus().setImage(attrs as { src: string; alt?: string; title?: string }).run();
        }
        replacementImagePositionRef.current = null;
      } else {
        editor.chain().focus().setImage(attrs as { src: string; alt?: string; title?: string }).run();
      }
      setIsImagePanelOpen(false);
      setImageUrlInput("");
      setImageAltInput("");
      setImageFile(null);
      setImagePanelError(null);
    },
    [editor]
  );

  const handleInsertImageUrl = useCallback(() => {
    if (!editor || isEditorSaving || isInsertingImage) return;
    const safeUrl = safeExternalImageUrl(imageUrlInput);
    if (!safeUrl) {
      setImagePanelError(t.badImageUrl);
      return;
    }
    insertImageNode({
      src: safeUrl,
      alt: imageAltInput.trim() || undefined,
    });
  }, [editor, imageAltInput, imageUrlInput, insertImageNode, isEditorSaving, isInsertingImage, t.badImageUrl]);

  const handleInsertExistingImageAsset = useCallback(
    async (asset: LearningLessonAsset) => {
      if (!editor || !routeParams || isEditorSaving || isInsertingImage) return;
      setImagePanelError(null);
      setIsInsertingImage(true);
      try {
        const access = await getLessonAssetAccess(routeParams, asset.id);
        if (!("url" in access) || typeof access.url !== "string") {
          throw new Error("Could not resolve image URL.");
        }
        insertImageNode({
          src: access.url,
          alt: imageAltInput.trim() || asset.alt_text || asset.title || asset.original_filename || undefined,
          title: asset.title || undefined,
          assetId: asset.id,
        });
      } catch (error: unknown) {
        setImagePanelError(
          error instanceof Error ? error.message : "Failed to load selected image."
        );
      } finally {
        setIsInsertingImage(false);
      }
    },
    [editor, imageAltInput, insertImageNode, isEditorSaving, isInsertingImage, routeParams]
  );

  const handleUploadAndInsertImage = useCallback(async () => {
    if (!editor || !routeParams || !imageFile || isEditorSaving || isInsertingImage) return;
    setImagePanelError(null);
    setIsInsertingImage(true);
    try {
      const alt = imageAltInput.trim();
      const uploaded = await uploadLessonImage(routeParams, imageFile, alt, locale);
      onImageAssetUploaded?.(uploaded.asset);
      insertImageNode(uploaded);
    } catch (error: unknown) {
      setImagePanelError(
        error instanceof Error ? error.message : t.uploadFailed
      );
    } finally {
      setIsInsertingImage(false);
    }
  }, [
    editor,
    imageAltInput,
    imageFile,
    insertImageNode,
    isEditorSaving,
    isInsertingImage,
    onImageAssetUploaded,
    routeParams,
    locale,
    t.uploadFailed,
  ]);

  const imageAttributes = editor?.getAttributes("image") ?? {};
  const imageSelected = Boolean(editor?.isActive("image"));
  const imageLayout = imageLayoutFromAttrs(imageAttributes);
  const isWrapped = imageLayout === "wrap-start" || imageLayout === "wrap-end";
  const sizeOptions = isWrapped ? [25, 35, WRAPPED_MAX_WIDTH_PERCENT] : [25, 50, 75, 100];
  const layoutLabel: Record<ImageLayout, string> = {
    left: t.layoutLeft,
    center: t.layoutCenter,
    right: t.layoutRight,
    full: t.layoutFull,
    "wrap-start": t.layoutWrapStart,
    "wrap-end": t.layoutWrapEnd,
  };
  const frameLabel = {
    rounded: t.frameRounded,
    none: t.frameNone,
    border: t.frameBorder,
    shadow: t.frameShadow,
    card: t.frameCard,
  } as const;

  const updateSelectedImage = useCallback((attributes: Record<string, unknown>) => {
    if (!editor) return;
    const position = activeImagePositionRef.current;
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

  const moveSelectedImage = useCallback((direction: -1 | 1) => {
    if (!editor) return;
    const position = activeImagePositionRef.current;
    if (position === null) return;
    const next = moveTopLevelNode(editor, position, direction);
    if (next !== null) activeImagePositionRef.current = next;
  }, [editor]);

  if (!editor) {
    return (
      <div className="rounded-xl border border-slate-200 bg-slate-50 p-6 text-center text-xs text-slate-500">
        {t.prepare}
      </div>
    );
  }

  return (
    <div className="rounded-xl border border-slate-200 bg-white transition focus-within:border-[#0e8988] focus-within:ring-2 focus-within:ring-[#0e8988]/15">
      {compatibilityError ? (
        <div role="alert" className="p-4 text-sm text-amber-800">
          {compatibilityError}
        </div>
      ) : (
        <>
          <div
            aria-label={t.toolbarLabel}
            className="flex flex-wrap items-center gap-1.5 rounded-t-xl border-b border-slate-200 bg-slate-50/90 px-2.5 py-2"
            role="toolbar"
            data-selection-version={selectionVersion}
          >
            {/* Group A: Block Style */}
            <div className="flex items-center">
              <BlockStyleSelector
                editor={editor}
                disabled={isEditorSaving || editorMode === "preview"}
                locale={locale}
              />
            </div>

            <span aria-hidden="true" className="mx-0.5 h-5 border-l border-slate-200" />

            {/* Group B: Inline Formatting */}
            <div className="flex flex-wrap items-center gap-0.5">
              <button
                type="button"
                title="Bold"
                aria-label="Bold"
                aria-pressed={editor.isActive("bold")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("bold"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleBold().run()}
              >
                <strong>B</strong>
              </button>
              <button
                type="button"
                title="Italic"
                aria-label="Italic"
                aria-pressed={editor.isActive("italic")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("italic"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleItalic().run()}
              >
                <em>I</em>
              </button>
              <button
                type="button"
                title="Underline"
                aria-label="Underline"
                aria-pressed={editor.isActive("underline")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("underline"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleUnderline().run()}
              >
                <u>U</u>
              </button>
              <button
                type="button"
                title="Highlight"
                aria-label="Highlight"
                aria-pressed={editor.isActive("highlight")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("highlight"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleHighlight().run()}
              >
                <span className="rounded bg-yellow-200 px-1 text-[#102b4c]">Mark</span>
              </button>
              <TextColorPicker
                editor={editor}
                locale={locale}
                disabled={isEditorSaving || editorMode === "preview"}
              />
              <button
                type="button"
                title={t.link}
                aria-label={t.link}
                aria-pressed={isLinkPanelOpen || editor.isActive("link")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(isLinkPanelOpen || editor.isActive("link"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => {
                  setLinkUrlInput(String(editor.getAttributes("link").href ?? ""));
                  setLinkPanelError(null);
                  setIsLinkPanelOpen((open) => !open);
                  setIsImagePanelOpen(false);
                }}
              >
                {t.link}
              </button>
            </div>

            <span aria-hidden="true" className="mx-0.5 h-5 border-l border-slate-200" />

            {/* Group C: Alignment */}
            <div
              role="group"
              aria-label={locale === "fr" ? "Alignement du texte" : "Text alignment"}
              className="inline-flex items-center rounded-lg border border-slate-200 bg-white p-0.5"
            >
              {([
                ["left", t.alignLeft],
                ["center", t.alignCenter],
                ["right", t.alignRight],
                ["justify", t.justify],
              ] as const).map(([alignment, label]) => {
                const active = editor.isActive({ textAlign: alignment });
                const disabled = isEditorSaving || editorMode === "preview";
                return (
                  <button
                    key={alignment}
                    type="button"
                    title={label}
                    aria-label={label}
                    aria-pressed={active}
                    disabled={disabled}
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => editor.chain().focus().setTextAlign(alignment).run()}
                    className={`inline-flex h-7 w-7 items-center justify-center rounded-md transition focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[#0e8988] ${
                      active
                        ? "bg-teal-50 text-teal-800 ring-1 ring-teal-300"
                        : "text-slate-600 hover:bg-slate-100 hover:text-[#102b4c]"
                    } ${disabled ? "cursor-not-allowed opacity-40" : ""}`}
                  >
                    <svg
                      aria-hidden="true"
                      viewBox="0 0 16 16"
                      className="h-3.5 w-3.5"
                      fill="none"
                      stroke="currentColor"
                      strokeWidth="1.6"
                      strokeLinecap="round"
                    >
                      {alignment === "left" && (
                        <>
                          <path d="M2 3.5h12" />
                          <path d="M2 6.5h8" />
                          <path d="M2 9.5h12" />
                          <path d="M2 12.5h9" />
                        </>
                      )}
                      {alignment === "center" && (
                        <>
                          <path d="M2 3.5h12" />
                          <path d="M4 6.5h8" />
                          <path d="M2 9.5h12" />
                          <path d="M3.5 12.5h9" />
                        </>
                      )}
                      {alignment === "right" && (
                        <>
                          <path d="M2 3.5h12" />
                          <path d="M6 6.5h8" />
                          <path d="M2 9.5h12" />
                          <path d="M5 12.5h9" />
                        </>
                      )}
                      {alignment === "justify" && (
                        <>
                          <path d="M2 3.5h12" />
                          <path d="M2 6.5h12" />
                          <path d="M2 9.5h12" />
                          <path d="M2 12.5h12" />
                        </>
                      )}
                    </svg>
                  </button>
                );
              })}
            </div>

            <span aria-hidden="true" className="mx-0.5 h-5 border-l border-slate-200" />

            {/* Group D: Lists and Structure */}
            <div className="flex flex-wrap items-center gap-0.5">
              <button
                type="button"
                title="Bulleted list"
                aria-label="Bulleted list"
                aria-pressed={editor.isActive("bulletList")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("bulletList"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleBulletList().run()}
              >
                • List
              </button>
              <button
                type="button"
                title="Numbered list"
                aria-label="Numbered list"
                aria-pressed={editor.isActive("orderedList")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("orderedList"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleOrderedList().run()}
              >
                1. List
              </button>
              <button
                type="button"
                title={t.indent}
                aria-label={t.indent}
                disabled={isEditorSaving || editorMode === "preview" || !editor.can().sinkListItem("listItem")}
                className={toolbarButtonClass(false, isEditorSaving || editorMode === "preview" || !editor.can().sinkListItem("listItem"))}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().sinkListItem("listItem").run()}
              >
                →
              </button>
              <button
                type="button"
                title={t.outdent}
                aria-label={t.outdent}
                disabled={isEditorSaving || editorMode === "preview" || !editor.can().liftListItem("listItem")}
                className={toolbarButtonClass(false, isEditorSaving || editorMode === "preview" || !editor.can().liftListItem("listItem"))}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().liftListItem("listItem").run()}
              >
                ←
              </button>
              <button
                type="button"
                title="Block quote"
                aria-label="Block quote"
                aria-pressed={editor.isActive("blockquote")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("blockquote"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleBlockquote().run()}
              >
                Quote
              </button>
              <button
                type="button"
                title="Code block"
                aria-label="Code block"
                aria-pressed={editor.isActive("codeBlock")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(editor.isActive("codeBlock"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().toggleCodeBlock().run()}
              >
                Code
              </button>
              <button
                type="button"
                title="Insert image"
                aria-label="Insert image"
                aria-pressed={isImagePanelOpen || editor.isActive("image")}
                disabled={isEditorSaving || editorMode === "preview"}
                className={toolbarButtonClass(isImagePanelOpen || editor.isActive("image"), isEditorSaving || editorMode === "preview")}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => {
                  setImagePanelError(null);
                  setIsLinkPanelOpen(false);
                  replacementImagePositionRef.current = activeImagePositionRef.current;
                  setImageAltInput(String(imageAttributes.alt ?? ""));
                  setIsImagePanelOpen((prev) => !prev);
                }}
              >
                Image
              </button>
            </div>

            <span aria-hidden="true" className="mx-0.5 h-5 border-l border-slate-200" />

            {/* Group E: History */}
            <div className="flex items-center gap-0.5">
              <button
                type="button"
                title="Undo"
                aria-label="Undo"
                disabled={isEditorSaving || editorMode === "preview" || !editor.can().undo()}
                className={toolbarButtonClass(false, isEditorSaving || editorMode === "preview" || !editor.can().undo())}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().undo().run()}
              >
                Undo
              </button>
              <button
                type="button"
                title="Redo"
                aria-label="Redo"
                disabled={isEditorSaving || editorMode === "preview" || !editor.can().redo()}
                className={toolbarButtonClass(false, isEditorSaving || editorMode === "preview" || !editor.can().redo())}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => editor.chain().focus().redo().run()}
              >
                Redo
              </button>
            </div>

            {/* Mode Switch: Write / Live Preview */}
            <div className="ms-auto inline-flex rounded-lg border border-slate-200 bg-white p-0.5">
              <button
                type="button"
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => setEditorMode("write")}
                aria-pressed={editorMode === "write"}
                className={`rounded-md px-2.5 py-1 text-xs font-semibold transition ${
                  editorMode === "write"
                    ? "bg-[#102b4c] text-white"
                    : "text-slate-600 hover:text-[#102b4c]"
                }`}
              >
                {t.writeTab}
              </button>
              <button
                type="button"
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => {
                  setLiveDocument(editor.getJSON() as TipTapDocument);
                  setEditorMode("preview");
                }}
                aria-pressed={editorMode === "preview"}
                className={`rounded-md px-2.5 py-1 text-xs font-semibold transition ${
                  editorMode === "preview"
                    ? "bg-[#0e8988] text-white"
                    : "text-slate-600 hover:text-[#102b4c]"
                }`}
              >
                {t.previewTab}
              </button>
            </div>
          </div>

          {isLinkPanelOpen && (
            <div className="flex flex-wrap items-end gap-2 border-b border-slate-200 bg-slate-50 p-3">
              <label className="min-w-56 flex-1 text-xs font-semibold text-slate-700">
                {t.linkUrl}
                <input
                  type="url"
                  value={linkUrlInput}
                  onChange={(event) => setLinkUrlInput(event.target.value)}
                  onKeyDown={(event) => {
                    if (event.key === "Enter") {
                      event.preventDefault();
                      applyLink();
                    }
                  }}
                  placeholder="https://example.com"
                  disabled={isEditorSaving}
                  className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm"
                />
              </label>
              <button
                type="button"
                onMouseDown={(event) => event.preventDefault()}
                onClick={applyLink}
                disabled={isEditorSaving}
                className="min-h-10 rounded-lg bg-[#092443] px-3 text-xs font-bold text-white disabled:opacity-50"
              >
                {t.applyLink}
              </button>
              {editor.isActive("link") && (
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => {
                    editor.chain().focus().unsetLink().run();
                    setIsLinkPanelOpen(false);
                    setLinkUrlInput("");
                  }}
                  disabled={isEditorSaving}
                  className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 disabled:opacity-50"
                >
                  {t.removeLink}
                </button>
              )}
              {linkPanelError && <p role="alert" className="w-full text-xs text-rose-700">{linkPanelError}</p>}
            </div>
          )}

          {imageSelected && (
            <div
              role="group"
              aria-label={t.selectedImage}
              className="space-y-2.5 border-b border-slate-200 bg-teal-50/70 p-3"
            >
              <div className="flex flex-wrap items-center gap-x-5 gap-y-2">
                <div role="group" aria-label={t.layout} className="flex flex-wrap items-center gap-1">
                  <span className="me-1 text-xs font-semibold text-slate-700">{t.layout}</span>
                  {IMAGE_LAYOUTS.map((layout) => (
                    <button
                      key={layout}
                      type="button"
                      aria-pressed={imageLayout === layout}
                      onMouseDown={(event) => event.preventDefault()}
                      onClick={() =>
                        updateSelectedImage(
                          imageAttrsFromLayout(layout, Number(imageAttributes.widthPercent ?? 100))
                        )
                      }
                      className={`min-h-8 rounded-md border px-2 text-xs font-semibold ${
                        imageLayout === layout
                          ? "border-teal-700 bg-white text-teal-900"
                          : "border-slate-200 bg-white text-slate-700 hover:border-teal-500"
                      }`}
                    >
                      {layoutLabel[layout]}
                    </button>
                  ))}
                </div>

                <label className="text-xs font-semibold text-slate-700">
                  {t.width}
                  <select
                    aria-label={t.width}
                    value={String(
                      Math.min(
                        Number(imageAttributes.widthPercent ?? 100),
                        isWrapped ? WRAPPED_MAX_WIDTH_PERCENT : 100
                      )
                    )}
                    onChange={(event) =>
                      updateSelectedImage({
                        widthPercent: Number(event.target.value),
                        width: null,
                        height: null,
                      })
                    }
                    className="ms-1 min-h-8 rounded-md border border-slate-200 bg-white px-2 text-xs"
                  >
                    {sizeOptions.map((value) => (
                      <option key={value} value={value}>{value}%</option>
                    ))}
                  </select>
                </label>

                <div role="group" aria-label={t.frame} className="flex flex-wrap items-center gap-1">
                  <span className="me-1 text-xs font-semibold text-slate-700">{t.frame}</span>
                  {IMAGE_FRAMES.map((frame) => {
                    const active = (imageAttributes.frame ?? "rounded") === frame;
                    return (
                      <button
                        key={frame}
                        type="button"
                        aria-pressed={active}
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => updateSelectedImage({ frame })}
                        className={`min-h-8 rounded-md border px-2 text-xs font-semibold ${
                          active
                            ? "border-teal-700 bg-white text-teal-900"
                            : "border-slate-200 bg-white text-slate-700 hover:border-teal-500"
                        }`}
                      >
                        {frameLabel[frame]}
                      </button>
                    );
                  })}
                </div>
              </div>

              {isWrapped && <p className="text-xs text-slate-600">{t.wrapHint}</p>}

              <div className="flex flex-wrap items-end gap-2">
                <label className="min-w-40 flex-1 text-xs text-slate-700">
                  {t.alt}
                  <input
                    value={String(imageAttributes.alt ?? "")}
                    onChange={(event) => updateSelectedImage({ alt: event.target.value })}
                    className="mt-1 min-h-8 w-full rounded-md border border-slate-200 bg-white px-2 text-xs"
                  />
                </label>
                <label className="min-w-40 flex-1 text-xs text-slate-700">
                  {t.caption}
                  <input
                    value={String(imageAttributes.caption ?? "")}
                    onChange={(event) => updateSelectedImage({ caption: event.target.value })}
                    className="mt-1 min-h-8 w-full rounded-md border border-slate-200 bg-white px-2 text-xs"
                  />
                </label>
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => moveSelectedImage(-1)}
                  className="min-h-8 rounded-md border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700"
                >
                  ↑ {t.moveUp}
                </button>
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => moveSelectedImage(1)}
                  className="min-h-8 rounded-md border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700"
                >
                  ↓ {t.moveDown}
                </button>
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => {
                    replacementImagePositionRef.current = activeImagePositionRef.current;
                    setImageAltInput(String(imageAttributes.alt ?? ""));
                    setImagePanelError(null);
                    setIsImagePanelOpen(true);
                  }}
                  className="min-h-8 rounded-md border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700"
                >
                  {t.replaceImage}
                </button>
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => {
                    const position = activeImagePositionRef.current;
                    if (position === null) return;
                    editor.commands.command(({ tr, state, dispatch }) => {
                      const node = state.doc.nodeAt(position);
                      if (!node || node.type.name !== "image") return false;
                      tr.delete(position, position + node.nodeSize);
                      dispatch?.(tr);
                      return true;
                    });
                    activeImagePositionRef.current = null;
                  }}
                  className="min-h-8 rounded-md border border-rose-200 bg-white px-2.5 text-xs font-semibold text-rose-700"
                >
                  {t.removeImage}
                </button>
              </div>
            </div>
          )}

          <div className={editorMode === "preview" ? "hidden" : styles.surface}>
            <EditorContent editor={editor} />
          </div>

          {editorMode === "preview" && (
            <div className="min-h-48 max-h-[min(70vh,40rem)] overflow-y-auto bg-white p-6 sm:p-7">
              {editor.isEmpty && !hasImageNode(liveDocument) ? (
                <p className="text-sm text-slate-400">{t.previewEmpty}</p>
              ) : (
                <RichTextContent
                  content={liveDocument}
                  params={routeParams}
                  locale={locale}
                />
              )}
            </div>
          )}

          {isImagePanelOpen && (
            <div className="border-t border-slate-200 bg-slate-50/90 p-3 space-y-3">
              <div className="flex items-center justify-between gap-2">
              <p className="text-xs font-bold text-[#102b4c]">{t.insertImageInline}</p>
                <button
                  type="button"
                  onClick={() => {
                    setIsImagePanelOpen(false);
                    setImagePanelError(null);
                  }}
                  className="text-xs font-semibold text-slate-500 hover:text-slate-700"
                >
                  {t.close}
                </button>
              </div>

              <div>
                <label className="block text-[11px] font-semibold text-slate-600">
                  {t.optionalAlt}
                  <input
                    type="text"
                    value={imageAltInput}
                    onChange={(e) => setImageAltInput(e.target.value)}
                    placeholder={t.describeImage}
                    disabled={isInsertingImage || isEditorSaving}
                    className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-800 focus:border-[#0e8988] focus:outline-none"
                  />
                </label>
              </div>

              {routeParams && (
                <div className="rounded-lg border border-slate-200 bg-white p-2.5 space-y-2">
                  <p className="text-[11px] font-bold text-slate-700">{t.uploadNewImage}</p>
                  <div className="flex flex-wrap items-center gap-2">
                    <input
                      type="file"
                      accept="image/jpeg,image/png,image/webp"
                      disabled={isInsertingImage || isEditorSaving}
                      onChange={(event) => {
                        const file = event.currentTarget.files?.[0] ?? null;
                        if (file && !["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
                          setImageFile(null);
                          setImagePanelError(t.badFileType);
                        } else if (file && file.size > 8 * 1024 * 1024) {
                          setImageFile(null);
                          setImagePanelError(t.fileTooLarge);
                        } else {
                          setImageFile(file);
                          setImagePanelError(null);
                        }
                        event.currentTarget.value = "";
                      }}
                      className="text-xs text-slate-600 file:mr-2 file:rounded-lg file:border-0 file:bg-teal-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-teal-800 hover:file:bg-teal-100"
                    />
                    <button
                      type="button"
                      disabled={!imageFile || isInsertingImage || isEditorSaving}
                      onClick={handleUploadAndInsertImage}
                      className="rounded-lg bg-[#0e8988] px-3 py-1.5 text-xs font-bold text-white hover:bg-[#087b83] disabled:cursor-not-allowed disabled:opacity-50"
                    >
                      {isInsertingImage ? t.inserting : t.uploadAndInsert}
                    </button>
                  </div>
                </div>
              )}

              {routeParams && activeImageAssets.length > 0 && (
                <div className="rounded-lg border border-slate-200 bg-white p-2.5 space-y-2">
                  <p className="text-[11px] font-bold text-slate-700">{t.pickLessonImage}</p>
                  <div className="flex flex-wrap gap-1.5">
                    {activeImageAssets.map((asset) => (
                      <button
                        key={asset.id}
                        type="button"
                        disabled={isInsertingImage || isEditorSaving}
                        onClick={() => handleInsertExistingImageAsset(asset)}
                        className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:border-[#0e8988] hover:bg-teal-50 hover:text-teal-900 disabled:opacity-50"
                      >
                        {asset.title || asset.original_filename || `Image #${asset.id}`}
                      </button>
                    ))}
                  </div>
                </div>
              )}

              <div className="rounded-lg border border-slate-200 bg-white p-2.5 space-y-2">
                <p className="text-[11px] font-bold text-slate-700">{t.imageUrl}</p>
                <div className="flex flex-wrap items-center gap-2">
                  <input
                    type="url"
                    value={imageUrlInput}
                    onChange={(e) => setImageUrlInput(e.target.value)}
                    placeholder="https://example.com/image.png"
                    disabled={isInsertingImage || isEditorSaving}
                    className="min-w-[200px] flex-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-800 focus:border-[#0e8988] focus:outline-none"
                  />
                  <button
                    type="button"
                    disabled={!imageUrlInput.trim() || isInsertingImage || isEditorSaving}
                    onClick={handleInsertImageUrl}
                    className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-[#0e8988] hover:text-[#0e8988] disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {t.insertUrl}
                  </button>
                </div>
              </div>

              {imagePanelError && (
                <p role="alert" className="text-xs font-medium text-rose-700">
                  {imagePanelError}
                </p>
              )}
            </div>
          )}
        </>
      )}

      {validationError && (
        <p role="alert" className="border-t border-rose-100 bg-rose-50 px-4 py-2 text-xs text-rose-700">
          {validationError}
        </p>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 bg-white px-3 py-3">
        <p className="text-[11px] text-slate-500">{t.savedAsStructured}</p>
        <div className="flex gap-2">
          <button
            type="button"
            disabled={isEditorSaving}
            onClick={handleCancel}
            className="min-h-10 rounded-lg border border-slate-200 px-4 text-xs font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-50"
          >
            {t.cancel}
          </button>
          <button
            type="button"
            disabled={isEditorSaving || Boolean(compatibilityError)}
            onClick={handleSave}
            className="min-h-10 rounded-lg bg-[#0e8988] px-4 text-xs font-bold text-white hover:bg-[#087b83] disabled:cursor-not-allowed disabled:opacity-50"
          >
            {isEditorSaving ? t.saving : saveLabel}
          </button>
        </div>
      </div>
    </div>
  );
}
