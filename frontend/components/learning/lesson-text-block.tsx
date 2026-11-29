"use client";

import React, { useEffect, useState } from "react";
import {
  getLessonAssetAccess,
  type LearningRouteParams,
  type LessonBlock,
  type TipTapDocument,
  type TipTapMark,
  type TipTapNode,
} from "@/lib/learning";

interface LessonTextBlockProps {
  block: LessonBlock;
  params?: LearningRouteParams;
  locale?: "en" | "fr";
}

interface RichTextContentProps {
  content: TipTapDocument | null;
  params?: LearningRouteParams;
  locale?: "en" | "fr";
  baseFontSize?: "sm" | "base";
  className?: string;
}

function lessonText(locale: "en" | "fr", text: string): string {
  if (locale !== "fr") return text;
  return text === "Image unavailable" ? "Image indisponible" : text;
}

function sanitizeHref(href: unknown): string | null {
  if (typeof href !== "string") return null;
  const trimmed = href.trim();
  if (/^(https?:\/\/|mailto:)/i.test(trimmed)) {
    return trimmed;
  }
  return null;
}

function sanitizeImageSrc(src: unknown): string | null {
  if (typeof src !== "string") return null;
  try {
    const url = new URL(src.trim());
    if (!(["http:", "https:"].includes(url.protocol)) || url.username || url.password) return null;
    return url.toString();
  } catch {
    return null;
  }
}

type ImageTextWrap = "none" | "start" | "end";

function safeImageTextWrap(value: unknown): ImageTextWrap {
  return value === "start" || value === "end"
    ? value
    : "none";
}

function InlineLessonImage({
  assetId,
  fallbackSrc,
  alt,
  title,
  alignment,
  widthPercent,
  width,
  caption,
  textWrap,
  params,
  locale,
}: {
  assetId: number | null;
  fallbackSrc: string | null;
  alt: string;
  title?: string;
  alignment?: unknown;
  widthPercent?: unknown;
  width?: unknown;
  caption?: unknown;
  textWrap?: unknown;
  params?: LearningRouteParams;
  locale: "en" | "fr";
}) {
  const [fetchedSrc, setFetchedSrc] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!assetId || !params) return;

    let cancelled = false;
    getLessonAssetAccess(params, assetId)
      .then((access) => {
        if (cancelled) return;
        if ("url" in access && typeof access.url === "string") {
          const safeUrl = sanitizeImageSrc(access.url);
          if (safeUrl) setFetchedSrc(safeUrl);
          else setFailed(true);
        } else if (fallbackSrc) {
          setFetchedSrc(fallbackSrc);
        } else {
          setFailed(true);
        }
      })
      .catch(() => {
        if (!cancelled) {
          if (fallbackSrc) {
            setFetchedSrc(fallbackSrc);
          } else {
            setFailed(true);
          }
        }
      });

    return () => {
      cancelled = true;
    };
  }, [assetId, fallbackSrc, params]);

  const resolvedSrc = assetId && params ? fetchedSrc : fallbackSrc;
  const safeAlignment = alignment === "left" || alignment === "right" || alignment === "full"
    ? alignment
    : "center";
  const safePercent = typeof widthPercent === "number" && Number.isInteger(widthPercent)
    ? Math.max(20, Math.min(100, widthPercent))
    : 100;
  const safeWidth = typeof width === "number" && Number.isInteger(width) && width >= 50 && width <= 3000
    ? width
    : null;
  const safeTextWrap = safeImageTextWrap(textWrap);
  const isWrapped = safeTextWrap !== "none";

  const figureStyle: React.CSSProperties = {
    width: isWrapped
      ? `${Math.min(safePercent, 45)}%`
      : safeAlignment === "full"
        ? "100%"
        : safeWidth
          ? `${safeWidth}px`
          : `${safePercent}%`,
    maxWidth: "100%",
    marginInlineStart: isWrapped
      ? safeTextWrap === "end" ? "1rem" : "0"
      : safeAlignment === "right" || safeAlignment === "center"
        ? "auto"
        : "0",
    marginInlineEnd: isWrapped
      ? safeTextWrap === "start" ? "1rem" : "0"
      : safeAlignment === "left" || safeAlignment === "center"
        ? "auto"
        : "0",
  };

  if (failed) {
    return (
      <div className="my-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-center text-xs text-slate-500">
        {lessonText(locale, "Image unavailable")}
      </div>
    );
  }

  if (!resolvedSrc) {
    return (
      <div className="my-4 h-48 w-full animate-pulse rounded-xl bg-slate-100" />
    );
  }

  return (
    <figure
      className="lesson-inline-image my-5"
      data-image-text-wrap={safeTextWrap}
      style={figureStyle}
    >
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img
        src={resolvedSrc}
        alt={alt}
        title={title}
        className="block max-h-[560px] w-full max-w-full rounded-xl border border-slate-100 object-contain"
        style={{ height: "auto" }}
        loading="lazy"
      />
      {typeof caption === "string" && caption.trim() !== "" && (
        <figcaption className="mt-2 text-center text-xs leading-5 text-slate-500">{caption}</figcaption>
      )}
    </figure>
  );
}

