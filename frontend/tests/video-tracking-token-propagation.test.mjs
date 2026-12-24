import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import vm from "node:vm";
import { createRequire } from "node:module";

const require = createRequire(import.meta.url);
const ts = require("typescript");
const React = require("react");
const ReactDOMClient = require("react-dom/client");

const FRONTEND_ROOT = path.resolve(import.meta.dirname, "..");

function createMiniDom() {
  class MiniEventTarget {
    constructor() {
      this._listeners = new Map();
    }
    addEventListener(type, fn) {
      if (!this._listeners.has(type)) this._listeners.set(type, new Set());
      this._listeners.get(type).add(fn);
    }
    removeEventListener(type, fn) {
      this._listeners.get(type)?.delete(fn);
    }
    dispatchEvent(event) {
      for (const fn of this._listeners.get(event.type) ?? []) {
        fn(event);
      }
      if (this.parentNode) {
        this.parentNode.dispatchEvent(event);
      } else if (this.ownerDocument && this !== this.ownerDocument) {
        this.ownerDocument.dispatchEvent(event);
      }
      return true;
    }
  }

  class MiniNode extends MiniEventTarget {
    constructor(nodeType, nodeName) {
      super();
      this.nodeType = nodeType;
      this.nodeName = nodeName;
      this.childNodes = [];
      this.parentNode = null;
      this.ownerDocument = null;
    }
    appendChild(child) {
      if (child.parentNode) child.parentNode.removeChild(child);
      child.parentNode = this;
      this.childNodes.push(child);
      return child;
    }
    insertBefore(child, ref) {
      if (!ref) return this.appendChild(child);
      if (child.parentNode) child.parentNode.removeChild(child);
      const idx = this.childNodes.indexOf(ref);
      if (idx === -1) return this.appendChild(child);
      child.parentNode = this;
      this.childNodes.splice(idx, 0, child);
      return child;
    }
    removeChild(child) {
      const idx = this.childNodes.indexOf(child);
      if (idx !== -1) {
        this.childNodes.splice(idx, 1);
        child.parentNode = null;
      }
      return child;
    }
    get firstChild() {
      return this.childNodes[0] ?? null;
    }
    get textContent() {
      return this.childNodes.map((c) => c.textContent).join("");
    }
    set textContent(val) {
      this.childNodes = val ? [new MiniText(String(val), this.ownerDocument)] : [];
    }
  }

  class MiniText extends MiniNode {
    constructor(data, doc) {
      super(3, "#text");
      this.nodeValue = data;
      this.ownerDocument = doc;
    }
    get textContent() {
      return this.nodeValue;
    }
    set textContent(val) {
      this.nodeValue = String(val);
    }
  }

  class MiniElement extends MiniNode {
    constructor(tagName, doc) {
      super(1, tagName.toUpperCase());
      this.tagName = tagName.toUpperCase();
      this.ownerDocument = doc;
      this.attributes = new Map();
      this.style = {};
      this.className = "";
    }
    setAttribute(name, value) {
      this.attributes.set(name, String(value));
      if (name === "class") this.className = String(value);
    }
    getAttribute(name) {
      return this.attributes.get(name) ?? null;
    }
    removeAttribute(name) {
      this.attributes.delete(name);
    }
    hasAttribute(name) {
      return this.attributes.has(name);
    }
    click() {
      this.dispatchEvent({ type: "click", target: this, currentTarget: this, preventDefault() {} });
    }
    querySelectorAll(predicate) {
      const out = [];
      for (const child of this.childNodes) {
        if (child.nodeType === 1) {
          if (predicate(child)) out.push(child);
          out.push(...child.querySelectorAll(predicate));
        }
      }
      return out;
    }
  }

  const docListeners = new Map();
  const document = {
    nodeType: 9,
    head: null,
    body: null,
    cookie: "XSRF-TOKEN=test-csrf",
    addEventListener(type, fn) {
      if (!docListeners.has(type)) docListeners.set(type, new Set());
      docListeners.get(type).add(fn);
    },
    removeEventListener(type, fn) {
      docListeners.get(type)?.delete(fn);
    },
    dispatchEvent(event) {
      for (const fn of docListeners.get(event.type) ?? []) fn(event);
      return true;
    },
    createElement(tag) {
      return new MiniElement(tag, document);
    },
    createElementNS(_ns, tag) {
      return new MiniElement(tag, document);
    },
    createTextNode(text) {
      return new MiniText(String(text), document);
    },
    createComment() {
      return new MiniNode(8, "#comment");
    },
    getElementById(id) {
      return document.body.querySelectorAll((el) => el.getAttribute("id") === id)[0] ??
        document.head.querySelectorAll((el) => el.getAttribute("id") === id)[0] ?? null;
    },
  };
  document.head = new MiniElement("head", document);
  document.body = new MiniElement("body", document);
  document.activeElement = document.body;

  return { document, MiniElement };
}

