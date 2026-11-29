"use client";

import {
  useRef,
  useState,
  type CSSProperties,
  type PointerEvent,
} from "react";
import Image from "@tiptap/extension-image";
import { mergeAttributes } from "@tiptap/core";
import { NodeViewWrapper, ReactNodeViewRenderer, type NodeViewProps } from "@tiptap/react";

type ImageAlignment = "left" | "center" | "right" | "full";
type ImageTextWrap = "none" | "start" | "end";

function safeTextWrap(value: unknown): ImageTextWrap {
  return value === "start" || value === "end"
    ? value
    : "none";
}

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

function ResizableImageNodeView({
  node,
  updateAttributes,
  selected,
  editor,
}: NodeViewProps) {
  const [dragWidthPercent, setDragWidthPercent] =
    useState<number | null>(null);

  const dragRef = useRef<{
    pointerId: number;
    startX: number;
    startWidth: number;
  } | null>(null);

  const alignment = safeAlignment(node.attrs.alignment);
  const textWrap = safeTextWrap(node.attrs.textWrap);

  const isWrapped = textWrap !== "none";

  const direction = getComputedStyle(editor.view.dom).direction;
  const isRtl = direction === "rtl";

  const storedWidth = safeWidthPercent(node.attrs.widthPercent);

  // Wrapped images must not occupy the entire text column.
  const maxWidthPercent = isWrapped ? 45 : 100;

  const currentWidthPercent = Math.min(
    dragWidthPercent ?? storedWidth,
    maxWidthPercent
  );

  const fixedWidth =
    !isWrapped &&
    typeof node.attrs.width === "number" &&
    node.attrs.width >= 50
      ? node.attrs.width
      : null;

  const floatValue: CSSProperties["float"] =
    textWrap === "start"
      ? isRtl ? "right" : "left"
      : textWrap === "end"
        ? isRtl ? "left" : "right"
        : "none";

  const marginInlineStart = isWrapped
    ? textWrap === "end" ? "1rem" : "0"
    : alignment === "center"
      ? "auto"
      : (alignment === "left" && !isRtl) ||
          (alignment === "right" && isRtl)
        ? "0"
        : "auto";

  const marginInlineEnd = isWrapped
    ? textWrap === "start" ? "1rem" : "0"
    : alignment === "center"
      ? "auto"
      : (alignment === "right" && !isRtl) ||
          (alignment === "left" && isRtl)
        ? "0"
        : "auto";

  function resizedWidth(
    event: PointerEvent<HTMLButtonElement>,
    drag: NonNullable<typeof dragRef.current>
  ) {
    const availableWidth =
      editor.view.dom.getBoundingClientRect().width;

    if (availableWidth <= 0) {
      return drag.startWidth;
    }

    const delta = isRtl
      ? drag.startX - event.clientX
      : event.clientX - drag.startX;

    return Math.round(
      Math.max(
        20,
        Math.min(
          maxWidthPercent,
          drag.startWidth + (delta / availableWidth) * 100
        )
      )
    );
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

    if (!drag || drag.pointerId !== event.pointerId) {
      return;
    }

    setDragWidthPercent(resizedWidth(event, drag));
  }

  function finishResize(event: PointerEvent<HTMLButtonElement>) {
    const drag = dragRef.current;

    if (!drag || drag.pointerId !== event.pointerId) {
      return;
    }

    const nextWidthPercent = resizedWidth(event, drag);

    updateAttributes({
      widthPercent: nextWidthPercent,
      width: null,
      height: null,
    });

    dragRef.current = null;
    setDragWidthPercent(null);
  }

  function cancelResize() {
    dragRef.current = null;
    setDragWidthPercent(null);
  }

  return (
    <NodeViewWrapper
      as="figure"
      data-course-image="true"
      data-image-text-wrap={textWrap}
      className={[
        "rt-image-node",
        `rt-image-${alignment}`,
        `rt-image-wrap-${textWrap}`,
      ].join(" ")}
      contentEditable={false}
      style={{
        float: floatValue,
        width: isWrapped
          ? `${currentWidthPercent}%`
          : alignment === "full"
            ? "100%"
            : fixedWidth
              ? `${fixedWidth}px`
              : `${currentWidthPercent}%`,
        maxWidth: "100%",
        marginInlineStart: alignment === "full" && !isWrapped
          ? "0"
          : marginInlineStart,
        marginInlineEnd: alignment === "full" && !isWrapped
          ? "0"
          : marginInlineEnd,
        marginBlock: "0.75rem 1rem",
      }}
    >
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img
        src={
          typeof node.attrs.src === "string"
            ? node.attrs.src
            : ""
        }
        alt={
          typeof node.attrs.alt === "string"
            ? node.attrs.alt
            : ""
        }
        title={
          typeof node.attrs.title === "string"
            ? node.attrs.title
            : undefined
        }
        draggable={false}
        className={selected ? "rt-image-selected" : undefined}
      />

      {typeof node.attrs.caption === "string" &&
        node.attrs.caption.trim() !== "" && (
          <figcaption className="rt-image-caption">
            {node.attrs.caption}
          </figcaption>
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
        textWrap: {
          default: "none",
          parseHTML: (element: HTMLElement) =>
            safeTextWrap(element.getAttribute("data-image-text-wrap")),
          // The custom renderHTML below places this attribute
          // on the figure, not on the nested img element.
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
              alignment: element.getAttribute("data-image-alignment") ?? "center",
              widthPercent: Number(element.getAttribute("data-image-width")) || 100,
              textWrap: safeTextWrap(element.getAttribute("data-image-text-wrap")),
              caption: element.querySelector("figcaption")?.textContent ?? null,
              ...(includeLessonAssetId ? { assetId: Number(image.getAttribute("data-asset-id")) || null } : {}),
            };
          },
        },
        ...(this.parent?.() ?? []),
      ];
    },
    renderHTML({ HTMLAttributes }) {
      const {
        caption,
        alignment,
        widthPercent,
        textWrap,
        ...imageAttributes
      } = HTMLAttributes;

      const image = [
        "img",
        mergeAttributes(this.options.HTMLAttributes, imageAttributes),
      ];

      const figureAttributes = {
        "data-course-image": "true",
        "data-image-alignment": safeAlignment(alignment),
        "data-image-width": String(safeWidthPercent(widthPercent)),
        "data-image-text-wrap": safeTextWrap(textWrap),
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