function renderTextWithMarks(
  text: string,
  marks?: TipTapMark[],
  key?: string | number
): React.ReactNode {
  if (!marks || marks.length === 0) {
    return <React.Fragment key={key}>{text}</React.Fragment>;
  }

  return marks.reduce<React.ReactNode>((acc, mark, markIndex) => {
    const markKey = `${key}-m-${markIndex}`;

    switch (mark.type) {
      case "bold":
        return <strong key={markKey} className="font-bold text-[#102b4c]">{acc}</strong>;

      case "italic":
        return <em key={markKey} className="italic">{acc}</em>;

      case "strike":
        return <s key={markKey} className="line-through">{acc}</s>;

      case "code":
        return (
          <code
            key={markKey}
            className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800"
          >
            {acc}
          </code>
        );

      case "underline":
        return <u key={markKey} className="underline">{acc}</u>;

      case "highlight": {
        const color = mark.attrs?.color;
        const safeColor =
          typeof color === "string" && /^#[\da-f]{3,8}$/i.test(color)
            ? color
            : undefined;

        return (
          <mark
            key={markKey}
            className="rounded bg-yellow-200 px-0.5"
            style={safeColor ? { backgroundColor: safeColor } : undefined}
          >
            {acc}
          </mark>
        );
      }

      case "link": {
        const safeUrl = sanitizeHref(mark.attrs?.href);
        if (!safeUrl) return <span key={markKey}>{acc}</span>;

        return (
          <a
            key={markKey}
            href={safeUrl}
            target="_blank"
            rel="noopener noreferrer"
            className="font-semibold text-[#0e8988] underline transition hover:text-[#0a6665]"
          >
            {acc}
          </a>
        );
      }

      case "textStyle": {
        const fontSize = mark.attrs?.fontSize;
        const allowedSizes = ["14px", "16px", "18px", "20px", "24px", "28px"];
        const safeFontSize = typeof fontSize === "string" && allowedSizes.includes(fontSize)
          ? fontSize
          : undefined;
        return <span key={markKey} style={safeFontSize ? { fontSize: safeFontSize } : undefined}>{acc}</span>;
      }

      default:
        return acc;
    }
  }, text);
}

