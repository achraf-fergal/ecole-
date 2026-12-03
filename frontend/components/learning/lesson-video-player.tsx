"use client";

import { useEffect, useRef, useState } from "react";
import type { CloudflareVideoAccess, ExternalVideoAccess } from "@/lib/learning";

type VideoAccess = CloudflareVideoAccess | ExternalVideoAccess;

interface LessonVideoPlayerProps {
  access: VideoAccess;
  title: string;
  caption: string | null;
  posterUrl?: string | null;
  locale?: "en" | "fr";
  onWatched?: () => void;
}

interface PlaybackTracker {
  isPlaying: boolean;
  lastTime: number | null;
  watchedSeconds: number;
  completed: boolean;
}

interface YouTubePlayer {
  getCurrentTime(): number;
  getDuration(): number;
  destroy(): void;
}

interface YouTubeApi {
  Player: new (element: HTMLIFrameElement, options: {
    events: {
      onReady: () => void;
      onStateChange: (event: { data: number; target: YouTubePlayer }) => void;
    };
  }) => YouTubePlayer;
  PlayerState: { PLAYING: number };
}

interface CloudflarePlayer {
  currentTime: number;
  duration: number;
  addEventListener(name: string, handler: () => void): void;
  removeEventListener(name: string, handler: () => void): void;
}

declare global {
  interface Window {
    YT?: YouTubeApi;
    Stream?: (iframe: HTMLIFrameElement) => CloudflarePlayer;
  }
}

function loadPlayerApi(src: string, isReady: () => boolean): Promise<void> {
  if (isReady()) return Promise.resolve();
  return new Promise((resolve, reject) => {
    const scriptId = src.includes("youtube") ? "youtube-iframe-api" : "cloudflare-stream-player-api";
    let script = document.getElementById(scriptId) as HTMLScriptElement | null;
    if (!script) {
      script = document.createElement("script");
      script.id = scriptId;
      script.src = src;
      script.async = true;
      document.head.appendChild(script);
    }
    const startedAt = Date.now();
    const timer = window.setInterval(() => {
      if (isReady()) {
        window.clearInterval(timer);
        resolve();
      } else if (Date.now() - startedAt > 15000) {
        window.clearInterval(timer);
        reject(new Error("Video playback API did not load."));
      }
    }, 100);
    script.addEventListener("error", () => {
      window.clearInterval(timer);
      reject(new Error("Video playback API failed to load."));
    }, { once: true });
  });
}

function isTrustedEmbedUrl(access: VideoAccess): boolean {
  let url: URL;
  try {
    url = new URL(access.provider === "cloudflare_stream" ? access.player_url : access.embed_url);
  } catch {
    return false;
  }
  if (url.protocol !== "https:" || url.username || url.password) return false;
  if (access.provider === "cloudflare_stream") {
    return /^customer-[a-z0-9-]+\.cloudflarestream\.com$/i.test(url.hostname)
      && /^\/[A-Za-z0-9_.-]+\/iframe$/.test(url.pathname);
  }
  if (access.provider === "youtube") {
    return url.hostname === "www.youtube-nocookie.com" && /^\/embed\/[A-Za-z0-9_-]{11}$/.test(url.pathname);
  }
  return access.provider === "google_drive"
    && url.hostname === "drive.google.com"
    && /^\/file\/d\/[A-Za-z0-9_-]{10,200}\/preview$/.test(url.pathname);
}

