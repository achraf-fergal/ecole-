import assert from "node:assert/strict";
import { mkdirSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright";

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ARTIFACTS_DIR = path.join(__dirname, "../artifacts");
const BASE_URL = process.env.BASE_URL || "http://127.0.0.1:3000";
const API_URL = process.env.API_URL || "http://127.0.0.1:8000";
const GEMINI_STUB_URL = process.env.GEMINI_STUB_URL || "http://127.0.0.1:4010";
const CENTER_SLUG = process.env.CENTER_SLUG;
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD;

assert.ok(CENTER_SLUG, "CENTER_SLUG must be supplied by the isolated fixture.");
assert.ok(ADMIN_EMAIL, "E2E_ADMIN_EMAIL must be supplied by the isolated fixture.");
assert.ok(ADMIN_PASSWORD, "E2E_ADMIN_PASSWORD must be supplied by the isolated fixture.");

const assistantPath = "/api/public/centers/" + encodeURIComponent(CENTER_SLUG) + "/assistant/messages";
const browserErrors = [];

async function waitForService(name, url) {
  let lastError;
  for (let attempt = 0; attempt < 60; attempt += 1) {
    try {
      const response = await fetch(url, { signal: AbortSignal.timeout(4000) });
      if (response.ok) {
        console.log(name + " ready (" + response.status + ").");
        return;
      }
      lastError = new Error("HTTP " + response.status);
    } catch (error) {
      lastError = error;
    }
    await new Promise((resolve) => setTimeout(resolve, 1000));
  }

  throw new Error(name + " did not become available at " + url + ".", { cause: lastError });
}

async function geminiRequestCount() {
  const response = await fetch(GEMINI_STUB_URL + "/stats");
  assert.equal(response.status, 200, "Gemini stub statistics endpoint must respond.");
  const payload = await response.json();
  return Number(payload.requests);
}

async function openAssistant(page) {
  await page.goto(BASE_URL + "/", { waitUntil: "networkidle" });
  await page.getByRole("button", { name: "Open assistant", exact: true }).click();
  await page.locator("#assistant-message").waitFor({ state: "visible" });
}

async function sendQuestion(page, question, expectation, previousConversationId = null) {
  const textarea = page.locator("#assistant-message");
  const form = page.locator("form").filter({ has: textarea });
  await textarea.fill(question);

  const responsePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === assistantPath
      && response.request().method() === "POST",
  { timeout: 20000 });

  await form.locator('button[type="submit"]').click();
  const response = await responsePromise;
  const responseText = await response.text();

  assert.equal(
    response.status(),
    200,
    "Assistant API request failed: HTTP " + response.status() + " " + responseText,
  );

  const payload = JSON.parse(responseText);
  assert.ok(payload.data, "Assistant response must contain data.");
  assert.equal(payload.data.status, expectation.status, "Assistant status must match the acceptance expectation.");
  assert.equal(payload.data.answer, expectation.answer, "Assistant must return the expected answer.");
  assert.equal(expectation.locale, response.request().postDataJSON().locale,
    "The browser must submit the detected language.");
  assert.ok(payload.data.conversation_id, "Assistant response must include the public conversation ID.");

  if (previousConversationId) {
    assert.equal(response.request().postDataJSON().conversation_id, previousConversationId,
      "Follow-up messages must continue the same protected conversation.");
    assert.equal(payload.data.conversation_id, previousConversationId,
      "The backend must preserve the existing conversation ID.");
  } else {
    assert.equal(response.request().postDataJSON().conversation_id, null,
      "The first message must create a new conversation.");
  }

  await page.getByText(expectation.answer, { exact: true }).last()
    .waitFor({ state: "visible", timeout: 10000 });

  if (expectation.sourceType) {
    assert.equal(payload.data.sources?.[0]?.type, expectation.sourceType,
      "Grounded answers must expose their source type.");
  } else {
    assert.deepEqual(payload.data.sources, [],
      "Unverified answers and handoff notices must not claim knowledge sources.");
  }

  return payload.data;
}

async function authenticateAdmin(page) {
  await page.goto(BASE_URL + "/login", { waitUntil: "networkidle" });

  const csrfProbe = await page.evaluate(async () => {
    const response = await fetch("/api/auth/csrf-cookie", {
      credentials: "include",
      headers: { Accept: "application/json" },
    });
    const xsrfCookie = document.cookie
      .split("; ")
      .find((cookie) => cookie.startsWith("XSRF-TOKEN="));
    return { status: response.status, xsrfCookie: Boolean(xsrfCookie) };
  });

  assert.ok([200, 204].includes(csrfProbe.status), "CSRF endpoint must respond successfully.");
  assert.equal(csrfProbe.xsrfCookie, true, "CSRF response must store the XSRF cookie.");

  await page.locator('input[name="email"]').fill(ADMIN_EMAIL);
  await page.locator('input[name="password"]').fill(ADMIN_PASSWORD);

  const loginResponsePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === "/api/auth/login"
      && response.request().method() === "POST",
  { timeout: 15000 });

  await page.locator('button[type="submit"]').click();
  const loginResponse = await loginResponsePromise;
  const loginBody = await loginResponse.text();
  assert.equal(loginResponse.status(), 200, "Admin login failed: " + loginBody);

  const dashboardPath = "/admin/centers/" + encodeURIComponent(CENTER_SLUG) + "/dashboard";
  await page.waitForURL((url) => url.pathname === dashboardPath, { timeout: 15000 });
}