function loadTsxModule(relPath, stubs) {
  const cache = new Map();
  function resolveAndLoad(fromDir, spec) {
    if (stubs[spec]) return stubs[spec];
    if (!spec.startsWith("@/") && !spec.startsWith(".")) {
      return require(spec);
    }
    const base = spec.startsWith("@/")
      ? path.join(FRONTEND_ROOT, spec.slice(2))
      : path.resolve(fromDir, spec);
    const candidates = [base, `${base}.ts`, `${base}.tsx`, `${base}.mjs`, path.join(base, "index.ts"), path.join(base, "index.tsx")];
    const filePath = candidates.find((c) => fs.existsSync(c) && fs.statSync(c).isFile());
    if (!filePath) throw new Error(`Cannot resolve ${spec} from ${fromDir}`);
    if (stubs[filePath]) return stubs[filePath];
    if (cache.has(filePath)) return cache.get(filePath).exports;

    const mod = { exports: {} };
    cache.set(filePath, mod);
    const source = fs.readFileSync(filePath, "utf8");
    const { outputText } = ts.transpileModule(source, {
      fileName: filePath.endsWith(".mjs") ? filePath.replace(/\.mjs$/, ".js") : filePath,
      compilerOptions: {
        allowJs: true,
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
        jsx: ts.JsxEmit.ReactJSX,
        esModuleInterop: true,
      },
    });
    const compiled = vm.runInThisContext(
      `(function(exports, require, module, __filename, __dirname) { ${outputText}\n})`,
      { filename: filePath }
    );
    compiled(mod.exports, (childSpec) => resolveAndLoad(path.dirname(filePath), childSpec), mod, filePath, path.dirname(filePath));
    return mod.exports;
  }

  return resolveAndLoad(FRONTEND_ROOT, relPath);
}