export default function LessonVideoPlayer({ access, title, caption, posterUrl, locale = "en", onWatched }: LessonVideoPlayerProps) {
  const [isLoading, setIsLoading] = useState(true);
  const [hasError, setHasError] = useState(false);
  const [trackingUnavailable, setTrackingUnavailable] = useState(false);
  const [retryCount, setRetryCount] = useState(0);
  const iframeRef = useRef<HTMLIFrameElement | null>(null);
  const trackerRef = useRef<PlaybackTracker>({ isPlaying: false, lastTime: null, watchedSeconds: 0, completed: false });
  const onWatchedRef = useRef(onWatched);
  useEffect(() => { onWatchedRef.current = onWatched; }, [onWatched]);
  const t = (text: string) => locale === "fr" ? (text === "Loading video…" ? "Chargement de la vidéo…" : text) : text;

  const [markedWatched, setMarkedWatched] = useState(false);
  const iframeUrl = access.provider === "cloudflare_stream" ? access.player_url : access.embed_url;
  const externalVideo = access.provider === "youtube" || access.provider === "google_drive";
  const openUrl = externalVideo ? access.open_url : null;
  const effectiveIframeSrc = access.provider === "youtube" && typeof window !== "undefined"
    ? `${iframeUrl}${iframeUrl.includes("?") ? "&" : "?"}enablejsapi=1&origin=${encodeURIComponent(window.location.origin)}`
    : iframeUrl;

  useEffect(() => {
    if (access.provider === "google_drive" || hasError) return;
    const iframe = iframeRef.current;
    if (!iframe) return;
    let cancelled = false;
    let timer: number | null = null;
    let cleanup: (() => void) | null = null;
    trackerRef.current = { isPlaying: false, lastTime: null, watchedSeconds: 0, completed: false };

    const countPlayback = (currentTime: number, duration: number) => {
      const tracker = trackerRef.current;
      if (!tracker.isPlaying || !Number.isFinite(currentTime) || !Number.isFinite(duration) || duration <= 0) return;
      if (tracker.lastTime !== null) {
        const elapsed = currentTime - tracker.lastTime;
        if (elapsed > 0 && elapsed <= 2.5) tracker.watchedSeconds += elapsed;
      }
      tracker.lastTime = currentTime;
      if (!tracker.completed && tracker.watchedSeconds >= duration * 0.5) {
        tracker.completed = true;
        onWatchedRef.current?.();
      }
    };

    if (access.provider === "youtube") {
      void loadPlayerApi("https://www.youtube.com/iframe_api", () => Boolean(window.YT?.Player))
        .then(() => {
          if (cancelled || !window.YT) return;
          const player = new window.YT.Player(iframe, {
            events: {
              onReady: () => { setIsLoading(false); setTrackingUnavailable(false); },
              onStateChange: (event) => {
                trackerRef.current.isPlaying = event.data === window.YT?.PlayerState.PLAYING;
                trackerRef.current.lastTime = null;
                if (timer !== null) window.clearInterval(timer);
                timer = trackerRef.current.isPlaying
                  ? window.setInterval(() => countPlayback(player.getCurrentTime(), player.getDuration()), 1000)
                  : null;
              },
            },
          });
          cleanup = () => player.destroy();
        })
        .catch(() => { if (!cancelled) { setTrackingUnavailable(true); setIsLoading(false); } });
    } else {
      void loadPlayerApi("https://embed.cloudflarestream.com/embed/sdk.latest.js", () => Boolean(window.Stream))
        .then(() => {
          if (cancelled || !window.Stream) return;
          const player = window.Stream(iframe);
          setTrackingUnavailable(false);
          const onPlay = () => { trackerRef.current.isPlaying = true; trackerRef.current.lastTime = null; };
          const onPause = () => { trackerRef.current.isPlaying = false; trackerRef.current.lastTime = null; };
          const onSeeking = () => { trackerRef.current.lastTime = null; };
          const onTimeUpdate = () => countPlayback(player.currentTime, player.duration);
          player.addEventListener("play", onPlay);
          player.addEventListener("pause", onPause);
          player.addEventListener("seeking", onSeeking);
          player.addEventListener("timeupdate", onTimeUpdate);
          cleanup = () => {
            player.removeEventListener("play", onPlay);
            player.removeEventListener("pause", onPause);
            player.removeEventListener("seeking", onSeeking);
            player.removeEventListener("timeupdate", onTimeUpdate);
          };
        })
        .catch(() => { if (!cancelled) { setTrackingUnavailable(true); setIsLoading(false); } });
    }

    return () => {
      cancelled = true;
      if (timer !== null) window.clearInterval(timer);
      cleanup?.();
    };
  }, [access, hasError, iframeUrl, retryCount]);

  if (!isTrustedEmbedUrl(access)) {
    return <p role="alert" className="rounded-xl bg-red-50 p-4 text-sm text-red-700">This video provider returned an invalid playback link.</p>;
  }

  return (
    <div>
      <div className="relative aspect-video overflow-hidden rounded-xl bg-[#071d36]">
        {posterUrl && isLoading && (
          // Provider generated thumbnails are validated by the API.
          // eslint-disable-next-line @next/next/no-img-element
          <img src={posterUrl} alt="" aria-hidden="true" className="absolute inset-0 h-full w-full object-cover" />
        )}
        {isLoading && !hasError && <div role="status" className="absolute inset-0 z-10 flex items-center justify-center text-sm font-semibold text-white">{t("Loading video…")}</div>}
        {hasError ? (
          <div role="alert" className="absolute inset-0 flex flex-col items-center justify-center gap-3 p-6 text-center text-sm text-white">
            <p>Unable to load the video player.</p>
            <button type="button" onClick={() => { setHasError(false); setIsLoading(true); setRetryCount((count) => count + 1); }} className="rounded-lg border border-white/50 px-3 py-2 text-xs font-bold hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">Retry video</button>
            {openUrl && <a href={openUrl} target="_blank" rel="noopener noreferrer" className="font-bold underline">Open on {access.provider === "youtube" ? "YouTube" : "Google Drive"}</a>}
          </div>
        ) : (
          <iframe
            ref={iframeRef}
            src={effectiveIframeSrc}
            title={title}
            className="absolute inset-0 h-full w-full"
            loading="lazy"
            referrerPolicy="strict-origin-when-cross-origin"
            sandbox={externalVideo ? "allow-forms allow-scripts allow-same-origin allow-presentation allow-popups" : undefined}
            allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen"
            allowFullScreen
            onLoad={() => setIsLoading(false)}
            onError={() => { setHasError(true); setIsLoading(false); }}
          />
        )}
      </div>
      {caption && <p className="mt-3 text-sm leading-6 text-slate-600">{caption}</p>}
      {trackingUnavailable && access.provider !== "google_drive" && (
        <div role="status" className="mt-3 flex flex-wrap items-center gap-3 text-xs text-amber-800">
          <span>
            Playback progress could not be verified automatically.
            <button type="button" onClick={() => { setTrackingUnavailable(false); setRetryCount((count) => count + 1); }} className="ml-1 font-semibold underline">Retry tracking</button>
          </span>
          {onWatched && !markedWatched && (
            <button
              type="button"
              onClick={() => { setMarkedWatched(true); trackerRef.current.completed = true; onWatchedRef.current?.(); }}
              className="rounded-lg bg-[#092443] px-3 py-1.5 font-bold text-white transition hover:bg-[#123b64]"
            >
              Mark video as watched
            </button>
          )}
        </div>
      )}
      {access.provider === "youtube" && <p className="mt-3 text-xs leading-5 text-slate-500">Playback progress is tracked through YouTube’s IFrame API. Some videos cannot be embedded because of the owner’s settings or YouTube restrictions.{openUrl && <> <a href={openUrl} target="_blank" rel="noopener noreferrer" className="font-semibold underline">Open on YouTube</a>.</>}</p>}
      {access.provider === "google_drive" && (
        <div className="mt-3 flex flex-wrap items-center justify-between gap-3 text-xs leading-5 text-slate-500">
          <span>Google Drive playback does not expose automatic watched progress.</span>
          {onWatched && !markedWatched && (
            <button
              type="button"
              onClick={() => { setMarkedWatched(true); trackerRef.current.completed = true; onWatchedRef.current?.(); }}
              className="rounded-lg bg-[#092443] px-3 py-1.5 font-bold text-white transition hover:bg-[#123b64]"
            >
              Mark video as watched
            </button>
          )}
        </div>
      )}
    </div>
  );
}
