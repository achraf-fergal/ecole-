
"use client";

import { useEffect, useRef, useState } from "react";

import {
  downloadLessonAsset,
  getLessonAssetAccess,
  LearningApiError,
  type CloudflareVideoAccess,
  type ExternalAssetAccess,
  type ExternalVideoAccess,
  type LearningLessonAsset,
  type LearningRouteParams,
  type LearningAccessMode,
  type LessonAssetAccess,
  type VideoPlaybackHeartbeatResult,
  type StoredAssetAccess,
} from "@/lib/learning";
import LessonVideoPlayer from "@/components/learning/lesson-video-player";

function isStoredAsset(access: LessonAssetAccess): access is StoredAssetAccess {
  return "type" in access && access.type === "stored_asset";
}

function isExternalAsset(access: LessonAssetAccess): access is ExternalAssetAccess {
  return "type" in access && access.type === "external_link";
}

function isCloudflareVideo(access: LessonAssetAccess): access is CloudflareVideoAccess {
  return "provider" in access && access.provider === "cloudflare_stream";
}

function isExternalVideo(access: LessonAssetAccess): access is ExternalVideoAccess {
  return "type" in access && access.type === "external_video";
}

interface LessonAssetViewerProps {
  asset: LearningLessonAsset;
  params: LearningRouteParams;
  accessMode?: LearningAccessMode;
  autoPreviewImages?: boolean;
  autoPreviewVideos?: boolean;
  locale?: "en" | "fr";
  stepId?: number;
  onStepViewed?: (stepId: number, event: "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | "video_self_attested", trackingToken?: string) => void;
  onVideoHeartbeat?: (trackingToken: string, currentTimeSeconds: number, isPlaying: boolean) => Promise<VideoPlaybackHeartbeatResult>;
}

const ASSET_VIEWER_FR: Record<string, string> = {
  "Your session has expired. Sign in again.": "Votre session a expiré. Reconnectez-vous.",
  "Unable to open this resource.": "Impossible d'ouvrir cette ressource.",
  "Download failed.": "Le téléchargement a échoué.",
  "Learning resource": "Ressource pédagogique",
  "Archived — restore to preview": "Archivé — restaurez pour afficher l'aperçu",
  "Loading...": "Chargement…",
  "Load video": "Charger la vidéo",
  "Video preview": "Aperçu vidéo",
  "Preparing video player...": "Préparation du lecteur vidéo...",
  "View image": "Afficher l'image",
  "Open resource": "Ouvrir la ressource",
  "Downloading...": "Téléchargement…",
  Download: "Télécharger",
  Retry: "Réessayer",
  "The image could not be loaded.": "L'image n'a pas pu être chargée.",
  "Retry image": "Réessayer de charger l'image",
  "File name": "Nom du fichier",
  "File type": "Type de fichier",
  "File size": "Taille du fichier",
  "PDF Preview": "Aperçu PDF",
};

function assetViewerText(locale: "en" | "fr", text: string): string {
  return locale === "fr" ? ASSET_VIEWER_FR[text] ?? text : text;
}

function AssetIcon({ type }: { type: string }) {
  const paths: Record<string, string> = {
    video: "M5 5h14v14H5z M10 9l5 3-5 3z",
    image: "M4 5h16v14H4z M4 15l5-5 4 4 3-3 4 4",
    file: "M6 3h8l4 4v14H6z M14 3v5h5 M9 13h6 M9 17h6",
    external_link: "M14 4h6v6 M20 4l-9 9 M17 13v6H4V6h6",
  };

  return (
    <svg
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      className="h-5 w-5"
      aria-hidden="true"
    >
      <path d={paths[type] ?? paths.file} />
    </svg>
  );
}

export default function LessonAssetViewer({
  asset,
  params,
  accessMode = "student",
  autoPreviewImages = true,
  autoPreviewVideos = true,
  locale = "en",
  stepId,
  onStepViewed,
  onVideoHeartbeat,
}: LessonAssetViewerProps) {
  const t = (text: string) => assetViewerText(locale, text);
  const { centerSlug, courseSlug, lessonId } = params;
  const videoPreviewRef = useRef<HTMLDivElement | null>(null);
  const imageRef = useRef<HTMLImageElement | null>(null);
  const pdfRef = useRef<HTMLIFrameElement | null>(null);
  const viewedEventRef = useRef(false);
  const [imageLoaded, setImageLoaded] = useState(false);
  const [pdfLoaded, setPdfLoaded] = useState(false);
  const [access, setAccess] = useState<LessonAssetAccess | null>(null);
  const [isLoading, setIsLoading] = useState(false);
  const [isDownloading, setIsDownloading] = useState(false);
  const [error, setError] = useState("");
  const [imageLoadFailed, setImageLoadFailed] = useState(false);
  const [failedVideoThumbnailUrl, setFailedVideoThumbnailUrl] = useState<string | null>(null);
  const [isVideoNearViewport, setIsVideoNearViewport] = useState(false);

  const isVideo = asset.asset_type === "video";
  const isImage = asset.asset_type === "image";
  const shouldAutoPreview =
    (isImage && autoPreviewImages) || (isVideo && autoPreviewVideos && isVideoNearViewport);
  const isPdf = asset.mime_type === "application/pdf";
  const isArchived = asset.status === "archived";

  useEffect(() => {
    if (!stepId || !onStepViewed || !imageLoaded || viewedEventRef.current) return;
    const image = imageRef.current;
    if (!image || typeof IntersectionObserver !== "function") return;
    let dwellTimer: number | null = null;
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting && entry.intersectionRatio >= 0.25)) {
        if (dwellTimer === null) {
          dwellTimer = window.setTimeout(() => {
            viewedEventRef.current = true;
            onStepViewed(stepId, "image_viewed");
          }, 600);
        }
      } else if (dwellTimer !== null) {
        window.clearTimeout(dwellTimer);
        dwellTimer = null;
      }
    }, { threshold: [0, 0.25, 1] });
    observer.observe(image);
    return () => {
      observer.disconnect();
      if (dwellTimer !== null) window.clearTimeout(dwellTimer);
    };
  }, [imageLoaded, onStepViewed, stepId, access]);

  useEffect(() => {
    if (!stepId || !onStepViewed || !isPdf || !access || !pdfLoaded || viewedEventRef.current) return;
    const frame = pdfRef.current;
    if (!frame || typeof IntersectionObserver !== "function") return;
    let dwellTimer: number | null = null;
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting && entry.intersectionRatio >= 0.5)) {
        if (dwellTimer === null) {
          dwellTimer = window.setTimeout(() => {
            viewedEventRef.current = true;
            onStepViewed(stepId, "pdf_opened");
          }, 900);
        }
      } else if (dwellTimer !== null) {
        window.clearTimeout(dwellTimer);
        dwellTimer = null;
      }
    }, { threshold: [0, 0.5, 1] });
    observer.observe(frame);
    return () => {
      observer.disconnect();
      if (dwellTimer !== null) window.clearTimeout(dwellTimer);
    };
  }, [access, isPdf, onStepViewed, pdfLoaded, stepId]);

  const videoThumbnailFailed = Boolean(
    asset.video_thumbnail_url && failedVideoThumbnailUrl === asset.video_thumbnail_url
  );

  useEffect(() => {
    if (!isVideo || !autoPreviewVideos || isArchived || access || isVideoNearViewport) return;

    const element = videoPreviewRef.current;
    if (!element) return;

    const IntersectionObserverConstructor = window.IntersectionObserver;
    if (typeof IntersectionObserverConstructor !== "function") {
      const timer = window.setTimeout(() => setIsVideoNearViewport(true), 0);
      return () => window.clearTimeout(timer);
    }

    const observer = new IntersectionObserverConstructor(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setIsVideoNearViewport(true);
          observer.disconnect();
        }
      },
      { rootMargin: "320px 0px" }
    );

    observer.observe(element);
    return () => observer.disconnect();
  }, [access, accessMode, autoPreviewVideos, isArchived, isVideo, isVideoNearViewport]);

  useEffect(() => {
    if (!shouldAutoPreview || isArchived || access || error) return;

    let cancelled = false;
    getLessonAssetAccess({ centerSlug, courseSlug, lessonId }, asset.id, accessMode, stepId)
      .then((result) => {
        if (!cancelled) {
          setImageLoadFailed(false);
          setImageLoaded(false);
          setPdfLoaded(false);
          viewedEventRef.current = false;
          setAccess(result);
        }
      })
      .catch((err: unknown) => {
        if (cancelled) return;
        if (err instanceof LearningApiError && err.status === 401) {
          setError(assetViewerText(locale, "Your session has expired. Sign in again."));
        } else {
          setError(
            err instanceof Error
              ? err.message
              : assetViewerText(locale, "Unable to open this resource.")
          );
        }
      });

    return () => {
      cancelled = true;
    };
  }, [access, accessMode, asset.id, centerSlug, courseSlug, error, isArchived, lessonId, locale, shouldAutoPreview, stepId]);

  async function handleOpen() {
    if (isArchived || isLoading || access) return;

    setError("");
    setIsLoading(true);

    try {
      const result = await getLessonAssetAccess(
        params,
        asset.id,
        accessMode,
        stepId
      );

      setImageLoadFailed(false);
      setImageLoaded(false);
      setPdfLoaded(false);
      viewedEventRef.current = false;
      setAccess(result);
    } catch (err: unknown) {
      if (
        err instanceof LearningApiError &&
        err.status === 401
      ) {
        setError(t("Your session has expired. Sign in again."));
      } else {
        setError(
          err instanceof Error
            ? err.message
            : t("Unable to open this resource.")
        );
      }
    } finally {
      setIsLoading(false);
    }
  }

  async function handleDownload() {
    if (isArchived || !asset.is_downloadable || isDownloading) return;

    setError("");
    setIsDownloading(true);

    try {
      const result = await downloadLessonAsset(
        params,
        asset.id,
        accessMode
      );

      const objectUrl = URL.createObjectURL(result.blob);
      const anchor = document.createElement("a");

      anchor.href = objectUrl;
      anchor.download = result.filename;

      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();

      window.setTimeout(() => {
        URL.revokeObjectURL(objectUrl);
      }, 1000);
    } catch (err: unknown) {
      setError(
        err instanceof Error
          ? err.message
          : t("Download failed.")
      );
    } finally {
      setIsDownloading(false);
    }
  }

  const title =
    asset.title ||
    asset.original_filename ||
    t("Learning resource");

  const fileSize = asset.size_bytes === null
    ? null
    : asset.size_bytes < 1024
      ? `${asset.size_bytes} bytes`
      : asset.size_bytes < 1024 * 1024
        ? `${(asset.size_bytes / 1024).toFixed(1)} KB`
        : `${(asset.size_bytes / (1024 * 1024)).toFixed(1)} MB`;
  const duration = asset.duration_seconds === null
    ? null
    : `${Math.floor(asset.duration_seconds / 60)}:${String(asset.duration_seconds % 60).padStart(2, "0")}`;

  function retryImage() {
    setImageLoadFailed(false);
    setImageLoaded(false);
    viewedEventRef.current = false;
    setAccess(null);
    setError("");
  }

  const compactImage = isImage && autoPreviewImages && !isArchived;

  if (compactImage) {
    const figureCaption = access && isStoredAsset(access) ? access.caption : null;

    return (
      <figure className="mx-auto w-full max-w-3xl">
        {error ? (
          <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700">
            {error}
            <button
              type="button"
              className="ms-2 font-bold underline"
              onClick={() => {
                setError("");
                setAccess(null);
              }}
            >
              {t("Retry")}
            </button>
          </div>
        ) : !access ? (
          <div aria-busy="true" className="aspect-video w-full animate-pulse rounded-xl bg-slate-100" />
        ) : isStoredAsset(access) && !imageLoadFailed ? (
          // eslint-disable-next-line @next/next/no-img-element
          <img
            ref={imageRef}
            src={access.url}
            alt={access.alt_text || title}
            loading="lazy"
            decoding="async"
            onLoad={() => setImageLoaded(true)}
            onError={() => setImageLoadFailed(true)}
            className="block h-auto w-full rounded-xl border border-slate-200"
          />
        ) : (
          <div className="flex flex-col items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-6 text-center">
            <p role="alert" className="text-sm font-semibold text-slate-600">
              {t("The image could not be loaded.")}
            </p>
            <button
              type="button"
              onClick={retryImage}
              className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:border-[#0e8988] hover:text-[#0e8988]"
            >
              {t("Retry image")}
            </button>
          </div>
        )}

        {figureCaption && (
          <figcaption className="mt-2 text-center text-sm text-slate-600">{figureCaption}</figcaption>
        )}

        {asset.is_downloadable && (
          <div className="mt-2 text-center">
            <button
              type="button"
              onClick={handleDownload}
              disabled={isDownloading}
              className="text-xs font-bold text-[#0b6f6e] underline disabled:opacity-50"
            >
              {isDownloading ? t("Downloading...") : t("Download")}
            </button>
          </div>
        )}
      </figure>
    );
  }

  return (
    <article className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
      <div className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
        <div className="flex min-w-0 items-center gap-3">
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#e8f5f3] text-[#0e8988]">
            <AssetIcon type={asset.asset_type} />
          </span>

          <div className="min-w-0">
            <h3 className="truncate text-sm font-extrabold text-[#102b4c]">
              {title}
            </h3>

            <p className="mt-1 text-[11px] capitalize text-slate-500">
              {asset.asset_type.replace("_", " ")}
              {asset.mime_type ? ` · ${asset.mime_type}` : ""}
            </p>
          </div>
        </div>

        <div className="flex shrink-0 flex-wrap items-center gap-2">
          {isArchived ? (
            <span className="rounded-lg bg-slate-100 px-3 py-2 text-xs font-bold text-slate-600">
              {t("Archived — restore to preview")}
            </span>
          ) : !access && (!isVideo || !autoPreviewVideos) ? (
            <button
              type="button"
              onClick={handleOpen}
              disabled={isLoading}
              className="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white transition hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-50"
            >
              {isLoading
                ? t("Loading...")
                : isVideo
                  ? t("Load video")
                  : isImage
                    ? t("View image")
                    : t("Open resource")}
            </button>
          ) : null}

          {asset.is_downloadable && !isArchived && (
            <button
              type="button"
              onClick={handleDownload}
              disabled={isDownloading}
              className="inline-flex min-h-10 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-slate-700 transition hover:border-[#0e8988] hover:text-[#0e8988] disabled:opacity-50"
            >
              {isDownloading ? t("Downloading...") : t("Download")}
            </button>
          )}
        </div>
      </div>

      {error && (
        <div
          role="alert"
          className="mx-4 mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-6 text-red-700 sm:mx-5"
        >
          {error}
          <button
            type="button"
            onClick={() => {
              setError("");
              setAccess(null);
            }}
            className="ml-2 font-bold underline"
          >
            {t("Retry")}
          </button>
        </div>
      )}

      {isVideo && !access && !isArchived && (
        <div className="border-t border-slate-100 p-4 sm:p-5">
          <div
            ref={videoPreviewRef}
            role="group"
            aria-label={`${title} — ${t("Video preview")}${duration ? `, ${duration}` : ""}`}
            aria-busy={autoPreviewVideos && isVideoNearViewport && !error}
            className="relative isolate flex aspect-video items-center justify-center overflow-hidden rounded-xl bg-gradient-to-br from-[#123b64] via-[#071d36] to-black text-white"
          >
            {asset.video_thumbnail_url && !videoThumbnailFailed && (
              // This is a provider thumbnail URL constructed by the API from validated YouTube metadata.
              // eslint-disable-next-line @next/next/no-img-element
              <img
                src={asset.video_thumbnail_url}
                alt=""
                aria-hidden="true"
                loading="lazy"
                onError={() => setFailedVideoThumbnailUrl(asset.video_thumbnail_url ?? null)}
                className="absolute inset-0 h-full w-full object-cover"
              />
            )}
            <div className="absolute inset-0 bg-gradient-to-t from-black/75 via-black/10 to-black/20" aria-hidden="true" />
            <div className="relative flex flex-col items-center gap-3 px-5 text-center">
              <span className="flex h-14 w-14 items-center justify-center rounded-full border border-white/50 bg-black/40 shadow-lg backdrop-blur-sm" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="currentColor" className="ml-1 h-6 w-6">
                  <path d="M7 4.8c0-.8.9-1.3 1.6-.9l11 7.1a1.2 1.2 0 0 1 0 2L8.6 20.1c-.7.4-1.6-.1-1.6-.9V4.8Z" />
                </svg>
              </span>
              <span className="rounded-full border border-white/30 bg-black/40 px-3 py-1.5 text-xs font-bold backdrop-blur-sm">
                {t("Video preview")}{duration ? ` · ${duration}` : ""}
              </span>
            </div>
            {autoPreviewVideos && isVideoNearViewport && !error && (
              <span role="status" className="absolute right-3 top-3 inline-flex items-center gap-2 rounded-full bg-black/65 px-3 py-1.5 text-xs font-semibold text-white">
                <span className="h-3.5 w-3.5 animate-spin rounded-full border-2 border-white/35 border-t-white" aria-hidden="true" />
                {t("Preparing video player...")}
              </span>
            )}
          </div>
        </div>
      )}

      {access && !isArchived && (
        <div className="border-t border-slate-100 p-4 sm:p-5">
          {isStoredAsset(access) && isImage && (
            <div className="grid gap-4 sm:grid-cols-[minmax(0,1.2fr)_minmax(220px,0.8fr)]">
              <div className="flex min-h-56 items-center justify-center overflow-hidden rounded-xl bg-slate-100 p-2 sm:min-h-80">
                {imageLoadFailed ? (
                  <div className="flex flex-col items-center gap-3 p-6 text-center">
                    <p role="alert" className="text-sm font-semibold text-slate-600">
                      {t("The image could not be loaded.")}
                    </p>
                    <button
                      type="button"
                      onClick={retryImage}
                      className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:border-[#0e8988] hover:text-[#0e8988]"
                    >
                      {t("Retry image")}
                    </button>
                  </div>
                ) : (
                  // The URL is short-lived and issued by the protected asset endpoint.
                  // eslint-disable-next-line @next/next/no-img-element
                  <img
                    ref={imageRef}
                    src={access.url}
                    alt={access.alt_text || title}
                    className="mx-auto max-h-[560px] w-full object-contain"
                    loading="lazy"
                    onLoad={() => setImageLoaded(true)}
                    onError={() => { setImageLoaded(false); setImageLoadFailed(true); }}
                  />
                )}
              </div>

              <div className="space-y-4 rounded-xl border border-slate-100 bg-slate-50 p-4">
                <div>
                  <h4 className="text-sm font-extrabold text-[#102b4c]">{title}</h4>
                  {(access.caption || access.alt_text) && (
                    <p className="mt-2 text-xs leading-6 text-slate-600">
                      {access.caption || access.alt_text}
                    </p>
                  )}
                </div>

                <dl className="space-y-2 text-xs">
                  {asset.original_filename && (
                    <div>
                      <dt className="font-bold text-slate-500">{t("File name")}</dt>
                      <dd className="mt-0.5 break-all text-slate-700">{asset.original_filename}</dd>
                    </div>
                  )}
                  {asset.mime_type && (
                    <div>
                      <dt className="font-bold text-slate-500">{t("File type")}</dt>
                      <dd className="mt-0.5 text-slate-700">{asset.mime_type}</dd>
                    </div>
                  )}
                  {fileSize && (
                    <div>
                      <dt className="font-bold text-slate-500">{t("File size")}</dt>
                      <dd className="mt-0.5 text-slate-700">{fileSize}</dd>
                    </div>
                  )}
                </dl>
              </div>
            </div>
          )}

          {isStoredAsset(access) &&
            !isImage &&
            isPdf && (
              <div>
                <div className="mb-3 flex items-center justify-between gap-3">
                  <p className="text-xs font-bold text-slate-600">
                    {t("PDF Preview")}
                  </p>

                  <a
                    href={access.url}
                    target="_blank"
                    rel="noopener noreferrer"
                    onClick={() => {
                      if (stepId && onStepViewed && !viewedEventRef.current) {
                        viewedEventRef.current = true;
                        onStepViewed(stepId, "pdf_opened");
                      }
                    }}
                    className="text-xs font-bold text-[#0e8988] hover:underline"
                  >
                    Open in new tab
                  </a>
                </div>

                <iframe
                  ref={pdfRef}
                  src={access.url}
                  title={title}
                  className="h-[560px] w-full rounded-xl border border-slate-200 bg-slate-50"
                  loading="lazy"
                  onLoad={() => setPdfLoaded(true)}
                />
              </div>
            )}

          {isStoredAsset(access) &&
            !isImage &&
            !isPdf && (
              <div className="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-4">
                <p className="text-xs text-slate-600">
                  This resource is ready to open.
                </p>

                <a
                  href={access.url}
                  target="_blank"
                  rel="noopener noreferrer"
                    onClick={() => {
                      if (stepId && onStepViewed && !viewedEventRef.current) {
                        viewedEventRef.current = true;
                        onStepViewed(stepId, "resource_opened");
                      }
                    }}
                  className="text-xs font-extrabold text-[#0e8988] hover:underline"
                >
                  Open resource →
                </a>
              </div>
            )}

          {(isCloudflareVideo(access) || isExternalVideo(access)) && (
              <div className="space-y-4">
                <LessonVideoPlayer
                  access={access}
                  title={title}
                  caption={asset.caption}
                  posterUrl={asset.video_thumbnail_url}
                  locale={locale}
                  onHeartbeat={stepId && onVideoHeartbeat ? onVideoHeartbeat : undefined}
                  onWatched={(trackingToken) => {
                    if (stepId && onStepViewed && !viewedEventRef.current) {
                      viewedEventRef.current = true;
                      onStepViewed(stepId, "video_watched", trackingToken);
                    }
                  }}
                  onSelfAttested={() => {
                    if (stepId && onStepViewed && !viewedEventRef.current) {
                      viewedEventRef.current = true;
                      onStepViewed(stepId, "video_self_attested");
                    }
                  }}
                />
                <dl className="flex flex-wrap gap-x-8 gap-y-3 rounded-xl bg-slate-50 p-4 text-xs">
                  <div>
                    <dt className="font-bold text-slate-500">Video provider</dt>
                    <dd className="mt-1 capitalize text-slate-700">
                      {access.provider.replaceAll("_", " ")}
                    </dd>
                  </div>
                  {duration && (
                    <div>
                      <dt className="font-bold text-slate-500">Duration</dt>
                      <dd className="mt-1 text-slate-700">{duration}</dd>
                    </div>
                  )}
                  {fileSize && (
                    <div>
                      <dt className="font-bold text-slate-500">File size</dt>
                      <dd className="mt-1 text-slate-700">{fileSize}</dd>
                    </div>
                  )}
                </dl>
                {isCloudflareVideo(access) && (
                  <p className="mt-3 text-[10px] text-slate-400">
                    Secure video access expires at{" "}
                    {new Date(access.expires_at).toLocaleTimeString()}
                  </p>
                )}
              </div>
            )}

          {isExternalAsset(access) && (
            <div className="rounded-xl bg-slate-50 p-4">
              <a
                href={access.url}
                target="_blank"
                rel="noopener noreferrer"
                onClick={() => {
                  if (stepId && onStepViewed && !viewedEventRef.current) {
                    viewedEventRef.current = true;
                    onStepViewed(stepId, "resource_opened");
                  }
                }}
                className="text-sm font-bold text-[#0e8988] hover:underline"
              >
                Open external learning resource →
              </a>
            </div>
          )}
        </div>
      )}
    </article>
  );
}