async function flushTicks(count = 12) {
  for (let i = 0; i < count; i += 1) {
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
}

async function runVideoFlow({ failFirstCompletion }) {
  const { document, MiniElement } = createMiniDom();
  const rootEl = document.createElement("div");
  document.body.appendChild(rootEl);

  let currentTime = 0;
  let onStateChangeHandler = null;
  let stepCompleted = false;
  let completionAttempts = 0;
  let overviewFetches = 0;
  const completionRequests = [];
  const heartbeatRequests = [];

  const overviewPayload = () => ({
    data: {
      access_mode: "student",
      progress_available: true,
      continue_target: stepCompleted ? { type: "completed" } : { type: "lesson", lesson_id: 10 },
      final_exam: null,
      course: {
        id: 1,
        title: "Course 1",
        slug: "course-1",
        short_description: null,
        duration_hours: 1,
        cover_image_url: null,
        language: "English",
        level: "A1",
        study_format: "online",
        status: "published",
        published_at: "2026-01-01T00:00:00Z",
        progression_mode: "sequential",
      },
      progress_summary: {
        total_lessons: 1,
        completed_lessons: stepCompleted ? 1 : 0,
        in_progress_lessons: stepCompleted ? 0 : 1,
        not_started_lessons: 0,
        completion_percentage: stepCompleted ? 100 : 0,
      },
      modules: [
        {
          id: 2,
          title: "Module 1",
          description: null,
          sort_order: 1,
          status: "published",
          published_at: "2026-01-01T00:00:00Z",
          assessment: null,
          lessons: [
            {
              id: 10,
              title: "Video Lesson",
              description: null,
              content_type: "video",
              duration_minutes: 5,
              sort_order: 1,
              status: "published",
              published_at: "2026-01-01T00:00:00Z",
              progress: { status: stepCompleted ? "completed" : "in_progress", last_position_seconds: 0, started_at: null, completed_at: null, last_accessed_at: null },
              progression: { status: stepCompleted ? "completed" : "in_progress", completed_steps: stepCompleted ? 1 : 0, total_steps: 1 },
            },
          ],
        },
      ],
    },
  });

  const lessonPayload = () => ({
    data: {
      access_mode: "student",
      progress_available: true,
      course: { id: 1, title: "Course 1", slug: "course-1" },
      module: { id: 2, title: "Module 1", sort_order: 1, status: "published", published_at: "2026-01-01T00:00:00Z" },
      lesson: {
        id: 10,
        title: "Video Lesson",
        description: null,
        content_type: "video",
        duration_minutes: 5,
        sort_order: 1,
        status: "published",
        published_at: "2026-01-01T00:00:00Z",
        content_locale: "en",
      },
      blocks: [
        {
          id: 77,
          block_type: "media",
          sort_order: 0,
          content_json: null,
          exercise: null,
          steps: [{ id: 50, lesson_block_id: 77, step_type: "media", node_index: null, sort_order: 0, status: stepCompleted ? "completed" : "not_started", completed_at: null }],
          asset: {
            id: 99,
            title: "Intro Video",
            asset_type: "video",
            mime_type: null,
            original_filename: null,
            size_bytes: null,
            video_provider: "youtube",
            video_thumbnail_url: null,
            external_url: null,
            duration_seconds: 10,
            alt_text: null,
            caption: null,
            is_downloadable: false,
            sort_order: 0,
            status: "active",
          },
        },
      ],
      assets: [],
      progress: { status: stepCompleted ? "completed" : "in_progress", last_position_seconds: 0, started_at: null, completed_at: null, last_accessed_at: null },
      progression: {
        mode: "sequential",
        status: stepCompleted ? "completed" : "in_progress",
        completed_steps: stepCompleted ? 1 : 0,
        total_steps: 1,
        steps: [{ id: 50, lesson_block_id: 77, step_type: "media", node_index: null, sort_order: 0, status: stepCompleted ? "completed" : "not_started", completed_at: null }],
      },
      navigation: { previous_lesson: null, next_lesson: null },
    },
  });

  const prevGlobals = {
    window: globalThis.window,
    document: globalThis.document,
    fetch: globalThis.fetch,
    HTMLElement: globalThis.HTMLElement,
    IS_REACT_ACT_ENVIRONMENT: globalThis.IS_REACT_ACT_ENVIRONMENT,
  };

  globalThis.IS_REACT_ACT_ENVIRONMENT = false;
  globalThis.HTMLElement = MiniElement;
  globalThis.document = document;
  globalThis.window = {
    document,
    HTMLIFrameElement: class HTMLIFrameElement extends MiniElement {},
    IntersectionObserver: class MockIntersectionObserver {
      constructor(cb) {
        this.cb = cb;
      }
      observe(target) {
        setTimeout(() => this.cb([{ target, isIntersecting: true, intersectionRatio: 1 }]), 0);
      }
      disconnect() {}
    },
    location: { origin: "http://localhost:3000" },
    setTimeout,
    clearTimeout,
    // Speed up only this unit test's player heartbeat timer; production remains five seconds.
    setInterval: (callback) => setInterval(callback, 1000),
    clearInterval,
    YT: {
      PlayerState: { PLAYING: 1 },
      Player: function MockYTPlayer(_el, options) {
        onStateChangeHandler = options.events.onStateChange;
        setTimeout(() => options.events.onReady(), 0);
        return {
          getCurrentTime: () => currentTime,
          getDuration: () => 10,
          destroy: () => {},
        };
      },
    },
  };
  const makeResponse = (body, status = 200) =>
    new Response(JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json" },
    });

  globalThis.fetch = async (url, init = {}) => {
    const method = (init.method ?? "GET").toUpperCase();
    const u = String(url);
    if (method === "GET" && u.endsWith("/learn")) {
      overviewFetches += 1;
      return makeResponse(overviewPayload());
    }
    if (method === "GET" && u.endsWith("/learn/lessons/10")) {
      return makeResponse(lessonPayload());
    }
    if (method === "GET" && u.includes("/learn/lessons/10/assets/99/access")) {
      return makeResponse({
        data: {
          type: "external_video",
          provider: "youtube",
          embed_url: "https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ",
          open_url: "https://www.youtube.com/watch?v=dQw4w9WgXcQ",
          tracking_token: "srv-video-token-xyz",
        },
      });
    }
    if (method === "POST" && u.includes("/learn/lessons/10/steps/50/video-heartbeats")) {
      const parsed = JSON.parse(String(init.body ?? "{}"));
      heartbeatRequests.push(parsed);
      return makeResponse({
        data: {
          accumulated_watched_seconds: heartbeatRequests.length * 5,
          required_watch_seconds: 20,
          eligible: heartbeatRequests.length >= 5,
        },
      });
    }
    if (method === "POST" && u.includes("/learn/lessons/10/steps/50/complete")) {
      completionAttempts += 1;
      const parsed = JSON.parse(String(init.body ?? "{}"));
      completionRequests.push(parsed);
      if (failFirstCompletion && completionAttempts === 1) {
        return makeResponse({ message: "Temporary failure" }, 500);
      }
      if (parsed.event === "video_watched" && !parsed.tracking_token) {
        return makeResponse({ message: "A valid video tracking token is required." }, 422);
      }
      stepCompleted = true;
      return makeResponse({ data: { step_id: 50, status: "completed" } });
    }
    return makeResponse({ data: {} });
  };

  const stubs = {
    "next/navigation": {
      useRouter: () => ({ replace: () => {}, push: () => {} }),
      usePathname: () => "/learn/centers/c1/courses/course-1/lessons/10",
    },
    "next/link": ({ children, href, ...props }) => React.createElement("a", { href, ...props }, children),
    "@/components/learning/learning-sidebar": () => React.createElement("aside", null, "sidebar"),
    "@/components/learning/learning-page-skeleton": () => React.createElement("div", null, "loading"),
    "@/components/learning/lesson-text-block": () => React.createElement("div", null, "text"),
    "@/components/learning/lesson-exercise-block": () => React.createElement("div", null, "exercise"),
    "@/components/learning/teacher-exercise-preview": () => React.createElement("div", null, "teacher"),
    "@/lib/auth": {
      authFetch: (endpoint, init) => globalThis.fetch(endpoint, init),
      apiGetMe: async () => ({
        id: 1,
        name: "Student",
        email: "s@example.com",
        status: "active",
        email_verified: true,
        is_platform_admin: false,
        centers: [],
      }),
      getClientCookie: () => "test-csrf",
      getCsrfCookie: async () => "test-csrf",
    },
  };

  const { default: LearningPageClient } = loadTsxModule("./components/learning/learning-page-client.tsx", stubs);
  const root = ReactDOMClient.createRoot(rootEl);

  try {
    root.render(React.createElement(LearningPageClient, { centerSlug: "c1", courseSlug: "course-1", lessonId: 10 }));
    await flushTicks(20);

    assert.ok(onStateChangeHandler, `YouTube player onStateChange handler should be registered. Text: ${rootEl.textContent.slice(0, 300)}`);
    onStateChangeHandler({ data: 1 });
    await flushTicks(2);
    currentTime = 2;
    await new Promise((resolve) => setTimeout(resolve, 1050));
    currentTime = 4;
    await new Promise((resolve) => setTimeout(resolve, 1050));
    currentTime = 6;
    await new Promise((resolve) => setTimeout(resolve, 1050));
    currentTime = 8;
    await new Promise((resolve) => setTimeout(resolve, 1050));
    await flushTicks(10);

    return { rootEl, completionRequests, heartbeatRequests, getOverviewFetches: () => overviewFetches, isStepCompleted: () => stepCompleted, flushTicks };
  } finally {
    globalThis._cleanupVideoTest = async () => {
      onStateChangeHandler?.({ data: 0 });
      root.unmount();
      await flushTicks(5);
      globalThis.window = prevGlobals.window;
      globalThis.document = prevGlobals.document;
      globalThis.fetch = prevGlobals.fetch;
      globalThis.HTMLElement = prevGlobals.HTMLElement;
      globalThis.IS_REACT_ACT_ENVIRONMENT = prevGlobals.IS_REACT_ACT_ENVIRONMENT;
    };
  }
}

