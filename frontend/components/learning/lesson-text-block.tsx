"use client";

import React, { useEffect, useRef, useState } from "react";
import {
  getLessonAssetAccess,
  type LearningRouteParams,
  type LessonBlock,
  type TipTapDocument,
  type TipTapMark,
  type TipTapNode,
  type LearningStepState,
} from "@/lib/learning";
import {
  imageWidthCss,
  safeImageAlignment,
  safeImageFrame,
  safeImageTextWrap,
  safeTextColor,
} from "@/lib/rich-text-style-options";

interface LessonTextBlockProps {
  block: LessonBlock;
  params?: LearningRouteParams;
  locale?: "en" | "fr";
  steps?: LearningStepState[];
  onStepViewed?: (stepId: number) => void;
}

interface RichTextContentProps {
  content: TipTapDocument | null;
  params?: LearningRouteParams;
  locale?: "en" | "fr";
  baseFontSize?: "sm" | "base";
  className?: string;
  steps?: LearningStepState[];
  onStepViewed?: (stepId: number) => void;
}

function StepVisibilitySentinel({ stepId, onViewed }: { stepId: number; onViewed: (stepId: number) => void }) {
  const sentinelRef = useRef<HTMLSpanElement | null>(null);
  const firedRef = useRef(false);
  const onViewedRef = useRef(onViewed);
  useEffect(() => { onViewedRef.current = onViewed; }, [onViewed]);

  useEffect(() => {
    const sentinel = sentinelRef.current;
    if (!sentinel || firedRef.current) return;

    let dwellTimer: number | null = null;
    const completeAfterDwell = () => {
      if (firedRef.current || dwellTimer !== null) return;
      dwellTimer = window.setTimeout(() => {
        firedRef.current = true;
        onViewedRef.current(stepId);
      }, 900);
    };
    const clearDwell = () => {
      if (dwellTimer !== null) window.clearTimeout(dwellTimer);
      dwellTimer = null;
    };

    const observer = typeof IntersectionObserver === "function"
      ? new IntersectionObserver((entries) => {
          if (entries.some((entry) => entry.isIntersecting && entry.intersectionRatio >= 0.75)) {
            completeAfterDwell();
          } else {
            clearDwell();
          }
        }, { threshold: [0, 0.75, 1] })
      : null;

    observer?.observe(sentinel);
    sentinel.addEventListener("focus", completeAfterDwell);
    sentinel.addEventListener("blur", clearDwell);
    return () => {
      observer?.disconnect();
      sentinel.removeEventListener("focus", completeAfterDwell);
      sentinel.removeEventListener("blur", clearDwell);
      clearDwell();
    };
  }, [stepId]);

  return <span ref={sentinelRef} tabIndex={0} aria-label="End of this text step" className="inline-block h-2 w-full outline-none focus-visible:ring-2 focus-visible:ring-[#0e8988]" />;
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
  frame,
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
  frame?: unknown;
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

  if (failed) {
    return (
      <div className="my-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-center text-xs text-slate-500">
        {lessonText(locale, "Image unavailable")}
      </div>
    );
  }

  if (!resolvedSrc) {
    return <div className="my-4 h-48 w-full animate-pulse rounded-xl bg-slate-100" />;
  }

  const safeAlignment = safeImageAlignment(alignment);
  const safeWrap = safeImageTextWrap(textWrap);

  return (
    <figure
      className="lesson-inline-image"
      data-course-image="true"
      data-image-text-wrap={safeWrap}
      data-image-alignment={safeAlignment}
      data-image-frame={safeImageFrame(frame)}
      style={
        {
          "--lesson-img-width": imageWidthCss({
            widthPercent,
            width,
            alignment: safeAlignment,
            textWrap: safeWrap,
          }),
        } as React.CSSProperties
      }
    >
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src={resolvedSrc} alt={alt} title={title} loading="lazy" decoding="async" />
      {typeof caption === "string" && caption.trim() !== "" && (
        <figcaption>{caption}</figcaption>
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
        // No forced color: bold text must inherit the color chosen by the author.
        return <strong key={markKey} className="font-bold">{acc}</strong>;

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
        const style: React.CSSProperties = {};
        if (typeof fontSize === "string" && allowedSizes.includes(fontSize)) {
          style.fontSize = fontSize;
        }
        const color = safeTextColor(mark.attrs?.color);
        if (color) style.color = color;
        return (
          <span key={markKey} style={Object.keys(style).length > 0 ? style : undefined}>
            {acc}
          </span>
        );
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
        <p key={key} dir="auto" style={safeTextAlignment(node.attrs?.textAlign)}>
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
      const HeadingTag = `h${level}` as "h1" | "h2" | "h3" | "h4" | "h5" | "h6";

      return (
        <HeadingTag key={key} dir="auto" style={headingStyle}>
          {children}
        </HeadingTag>
      );
    }

    case "bulletList":
      return (
        <ul key={key} dir="auto">
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </ul>
      );

    case "orderedList": {
      const start = Number(node.attrs?.order ?? node.attrs?.start) || 1;
      return (
        <ol key={key} start={start} dir="auto">
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </ol>
      );
    }

    case "listItem":
      return (
        <li key={key}>
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </li>
      );

    case "blockquote":
      return (
        <blockquote key={key} dir="auto">
          {node.content?.map((child, i) => renderNode(child, i, params, locale, baseFontSize))}
        </blockquote>
      );

    case "codeBlock":
      return (
        <pre key={key}>
          <code>{node.content?.map((child) => child.text ?? "").join("")}</code>
        </pre>
      );

    case "horizontalRule":
      return <hr key={key} />;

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

      return (
        <InlineLessonImage
          key={key}
          assetId={assetId}
          fallbackSrc={fallbackSrc}
          alt={alt}
          title={title}
          alignment={node.attrs?.alignment}
          widthPercent={node.attrs?.widthPercent}
          width={node.attrs?.width}
          caption={node.attrs?.caption}
          textWrap={node.attrs?.textWrap}
          frame={node.attrs?.frame}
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

export function RichTextContent({
  content,
  params,
  locale = "en",
  baseFontSize = "sm",
  className,
  steps,
  onStepViewed,
}: RichTextContentProps) {
  if (!content || !Array.isArray(content.content) || content.content.length === 0) {
    return null;
  }

  return (
    <div dir="auto" className={`lesson-prose rich-text-content max-w-none ${className ?? ""}`}>
      {content.content.map((node, i) => {
        const step = steps?.[i];
        const isCurrentIncompleteStep = step && step.status !== "completed" && step.status !== "locked";
        return (
          <React.Fragment key={`step-node-${step?.id ?? i}`}>
            {renderNode(node, i, params, locale, baseFontSize)}
            {isCurrentIncompleteStep && onStepViewed && (
              <StepVisibilitySentinel stepId={step.id} onViewed={onStepViewed} />
            )}
          </React.Fragment>
        );
      })}
    </div>
  );
}

export default function LessonTextBlock({ block, params, locale = "en", steps, onStepViewed }: LessonTextBlockProps) {
  const content = block.content_json as TipTapDocument | null;

  if (!content || !Array.isArray(content.content) || content.content.length === 0) {
    return null;
  }

  return (
    <article className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:p-7">
      <RichTextContent content={content} params={params} locale={locale} steps={steps} onStepViewed={onStepViewed} />
    </article>
  );
}