async function main() {
  let browser;
  try {
    await waitForService("Next.js frontend", BASE_URL + "/");
    await waitForService("Laravel API", API_URL + "/api/auth/csrf-cookie");
    await waitForService("Gemini failure stub", GEMINI_STUB_URL + "/health");

    assert.equal(await geminiRequestCount(), 0, "The provider stub must start without prior requests.");

    browser = await chromium.launch({ headless: true });
    const context = await browser.newContext({
      viewport: { width: 1440, height: 1000 },
      locale: "en-US",
      timezoneId: "Africa/Casablanca",
    });

    const visitorPage = await context.newPage();
    visitorPage.on("pageerror", (error) => browserErrors.push("pageerror: " + error.message));
    visitorPage.on("console", (message) => {
      if (message.type() === "error") browserErrors.push("console: " + message.text());
    });

    await openAssistant(visitorPage);

    console.log("Scenario 1/6: Arabic FAQ through the public chat widget.");
    const arabic = await sendQuestion(visitorPage, "ما هي الوثائق المطلوبة للتسجيل؟", {
      locale: "ar",
      status: "answered_from_faq",
      answer: "يرجى تقديم وثيقة الهوية وآخر شهادة دراسية إلى فريق المركز.",
      sourceType: "faq",
    });
    const arabicPanel = visitorPage.locator('section[aria-label="مساعد المركز"]');
    await arabicPanel.waitFor({ state: "visible" });
    assert.equal(await arabicPanel.getAttribute("dir"), "rtl", "Arabic conversation must render right-to-left.");
    const conversationId = arabic.conversation_id;

    console.log("Scenario 2/6: French FAQ in the same conversation.");
    await sendQuestion(visitorPage, "Quels documents sont nécessaires pour l’inscription ?", {
      locale: "fr",
      status: "answered_from_faq",
      answer: "Veuillez fournir une pièce d’identité et le dernier certificat scolaire à l’équipe du centre.",
      sourceType: "faq",
    }, conversationId);
    await visitorPage.locator('section[aria-label="Assistant du centre"]').waitFor({ state: "visible" });

    console.log("Scenario 3/6: English FAQ in the same conversation.");
    await sendQuestion(visitorPage, "What documents are required for registration?", {
      locale: "en",
      status: "answered_from_faq",
      answer: "Please provide your identity document and latest school certificate to the center team.",
      sourceType: "faq",
    }, conversationId);
    await visitorPage.locator('section[aria-label="Center assistant"]').waitFor({ state: "visible" });

    assert.equal(await geminiRequestCount(), 3,
      "Every FAQ-backed question must exercise the real Gemini HTTP client against the outage stub.");

    console.log("Scenario 4/6: Unknown question must abstain without calling AI.");
    await sendQuestion(visitorPage, "Can you guarantee me a job after this course?", {
      locale: "en",
      status: "no_verified_match",
      answer: "I do not have verified information to answer this question. Please contact the center directly. Phone: +212600000123 · Email: assistant-e2e@example.test",
    }, conversationId);
    assert.equal(await geminiRequestCount(), 3,
      "Questions without verified context must not call the AI provider.");

    console.log("Scenario 5/6: Arabic handoff and follow-up must pause the bot.");
    const handoffAnswer = "تم تحويل هذه المحادثة إلى قائمة المتابعة البشرية لدى المركز. للتواصل مباشرة مع فريق المركز:\nالهاتف: +212600000123\nالبريد الإلكتروني: assistant-e2e@example.test";
    const handoff = await sendQuestion(visitorPage, "أريد التحدث مع موظف", {
      locale: "ar",
      status: "human_handoff",
      answer: handoffAnswer,
    }, conversationId);
    assert.equal(handoff.sources.length, 0);
    assert.equal(await geminiRequestCount(), 3, "A handoff request must not call the AI provider.");

    await sendQuestion(visitorPage, "هل يمكنني معرفة مواعيد الدروس؟", {
      locale: "ar",
      status: "human_handoff",
      answer: handoffAnswer,
    }, conversationId);
    assert.equal(await geminiRequestCount(), 3,
      "The AI must remain paused while the conversation is assigned to human follow-up.");

    await visitorPage.screenshot({
      path: path.join(ARTIFACTS_DIR, "assistant-e2e-handoff-visitor.png"),
      fullPage: false,
    });

    console.log("Scenario 6/6: Staff inbox review and explicit bot resume.");
    const staffPage = await context.newPage();
    staffPage.on("pageerror", (error) => {
      browserErrors.push("staff pageerror: " + error.message);
      console.log("STAFF_PAGEERROR " + (error.stack || error.message));
    });
    staffPage.on("console", (message) => {
      if (message.type() === "error") {
        browserErrors.push("staff console: " + message.text());
        console.log("STAFF_CONSOLE_ERROR " + message.text());
      }
    });
    staffPage.on("requestfailed", (request) => {
      console.log("STAFF_REQUEST_FAILED " + request.method() + " " + request.url() + " :: " + (request.failure()?.errorText || "unknown"));
    });
    staffPage.on("response", (response) => {
      if (response.status() >= 400) {
        console.log("STAFF_HTTP_ERROR " + response.status() + " " + response.url());
      }
    });

    await authenticateAdmin(staffPage);
    const assistantAdminUrl = BASE_URL + "/admin/centers/" + encodeURIComponent(CENTER_SLUG) + "/assistant";
    const adminResponse = await staffPage.goto(assistantAdminUrl, { waitUntil: "networkidle" });
    assert.equal(adminResponse?.status(), 200, "Assistant administration page must load.");

    const staffEvidence = await staffPage.evaluate(async (slug) => {
      const authResponse = await fetch("/api/auth/me", {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      const authBody = await authResponse.json().catch(() => null);
      const center = authBody?.user?.centers?.find((item) => item.slug === slug);
      const inboxResponse = await fetch(
        "/api/centers/" + encodeURIComponent(slug) + "/admin/assistant/conversations?status=human_handoff",
        { credentials: "include", headers: { Accept: "application/json" } },
      );
      const inboxBody = await inboxResponse.json().catch(() => null);
      return {
        authStatus: authResponse.status,
        centerRoles: center?.roles?.map((role) => role.key) ?? [],
        inboxStatus: inboxResponse.status,
        inboxTotal: inboxBody?.meta?.total ?? null,
        visibleCenter: Boolean(center),
      };
    }, CENTER_SLUG);
    console.log("Staff page diagnostic: " + JSON.stringify(staffEvidence));
    console.log("Staff page text: " + (await staffPage.locator("body").innerText()).slice(0, 1800));
    await staffPage.screenshot({
      path: path.join(ARTIFACTS_DIR, "assistant-e2e-staff-page-diagnostic.png"),
      fullPage: false,
    });

    await staffPage.getByRole("heading", { name: "Human handoff inbox", exact: true })
      .waitFor({ state: "visible", timeout: 15000 });

    const inboxRow = staffPage.getByRole("button").filter({ hasText: "Website visitor" }).first();
    await inboxRow.waitFor({ state: "visible", timeout: 15000 });
    await inboxRow.click();

    await staffPage.getByText("website · ar · human handoff", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });
    await staffPage.getByText("أريد التحدث مع موظف", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });
    await staffPage.getByText("هل يمكنني معرفة مواعيد الدروس؟", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });

    await staffPage.screenshot({
      path: path.join(ARTIFACTS_DIR, "assistant-e2e-staff-inbox.png"),
      fullPage: false,
    });

    await staffPage.getByRole("button", { name: "Resume bot", exact: true }).click();
    await staffPage.getByRole("status")
      .filter({ hasText: "Conversation returned to automatic assistant handling." })
      .waitFor({ state: "visible", timeout: 10000 });
    await staffPage.getByText("No conversations currently need human intervention.", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });

    await sendQuestion(visitorPage, "What documents are required for registration?", {
      locale: "en",
      status: "answered_from_faq",
      answer: "Please provide your identity document and latest school certificate to the center team.",
      sourceType: "faq",
    }, conversationId);

    assert.equal(await geminiRequestCount(), 4,
      "After a staff-authorized resume, a new FAQ-backed question must call the provider again.");
    assert.deepEqual(browserErrors, [], "The tested browser flows must not produce runtime or console errors.");

    await visitorPage.screenshot({
      path: path.join(ARTIFACTS_DIR, "assistant-e2e-resumed-visitor.png"),
      fullPage: false,
    });

    console.log("PUBLIC ASSISTANT END-TO-END ACCEPTANCE PASSED.");
    console.log("Verified Arabic, French and English; provider HTTP failure fallback; no-knowledge abstention; handoff; staff inbox; bot resume.");
    console.log("Gemini stub requests: " + await geminiRequestCount() + " (all returned 503 by design).");
  } finally {
    if (browser) await browser.close();
  }
}

mkdirSync(ARTIFACTS_DIR, { recursive: true });
main().catch((error) => {
  console.error(error?.stack || error);
  process.exitCode = 1;
});