test("video tracking token is propagated from LessonVideoPlayer through LearningPageClient to completion API and refreshes progression", async () => {
  const ctx = await runVideoFlow({ failFirstCompletion: false });
  try {
    assert.equal(ctx.completionRequests.length, 1);
    assert.ok(ctx.heartbeatRequests.length >= 5, "Player sends periodic playback heartbeats before completion.");
    assert.ok(ctx.heartbeatRequests.every(request => request.tracking_token === "srv-video-token-xyz"));
    assert.deepEqual(ctx.completionRequests[0], {
      event: "video_watched",
      tracking_token: "srv-video-token-xyz",
    });
    assert.equal(ctx.isStepCompleted(), true);
    assert.ok(ctx.getOverviewFetches() >= 2, "Overview should refresh after successful step completion");
  } finally {
    await globalThis._cleanupVideoTest();
  }
});

test("failed video completion retains tracking_token for Retry lesson update", async () => {
  const ctx = await runVideoFlow({ failFirstCompletion: true });
  try {
    assert.equal(ctx.completionRequests.length, 1);
    assert.equal(ctx.isStepCompleted(), false);

    const retryBtn = ctx.rootEl.querySelectorAll((el) => el.tagName === "BUTTON" && el.textContent.includes("Retry lesson update"))[0];
    assert.ok(retryBtn, "Retry lesson update button should appear on failed completion");
    retryBtn.click();
    await ctx.flushTicks(10);

    assert.equal(ctx.completionRequests.length, 2);
    assert.deepEqual(ctx.completionRequests[1], {
      event: "video_watched",
      tracking_token: "srv-video-token-xyz",
    });
    assert.equal(ctx.isStepCompleted(), true);
  } finally {
    await globalThis._cleanupVideoTest();
  }
});
