"use client";

import { useEffect, useRef, useState } from "react";
import type {
  CloudflareVideoAccess,
  ExternalVideoAccess,
  VideoPlaybackHeartbeatResult,
} from "@/lib/learning";

type VideoAccess = CloudflareVideoAccess | ExternalVideoAccess;

interface LessonVideoPlayerProps {
  access: VideoAccess;
  title: string;
  caption: string | null;
  posterUrl?: string | null;
  locale?: "en" | "fr";
  onHeartbeat?: (
    trackingToken: string,
    currentTimeSeconds: number,
    isPlaying: boolean
  ) => Promise<VideoPlaybackHeartbeatResult>;
  onWatched?: (trackingToken: string) => void;
  onSelfAttested?: () => void;
}

interface PlaybackTracker {
  completed: boolean;
  heartbeatInFlight: boolean;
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
      onError: (event: { data: number }) => void;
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

const HEARTBEAT_INTERVAL_MS = 5_000;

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
    return /^customer-[a-z0-9-]+\\.cloudflarestream\\.com$/i.test(url.hostname)
      && /^\\/[A-Za-z0-9_.-]+\\/iframe$/.test(url.pathname);
  }
  if (access.provider === "youtube") {
    return url.hostname === "www.youtube-nocookie.com" && /^\\/embed\\/[A-Za-z0-9_-]{11}$/.test(url.pathname);
  }
  return access.provider === "google_drive"
    && url.hostname === "drive.google.com"
    && /^\\/file\\/d\\/[A-Za-z0-9_-]{10,200}\\/preview$/.test(url.pathname);
}

