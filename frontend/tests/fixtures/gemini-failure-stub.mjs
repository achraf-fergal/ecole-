import { createServer } from "node:http";

const host = process.env.GEMINI_STUB_HOST || "127.0.0.1";
const port = Number(process.env.GEMINI_STUB_PORT || 4010);
let requests = 0;

function sendJson(response, status, body) {
  response.writeHead(status, {
    "content-type": "application/json; charset=utf-8",
    "cache-control": "no-store",
  });
  response.end(JSON.stringify(body));
}

const server = createServer(async (request, response) => {
  const url = new URL(request.url || "/", "http://" + host + ":" + port);

  if (request.method === "GET" && url.pathname === "/health") {
    sendJson(response, 200, { ready: true });
    return;
  }

  if (request.method === "GET" && url.pathname === "/stats") {
    sendJson(response, 200, { requests });
    return;
  }

  if (
    request.method !== "POST"
    || !/^\/v1beta\/models\/[^/]+:generateContent$/.test(url.pathname)
  ) {
    sendJson(response, 404, { error: "not_found" });
    return;
  }

  requests += 1;
  let receivedBytes = 0;

  try {
    for await (const chunk of request) {
      receivedBytes += chunk.length;
      if (receivedBytes > 1024 * 1024) {
        sendJson(response, 413, { error: "payload_too_large" });
        return;
      }
    }
  } catch {
    if (!response.headersSent) {
      sendJson(response, 400, { error: "invalid_request" });
    }
    return;
  }

  // Emulate an upstream outage without logging prompt content or API keys.
  sendJson(response, 503, {
    error: {
      code: 503,
      status: "UNAVAILABLE",
      message: "Injected E2E provider outage.",
    },
  });
});

server.listen(port, host, () => {
  process.stdout.write("Gemini failure stub ready on " + host + ":" + port + "\n");
});

for (const signal of ["SIGINT", "SIGTERM"]) {
  process.on(signal, () => {
    server.close(() => process.exit(0));
  });
}