function renderNode(
  node: TipTapNode,
  index: number,
  params: LearningRouteParams | undefined,
  locale: "en" | "fr",
  baseFontSize: "sm" | "base"
): React.ReactNode {
  const key = `node-${index}`;

  switch (node.type) {
    case "paragraph":
      return (
        <p
          key={key}
          dir="auto"
          style={safeTextAlignment(node.attrs?.textAlign)}
          className={`mt-4 ${baseFontSize === "base" ? "text-base" : "text-sm"} leading-8 text-slate-700 first:mt-0`}
        >
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize)) ?? null}
        </p>
      );

    case "heading": {
      const rawLevel = Number(node.attrs?.level);
      const level = Number.isInteger(rawLevel) && rawLevel >= 1 && rawLevel <= 6
        ? rawLevel
        : 1;
      const children = node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize));
      const headingStyle = safeTextAlignment(node.attrs?.textAlign);

      if (level === 1) {
        return (
            <h3 key={key} style={headingStyle} className="mt-8 text-2xl font-black text-[#102b4c] first:mt-0">
            {children}
          </h3>
        );
      }

      if (level === 2) {
        return (
            <h4 key={key} style={headingStyle} className="mt-6 text-xl font-extrabold text-[#102b4c] first:mt-0">
            {children}
          </h4>
        );
      }

      if (level === 3) {
        return (
            <h5 key={key} style={headingStyle} className="mt-5 text-lg font-bold text-[#102b4c] first:mt-0">
            {children}
          </h5>
        );
      }

      if (level === 4) {
        return <h6 key={key} style={headingStyle} className="mt-4 text-base font-bold text-[#102b4c] first:mt-0">{children}</h6>;
      }

      if (level === 5) {
        return (
          <div
            key={key}
            role="heading"
            aria-level={6}
            style={headingStyle}
            className="mt-3 text-sm font-bold text-[#102b4c] first:mt-0"
          >
            {children}
          </div>
        );
      }

      return (
        <div
          key={key}
          role="heading"
          aria-level={6}
          style={headingStyle}
          className="mt-3 text-xs font-bold uppercase tracking-wider text-[#102b4c] first:mt-0"
        >
          {children}
        </div>
      );
    }

    case "bulletList":
      return (
        <ul key={key} dir="auto" className={`mt-4 list-outside list-disc space-y-1 ps-6 ${baseFontSize === "base" ? "text-base" : "text-sm"} leading-7 text-slate-700 [&_ul]:mt-1 [&_ul]:list-[circle] [&_ul_ul]:list-[square] [&_ol]:mt-1`}>
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </ul>
      );

    case "orderedList": {
      const start = Number(node.attrs?.order ?? node.attrs?.start) || 1;
      return (
        <ol
          key={key}
          start={start}
          dir="auto"
          className={`mt-4 list-outside list-decimal space-y-1 ps-6 ${baseFontSize === "base" ? "text-base" : "text-sm"} leading-7 text-slate-700 [&_ol]:mt-1 [&_ol]:list-[lower-alpha] [&_ol_ol]:list-[lower-roman] [&_ul]:mt-1`}
        >
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </ol>
      );
    }

    case "listItem":
      return (
        <li key={key} className="leading-7">
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </li>
      );

    case "blockquote":
      return (
        <blockquote
          key={key}
          className="mt-5 border-s-4 border-[#0e8988] bg-slate-50/70 py-2 ps-4 pe-3 italic text-slate-700 rounded-e-xl"
        >
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </blockquote>
      );

    case "codeBlock":
      return (
        <pre
          key={key}
          className="mt-5 overflow-x-auto rounded-xl bg-slate-900 p-4 font-mono text-xs text-slate-100"
        >
          <code>
          {node.content?.map((child) => child.text ?? "").join("")}
          </code>
        </pre>
      );

    case "horizontalRule":
      return <hr key={key} className="my-6 border-slate-200" />;

    case "hardBreak":
      return <br key={key} />;

    case "image": {
      const rawAssetId = node.attrs?.assetId;
      const assetId =
        typeof rawAssetId === "number" && Number.isInteger(rawAssetId) && rawAssetId > 0
          ? rawAssetId
          : null;
      const fallbackSrc = sanitizeImageSrc(node.attrs?.src);
      if (!assetId && !fallbackSrc) return null;

      const alt = typeof node.attrs?.alt === "string" ? node.attrs.alt : "";
      const title = typeof node.attrs?.title === "string" ? node.attrs.title : undefined;
      const alignment = node.attrs?.alignment;
      const widthPercent = node.attrs?.widthPercent;
      const width = node.attrs?.width;
      const caption = node.attrs?.caption;
      const textWrap = node.attrs?.textWrap;

      return (
        <InlineLessonImage
          key={key}
          assetId={assetId}
          fallbackSrc={fallbackSrc}
          alt={alt}
          title={title}
          alignment={alignment}
          widthPercent={widthPercent}
          width={width}
          caption={caption}
          textWrap={textWrap}
          params={params}
          locale={locale}
        />
      );
    }

    case "text":
      return renderTextWithMarks(node.text ?? "", node.marks, key);

    default:
      if (node.content && node.content.length > 0) {
        return (
          <div key={key}>
            {node.content.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
          </div>
        );
      }
      return null;
  }
}

function safeTextAlignment(value: unknown): React.CSSProperties | undefined {
  return value === "left" || value === "center" || value === "right" || value === "justify"
    ? { textAlign: value }
    : undefined;
}

export function RichTextContent({ content, params, locale = "en", baseFontSize = "sm", className }: RichTextContentProps) {
  if (!content || !Array.isArray(content.content) || content.content.length === 0) {
    return null;
  }

  return (
    <div dir="auto" className={`prose prose-slate max-w-none text-slate-700 rich-text-content ${className ?? ""}`}>
      {content.content.map((node, i) => renderNode(node, i, params, locale, baseFontSize))}
    </div>
  );
}

export default function LessonTextBlock({ block, params, locale = "en" }: LessonTextBlockProps) {
  const content = block.content_json as TipTapDocument | null;

  if (!content || !Array.isArray(content.content) || content.content.length === 0) {
    return null;
  }

  return (
    <article className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:p-7">
      <RichTextContent content={content} params={params} locale={locale} />
    </article>
  );
}
