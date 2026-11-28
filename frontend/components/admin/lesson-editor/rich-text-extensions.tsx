"use client";

import { useRef, useState, type PointerEvent } from "react";
import Image from "@tiptap/extension-image";
import { mergeAttributes } from "@tiptap/core";
import { NodeViewWrapper, ReactNodeViewRenderer, type NodeViewProps } from "@tiptap/react";

type ImageAlignment = "left" | "center" | "right" | "full";

function safeAlignment(value: unknown): ImageAlignment {
  return value === "left" || value === "right" || value === "full"
    ? value
    : "center";
}

function safeWidthPercent(value: unknown): number {
  return typeof value === "number" && Number.isInteger(value)
    ? Math.max(20, Math.min(100, value))
    : 100;
}

function ResizableImageNodeView({ node, updateAttributes, selected, editor }: NodeViewProps) {
  const [dragWidthPercent, setDragWidthPercent] = useState<number | null>(null);
  const dragRef = useRef<{ pointerId: number; startX: number; startWidth: number } | null>(null);
  const alignment = safeAlignment(node.attrs.alignment);
  const widthPercent = safeWidthPercent(node.attrs.widthPercent);
  const fixedWidth = typeof node.attrs.width === "number" && node.attrs.width >= 50
    ? node.attrs.width
    : null;
  const currentWidthPercent = dragWidthPercent ?? widthPercent;
  const direction = getComputedStyle(editor.view.dom).direction;
  const isRtl = direction === "rtl";
  const leftAligned = alignment === "left";
  const rightAligned = alignment === "right";
  const marginInlineStart = alignment === "center"
    ? "auto"
    : (leftAligned && !isRtl) || (rightAligned && isRtl) ? "0" : "auto";
  const marginInlineEnd = alignment === "center"
    ? "auto"
    : (rightAligned && !isRtl) || (leftAligned && isRtl) ? "0" : "auto";

  function resizedWidth(event: PointerEvent<HTMLButtonElement>, drag: NonNullable<typeof dragRef.current>) {
    const availableWidth = editor.view.dom.getBoundingClientRect().width;
    if (availableWidth <= 0) return drag.startWidth;
    const delta = isRtl ? drag.startX - event.clientX : event.clientX - drag.startX;
    return Math.round(Math.max(20, Math.min(100, drag.startWidth + (delta / availableWidth) * 100)));
  }

  function startResize(event: PointerEvent<HTMLButtonElement>) {
    event.preventDefault();
    event.stopPropagation();
    dragRef.current = {
      pointerId: event.pointerId,
      startX: event.clientX,
      startWidth: currentWidthPercent,
    };
    event.currentTarget.setPointerCapture(event.pointerId);
  }

  function moveResize(event: PointerEvent<HTMLButtonElement>) {
    const drag = dragRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;

    setDragWidthPercent(resizedWidth(event, drag));
  }

  function finishResize(event: PointerEvent<HTMLButtonElement>) {
    const drag = dragRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;

    const nextWidthPercent = resizedWidth(event, drag);
    updateAttributes({ widthPercent: nextWidthPercent, width: null, height: null });
    dragRef.current = null;
    setDragWidthPercent(null);
  }

  return (
    <NodeViewWrapper
      as="figure"
      data-course-image="true"
      className={`rt-image-node rt-image-${alignment}`}
      contentEditable={false}
      style={{
        width: alignment === "full" ? "100%" : fixedWidth ? `${fixedWidth}px` : `${currentWidthPercent}%`,
        maxWidth: "100%",
        marginInlineStart: alignment === "full" ? "0" : marginInlineStart,
        marginInlineEnd: alignment === "full" ? "0" : marginInlineEnd,
        marginBlock: "0.75rem",
      }}
    >
      {/* The image URL is validated on insertion and again by the API before saving. */}
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img
        src={typeof node.attrs.src === "string" ? node.attrs.src : ""}
        alt={typeof node.attrs.alt === "string" ? node.attrs.alt : ""}
        title={typeof node.attrs.title === "string" ? node.attrs.title : undefined}
        draggable={false}
        className={selected ? "rt-image-selected" : undefined}
      />
      {typeof node.attrs.caption === "string" && node.attrs.caption.trim() !== "" && (
        <figcaption className="rt-image-caption">{node.attrs.caption}</figcaption>
      )}
      {selected && (
        <button
          type="button"
          aria-label="Resize image"
          title="Drag to resize image"
          className="rt-image-resize-handle"
          onPointerDown={startResize}
          onPointerMove={moveResize}
          onPointerUp={finishResize}
          onPointerCancel={finishResize}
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
        ...(includeLessonAssetId ? {
          assetId: {
            default: null,
            parseHTML: (element: HTMLElement) => {
              const raw = element.getAttribute("data-asset-id");
              if (!raw) return null;
              const value = Number(raw);
              return Number.isInteger(value) && value > 0 ? value : null;
            },
            renderHTML: (attributes: Record<string, unknown>) => {
              return typeof attributes.assetId === "number" && Number.isInteger(attributes.assetId) && attributes.assetId > 0
                ? { "data-asset-id": String(attributes.assetId) }
                : {};
            },
          },
        } : {}),
        alignment: {
          default: "center",
          parseHTML: (element: HTMLElement) => safeAlignment(element.getAttribute("data-image-alignment")),
          renderHTML: (attributes: Record<string, unknown>) => ({
            "data-image-alignment": safeAlignment(attributes.alignment),
          }),
        },
        widthPercent: {
          default: 100,
          parseHTML: (element: HTMLElement) => safeWidthPercent(Number(element.getAttribute("data-image-width"))),
          renderHTML: (attributes: Record<string, unknown>) => ({
            "data-image-width": String(safeWidthPercent(attributes.widthPercent)),
          }),
        },
        caption: {
          default: null,
          parseHTML: (element: HTMLElement) => element.getAttribute("data-image-caption"),
          renderHTML: (attributes: Record<string, unknown>) => {
            return typeof attributes.caption === "string" && attributes.caption.trim() !== ""
              ? { "data-image-caption": attributes.caption }
              : {};
          },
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
              alignment: element.getAttribute("data-image-alignment") ?? "center",
              widthPercent: Number(element.getAttribute("data-image-width")) || 100,
              caption: element.querySelector("figcaption")?.textContent ?? null,
              ...(includeLessonAssetId ? { assetId: Number(image.getAttribute("data-asset-id")) || null } : {}),
            };
          },
        },
        ...(this.parent?.() ?? []),
      ];
    },
    renderHTML({ HTMLAttributes }) {
      const { caption, alignment, widthPercent, ...imageAttributes } = HTMLAttributes;
      const image = ["img", mergeAttributes(this.options.HTMLAttributes, imageAttributes)];
      const figureAttributes = {
        "data-course-image": "true",
        "data-image-alignment": safeAlignment(alignment),
        "data-image-width": String(safeWidthPercent(widthPercent)),
      };

      return caption
        ? ["figure", figureAttributes, image, ["figcaption", {}, String(caption)]]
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
