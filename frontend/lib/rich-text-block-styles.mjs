export function getBlockStyleOptions(locale = "en") {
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

function nodeToBlockStyle(typeName, level) {
  if (typeName === "paragraph") return "paragraph";
  if (typeName === "heading") {
    const num = Number(level);
    if (Number.isInteger(num) && num >= 1 && num <= 6) {
      return `heading-${num}`;
    }
    return "heading-3";
  }
  return "other";
}

export function getActiveBlockStyle(editor) {
  const { from, to, empty, $from } = editor.state.selection;

  if (empty) {
    return nodeToBlockStyle($from.parent.type.name, $from.parent.attrs?.level);
  }

  const styles = new Set();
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

export function getBlockStyleTriggerLabel(activeStyle, locale = "en") {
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

export function applyBlockStyle(editor, styleId) {
  if (styleId === "paragraph") {
    return editor.chain().focus().setParagraph().run();
  }

  const level = Number(styleId.replace("heading-", ""));
  if (!Number.isInteger(level) || level < 1 || level > 6) {
    return false;
  }

  return editor.chain().focus().setHeading({ level }).run();
}
