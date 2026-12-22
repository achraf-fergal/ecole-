"use client";

import { useRef, useState, type CSSProperties, type PointerEvent } from "react";
import Image from "@tiptap/extension-image";
import { Color } from "@tiptap/extension-text-style";
import { mergeAttributes } from "@tiptap/core";
import { NodeViewWrapper, ReactNodeViewRenderer, type NodeViewProps } from "@tiptap/react";
import {
  WRAPPED_MAX_WIDTH_PERCENT,
  imageWidthCss,
  normalizeCssColor,
  safeImageAlignment,
  safeImageFrame,
  safeImageTextWrap,
  safeImageWidthPercent,
  safeTextColor,
} from "@/lib/rich-text-style-options";

/** Text color limited to the accessible palette. Pasted arbitrary colors are dropped. */
export const PaletteColor = Color.extend({
  addGlobalAttributes() {
    return [
      {
        types: this.options.types,
        attributes: {
          color: {
            default: null,
            parseHTML: (element: HTMLElement) =>
              safeTextColor(normalizeCssColor(element.style.color)),
            renderHTML: (attributes: Record<string, unknown>) => {
              const color = safeTextColor(attributes.color);
              return color ? { style: `color: ${color}` } : {};
            },
          },
        },
      },
    ];
  },
});

function ResizableImageNodeView({ node, updateAttributes, selected, editor }: NodeViewProps) {
  const [dragWidthPercent, setDragWidthPercent] = useState<number | null>(null);
  const dragRef = useRef<{ pointerId: number; startX: number; startWidth: number } | null>(null);

  const alignment = safeImageAlignment(node.attrs.alignment);
  const textWrap = safeImageTextWrap(node.attrs.textWrap);
  const frame = safeImageFrame(node.attrs.frame);
  const isRtl = getComputedStyle(editor.view.dom).direction === "rtl";
  const maxPercent = textWrap === "none" ? 100 : WRAPPED_MAX_WIDTH_PERCENT;
  const storedPercent = Math.min(safeImageWidthPercent(node.attrs.widthPercent), maxPercent);
  const widthCss = dragWidthPercent !== null ? `${dragWidthPercent}%` : imageWidthCss(node.attrs);

  function resizedWidth(
    event: PointerEvent<HTMLButtonElement>,
    drag: NonNullable<typeof dragRef.current>
  ) {
    const available = editor.view.dom.getBoundingClientRect().width;
    if (available <= 0) return drag.startWidth;
    const delta = isRtl ? drag.startX - event.clientX : event.clientX - drag.startX;
    return Math.round(
      Math.max(20, Math.min(maxPercent, drag.startWidth + (delta / available) * 100))
    );
  }

  function startResize(event: PointerEvent<HTMLButtonElement>) {
    event.preventDefault();
    event.stopPropagation();
    dragRef.current = {
      pointerId: event.pointerId,
      startX: event.clientX,
      startWidth: dragWidthPercent ?? storedPercent,
    };
    event.currentTarget.setPointerCapture(event.pointerId);
  }

  function moveResize(event: PointerEvent<HTMLButtonElement>) {
    const drag = dragRef.current;
    if (drag && drag.pointerId === event.pointerId) {
      setDragWidthPercent(resizedWidth(event, drag));
    }
  }

  function finishResize(event: PointerEvent<HTMLButtonElement>) {
    const drag = dragRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;
    updateAttributes({ widthPercent: resizedWidth(event, drag), width: null, height: null });
    dragRef.current = null;
    setDragWidthPercent(null);
  }

  function cancelResize() {
    dragRef.current = null;
    setDragWidthPercent(null);
  }

  const caption = typeof node.attrs.caption === "string" ? node.attrs.caption.trim() : "";

  return (
    <NodeViewWrapper
      as="figure"
      data-course-image="true"
      data-image-text-wrap={textWrap}
      data-image-alignment={alignment}
      data-image-frame={frame}
      className="rt-image-node"
      contentEditable={false}
      style={{ "--lesson-img-width": widthCss } as CSSProperties}
    >
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img
        src={typeof node.attrs.src === "string" ? node.attrs.src : ""}
        alt={typeof node.attrs.alt === "string" ? node.attrs.alt : ""}
        title={typeof node.attrs.title === "string" ? node.attrs.title : undefined}
        draggable={false}
        className={selected ? "rt-image-selected" : undefined}
      />
      {caption !== "" && <figcaption className="rt-image-caption">{caption}</figcaption>}
      {selected && (
        <button
          type="button"
          aria-label="Resize image"
          title="Drag to resize image"
          className="rt-image-resize-handle"
          onPointerDown={startResize}
          onPointerMove={moveResize}
          onPointerUp={finishResize}
          onPointerCancel={cancelResize}
          onLostPointerCapture={cancelResize}
        />
      )}
    </NodeViewWrapper>
  );
}

