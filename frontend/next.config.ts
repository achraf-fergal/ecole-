
import type { NextConfig } from "next";

const remotePatterns: {
  protocol: "http" | "https";
  hostname: string;
  port?: string;
  pathname: string;
}[] = [];

function getLaravelApiOrigin(): string {
  const isDevelopment = process.env.NODE_ENV === "development";

  const allowLocalHttpApi =
    isDevelopment ||
    process.env.ALLOW_LOCAL_HTTP_API === "true";
      const configuredUrl = process.env.LARAVEL_API_URL?.trim();
  if (!configuredUrl && !isDevelopment) {
    throw new Error("LARAVEL_API_URL must be configured when building or running Next.js outside development.");
  }

  const rawUrl = configuredUrl || "http://127.0.0.1:8000";
  let apiUrl: URL;
  try {
    apiUrl = new URL(rawUrl);
  } catch {
    throw new Error("LARAVEL_API_URL must be a valid absolute HTTP(S) URL.");
  }

  if (
    (apiUrl.protocol !== "https:" && apiUrl.protocol !== "http:") ||
    apiUrl.username ||
    apiUrl.password ||
    apiUrl.pathname !== "/" ||
    apiUrl.search ||
    apiUrl.hash
  ) {
    throw new Error("LARAVEL_API_URL must contain only an HTTP(S) origin without credentials, path, query, or fragment.");
  }

  if (apiUrl.protocol === "http:") {
    const localHosts = new Set([
      "localhost",
      "127.0.0.1",
      "::1",
      "[::1]",
    ]);
  
    const isLocalHost = localHosts.has(
      apiUrl.hostname.toLowerCase()
    );
  
    if (!isLocalHost || !allowLocalHttpApi) {
      throw new Error(
        [
          "LARAVEL_API_URL may use HTTP only for localhost.",
          "For local builds, set ALLOW_LOCAL_HTTP_API=true.",
          "Production deployments must use HTTPS.",
        ].join(" ")
      );
    }
  }

  return apiUrl.origin.replace(/\/+$/, "");
}

const laravelApiOrigin = getLaravelApiOrigin();
const laravelApiUrl = new URL(laravelApiOrigin);

// Course cover uploads use Laravel's public storage disk.
remotePatterns.push({
  protocol: laravelApiUrl.protocol.slice(0, -1) as "http" | "https",
  hostname: laravelApiUrl.hostname,
  port: laravelApiUrl.port,
  pathname: "/storage/**",
});

if (
  process.env.NODE_ENV === "development" &&
  ["localhost", "127.0.0.1"].includes(laravelApiUrl.hostname.toLowerCase())
) {
  for (const hostname of ["localhost", "127.0.0.1"]) {
    if (hostname === laravelApiUrl.hostname) continue;
    remotePatterns.push({
      protocol: "http",
      hostname,
      port: laravelApiUrl.port,
      pathname: "/storage/**",
    });
  }
}

// Optional: allow images from the configured Laravel media host.
if (process.env.MEDIA_BASE_URL) {
  const mediaUrl = new URL(process.env.MEDIA_BASE_URL);

  if (
    mediaUrl.protocol !== "https:" &&
    !(process.env.NODE_ENV === "development" &&
      mediaUrl.protocol === "http:")
  ) {
    throw new Error(
      "MEDIA_BASE_URL must use HTTPS outside development."
    );
  }

  const basePath = mediaUrl.pathname.replace(/\/+$/, "");

  remotePatterns.push({
    protocol: mediaUrl.protocol.slice(0, -1) as "http" | "https",
    hostname: mediaUrl.hostname,
    port: mediaUrl.port,
    pathname: `${basePath}/**`,
  });
}

const nextConfig: NextConfig = {
  allowedDevOrigins: ["192.168.1.10"],

  async rewrites() {
    return [
      {
        source: "/api/:path*",
        destination: `${laravelApiOrigin}/api/:path*`,
      },
    ];
  },

  images: {
    remotePatterns,
  },

  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          {
            key: "Content-Security-Policy",
            value: "frame-src 'self' https://*.cloudflarestream.com https://www.youtube-nocookie.com https://drive.google.com;",
          },
        ],
      },
    ];
  },

  cacheComponents: true,
  partialPrefetching: true,

  turbopack: {
    rules: {
      "*.css": {
        condition: { not: { path: /\.module\.css$/ } },
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
