import type { Editor } from "@tiptap/core";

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
  if (locale === "fr") {
    return [
      {
        id: "paragraph",
        label: "Paragraphe",
        description: "Texte courant de la leçon",
        tagLabel: "P",
        previewClassName: "text-sm font-normal text-slate-700",
      },
      {
        id: "heading-3",
        label: "Titre de section",
        description: "Titre principal de section",
        tagLabel: "H3",
        previewClassName: "text-base font-bold text-[#102b4c]",
      },
      {
        id: "heading-4",
        label: "Sous-titre",
        description: "Titre de sous-section",
        tagLabel: "H4",
        previewClassName: "text-sm font-bold text-[#102b4c]",
      },
      {
        id: "heading-5",
        label: "Petit titre",
        description: "Étiquette ou rubrique mineure",
        tagLabel: "H5",
        previewClassName: "text-xs font-bold text-[#102b4c]",
      },
      {
        id: "heading-1",
        label: "Titre du document",
        description: "Grand titre au niveau du document",
        tagLabel: "H1",
        previewClassName: "text-lg font-extrabold text-[#102b4c]",
      },
    ];
  }

  return [
    {
      id: "paragraph",
      label: "Paragraph",
      description: "Normal body text",
      tagLabel: "P",
      previewClassName: "text-sm font-normal text-slate-700",
    },
    {
      id: "heading-3",
      label: "Section Title",
      description: "Primary section heading",
      tagLabel: "H3",
      previewClassName: "text-base font-bold text-[#102b4c]",
    },
    {
      id: "heading-4",
      label: "Subheading",
      description: "Secondary section heading",
      tagLabel: "H4",
      previewClassName: "text-sm font-bold text-[#102b4c]",
    },
    {
      id: "heading-5",
      label: "Minor Heading",
      description: "Small subsection label",
      tagLabel: "H5",
      previewClassName: "text-xs font-bold text-[#102b4c]",
    },
    {
      id: "heading-1",
      label: "Document Title",
      description: "Top-level document heading",
      tagLabel: "H1",
      previewClassName: "text-lg font-extrabold text-[#102b4c]",
    },
  ];
}

function nodeToBlockStyle(typeName: string, level: unknown): ActiveBlockStyle {
  if (typeName === "paragraph") return "paragraph";
  if (typeName === "heading") {
    const num = Number(level);
    if (Number.isInteger(num) && num >= 1 && num <= 6) {
      return `heading-${num}` as BlockStyleId;
    }
    return "heading-3";
  }
  return "other";
}

export function getActiveBlockStyle(editor: Editor): ActiveBlockStyle {
  const { from, to, empty, $from } = editor.state.selection;

  if (empty) {
    return nodeToBlockStyle($from.parent.type.name, $from.parent.attrs?.level);
  }

  const styles = new Set<ActiveBlockStyle>();
  editor.state.doc.nodesBetween(from, to, (node) => {
    if (!node.isTextblock) return;
    styles.add(nodeToBlockStyle(node.type.name, node.attrs?.level));
  });

  if (styles.size === 0) {
    return nodeToBlockStyle($from.parent.type.name, $from.parent.attrs?.level);
  }

  if (styles.size > 1) {
    return "mixed";
  }

  return styles.values().next().value ?? "paragraph";
}

export function getBlockStyleTriggerLabel(
  activeStyle: ActiveBlockStyle,
  locale: "en" | "fr" = "en"
): string {
  if (activeStyle === "mixed") {
    return locale === "fr" ? "Styles mixtes" : "Mixed styles";
  }
  if (activeStyle === "other") {
    return locale === "fr" ? "Bloc spécial" : "Code / Block";
  }
  const match = getBlockStyleOptions(locale).find((opt) => opt.id === activeStyle);
  if (match) return match.label;

  if (activeStyle === "heading-2") {
    return locale === "fr" ? "Titre (H2)" : "Heading 2";
  }
  if (activeStyle === "heading-6") {
    return locale === "fr" ? "Titre (H6)" : "Heading 6";
  }
  return locale === "fr" ? "Paragraphe" : "Paragraph";
}

export function applyBlockStyle(editor: Editor, styleId: BlockStyleId): boolean {
  if (styleId === "paragraph") {
    return editor.chain().focus().setParagraph().run();
  }

  const level = Number(styleId.replace("heading-", "")) as 1 | 2 | 3 | 4 | 5 | 6;
  if (!Number.isInteger(level) || level < 1 || level > 6) {
    return false;
  }

  return editor.chain().focus().setHeading({ level }).run();
}