export function createRichImageExtension(includeLessonAssetId: boolean) {
  return Image.extend({
    addAttributes() {
      return {
        ...(this.parent?.() ?? {}),
        ...(includeLessonAssetId
          ? {
              assetId: {
                default: null,
                parseHTML: (element: HTMLElement) => {
                  const value = Number(element.getAttribute("data-asset-id"));
                  return Number.isInteger(value) && value > 0 ? value : null;
                },
                renderHTML: (attributes: Record<string, unknown>) =>
                  typeof attributes.assetId === "number" &&
                  Number.isInteger(attributes.assetId) &&
                  attributes.assetId > 0
                    ? { "data-asset-id": String(attributes.assetId) }
                    : {},
              },
            }
          : {}),
        // These belong to the <figure>; renderHTML() below reads node.attrs directly.
        alignment: {
          default: "center",
          parseHTML: (el: HTMLElement) => safeImageAlignment(el.getAttribute("data-image-alignment")),
          renderHTML: () => ({}),
        },
        widthPercent: {
          default: 100,
          parseHTML: (el: HTMLElement) =>
            safeImageWidthPercent(Number(el.getAttribute("data-image-width"))),
          renderHTML: () => ({}),
        },
        textWrap: {
          default: "none",
          parseHTML: (el: HTMLElement) => safeImageTextWrap(el.getAttribute("data-image-text-wrap")),
          renderHTML: () => ({}),
        },
        frame: {
          default: "rounded",
          parseHTML: (el: HTMLElement) => safeImageFrame(el.getAttribute("data-image-frame")),
          renderHTML: () => ({}),
        },
        caption: {
          default: null,
          parseHTML: (el: HTMLElement) => el.getAttribute("data-image-caption"),
          renderHTML: () => ({}),
        },
      };
    },
    parseHTML() {
      return [
        {
          tag: "figure[data-course-image]",
          getAttrs: (element) => {
            if (!(element instanceof HTMLElement)) return false;
            const image = element.querySelector("img[src]");
            if (!image) return false;
            return {
              src: image.getAttribute("src"),
              alt: image.getAttribute("alt"),
              title: image.getAttribute("title"),
              width: Number(image.getAttribute("width")) || null,
              height: Number(image.getAttribute("height")) || null,
              alignment: safeImageAlignment(element.getAttribute("data-image-alignment")),
              widthPercent: safeImageWidthPercent(Number(element.getAttribute("data-image-width"))),
              textWrap: safeImageTextWrap(element.getAttribute("data-image-text-wrap")),
              frame: safeImageFrame(element.getAttribute("data-image-frame")),
              caption: element.querySelector("figcaption")?.textContent ?? null,
              ...(includeLessonAssetId
                ? { assetId: Number(image.getAttribute("data-asset-id")) || null }
                : {}),
            };
          },
        },
        ...(this.parent?.() ?? []),
      ];
    },
    renderHTML({ node, HTMLAttributes }) {
      const caption =
        typeof node.attrs.caption === "string" ? node.attrs.caption.trim() : "";
      const image = ["img", mergeAttributes(this.options.HTMLAttributes, HTMLAttributes)];
      const figureAttributes = {
        "data-course-image": "true",
        "data-image-alignment": safeImageAlignment(node.attrs.alignment),
        "data-image-width": String(safeImageWidthPercent(node.attrs.widthPercent)),
        "data-image-text-wrap": safeImageTextWrap(node.attrs.textWrap),
        "data-image-frame": safeImageFrame(node.attrs.frame),
        ...(caption ? { "data-image-caption": caption } : {}),
      };
      return caption
        ? ["figure", figureAttributes, image, ["figcaption", {}, caption]]
        : ["figure", figureAttributes, image];
    },
    addNodeView() {
      return ReactNodeViewRenderer(ResizableImageNodeView);
    },
  }).configure({
    inline: false,
    allowBase64: false,
  });
}