export default function LessonVideoPlayer({
  access,
  title,
  caption,
  posterUrl,
  locale = "en",
  onHeartbeat,
  onWatched,
  onSelfAttested,
}: LessonVideoPlayerProps) {
  const [isLoading, setIsLoading] = useState(true);
  const [hasError, setHasError] = useState(false);
  const [trackingUnavailable, setTrackingUnavailable] = useState(false);
  const [retryCount, setRetryCount] = useState(0);
  const [markedWatched, setMarkedWatched] = useState(false);
  const iframeRef = useRef<HTMLIFrameElement | null>(null);
  const trackerRef = useRef<PlaybackTracker>({ completed: false, heartbeatInFlight: false });
  const onHeartbeatRef = useRef(onHeartbeat);
  const onWatchedRef = useRef(onWatched);

  useEffect(() => { onHeartbeatRef.current = onHeartbeat; }, [onHeartbeat]);
  useEffect(() => { onWatchedRef.current = onWatched; }, [onWatched]);

  const t = (text: string) => locale === "fr"
    ? (text === "Loading video…" ? "Chargement de la vidéo…" : text)
    : text;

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
    trackerRef.current = { completed: false, heartbeatInFlight: false };

    const sendHeartbeat = async (currentTime: number, isPlaying: boolean): Promise<void> => {
      const trackingToken = access.tracking_token;
      const heartbeat = onHeartbeatRef.current;
      if (!trackingToken || !heartbeat || trackerRef.current.completed || trackerRef.current.heartbeatInFlight) return;
      if (!Number.isFinite(currentTime) || currentTime < 0) return;

      trackerRef.current.heartbeatInFlight = true;
      try {
        const result = await heartbeat(trackingToken, currentTime, isPlaying);
        if (cancelled) return;
        setTrackingUnavailable(false);
        if (result.eligible && !trackerRef.current.completed) {
          trackerRef.current.completed = true;
          onWatchedRef.current?.(trackingToken);
        }
      } catch {
        if (!cancelled) setTrackingUnavailable(true);
      } finally {
        trackerRef.current.heartbeatInFlight = false;
      }
    };

    const stopTimer = () => {
      if (timer !== null) {
        window.clearInterval(timer);
        timer = null;
      }
    };

    if (access.provider === "youtube") {
      void loadPlayerApi("https://www.youtube.com/iframe_api", () => Boolean(window.YT?.Player))
        .then(() => {
          if (cancelled || !window.YT) return;
          const player = new window.YT.Player(iframe, {
            events: {
              onReady: () => { if (!cancelled) setIsLoading(false); },
              onStateChange: (event) => {
                const isPlaying = event.data === window.YT?.PlayerState.PLAYING;
                stopTimer();
                if (isPlaying) {
                  void sendHeartbeat(player.getCurrentTime(), true);
                  timer = window.setInterval(() => {
                    void sendHeartbeat(player.getCurrentTime(), true);
                  }, HEARTBEAT_INTERVAL_MS);
                } else {
                  void sendHeartbeat(player.getCurrentTime(), false);
                }
              },
              onError: () => {
                stopTimer();
                if (!cancelled) {
                  setHasError(true);
                  setIsLoading(false);
                }
              },
            },
          });
          cleanup = () => {
            stopTimer();
            player.destroy();
          };
        })
        .catch(() => {
          if (!cancelled) {
            setTrackingUnavailable(true);
            setIsLoading(false);
          }
        });
    } else {
      void loadPlayerApi("https://embed.cloudflarestream.com/embed/sdk.latest.js", () => Boolean(window.Stream))
        .then(() => {
          if (cancelled || !window.Stream) return;
          const player = window.Stream(iframe);
          setIsLoading(false);
          const onPlay = () => {
            stopTimer();
            void sendHeartbeat(player.currentTime, true);
            timer = window.setInterval(() => {
              void sendHeartbeat(player.currentTime, true);
            }, HEARTBEAT_INTERVAL_MS);
          };
          const onPause = () => {
            stopTimer();
            void sendHeartbeat(player.currentTime, false);
          };
          const onEnded = () => {
            stopTimer();
            void sendHeartbeat(player.currentTime, false);
          };
          const onWaiting = () => {
            stopTimer();
            void sendHeartbeat(player.currentTime, false);
          };
          const onError = () => {
            stopTimer();
            if (!cancelled) {
              setHasError(true);
              setIsLoading(false);
            }
          };
          player.addEventListener("play", onPlay);
          player.addEventListener("playing", onPlay);
          player.addEventListener("pause", onPause);
          player.addEventListener("waiting", onWaiting);
          player.addEventListener("ended", onEnded);
          player.addEventListener("error", onError);
          cleanup = () => {
            stopTimer();
            player.removeEventListener("play", onPlay);
            player.removeEventListener("playing", onPlay);
            player.removeEventListener("pause", onPause);
            player.removeEventListener("waiting", onWaiting);
            player.removeEventListener("ended", onEnded);
            player.removeEventListener("error", onError);
          };
        })
        .catch(() => {
          if (!cancelled) {
            setTrackingUnavailable(true);
            setIsLoading(false);
          }
        });
    }

    return () => {
      cancelled = true;
      stopTimer();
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
      {trackingUnavailable && access.provider !== "google_drive" && onHeartbeat && (
        <div role="status" className="mt-3 flex flex-wrap items-center gap-3 text-xs text-amber-800">
          <span>
            Playback progress could not be confirmed by the learning server. This step remains incomplete until a new tracking session is started.
            <button type="button" onClick={() => window.location.reload()} className="ml-1 font-semibold underline">Reload lesson and retry</button>
          </span>
        </div>
      )}
      {access.provider === "youtube" && <p className="mt-3 text-xs leading-5 text-slate-500">{onHeartbeat && access.tracking_token ? "Playback progress is tracked using YouTube’s IFrame API and server-received heartbeats. This reduces simple completion bypasses but does not prove human attention." : "This video is available as a resource and is not connected to a required lesson-progress step."} Some videos cannot be embedded because of the owner’s settings or YouTube restrictions.{openUrl && <> <a href={openUrl} target="_blank" rel="noopener noreferrer" className="font-semibold underline">Open on YouTube</a>.</>}</p>}
      {access.provider === "google_drive" && (
        <div className="mt-3 flex flex-wrap items-center justify-between gap-3 text-xs leading-5 text-slate-500">
          <span>Google Drive playback does not expose automatic watched progress.</span>
          {onSelfAttested && !markedWatched && (
            <button
              type="button"
              onClick={() => { setMarkedWatched(true); trackerRef.current.completed = true; onSelfAttested(); }}
              className="rounded-lg bg-[#092443] px-3 py-1.5 font-bold text-white transition hover:bg-[#123b64]"
            >
              Confirm I watched this video (self-attested)
            </button>
          )}
        </div>
      )}
    </div>
  );
}
