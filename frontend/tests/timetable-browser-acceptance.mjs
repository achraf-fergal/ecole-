import { chromium } from "playwright";
import assert from "node:assert/strict";
import { mkdirSync } from "node:fs";
import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, "../..");
const FIXTURE_PHP = path.join(REPO_ROOT, "backend/tests/fixtures/E2EFixtureManager.php");
const BASE_URL = process.env.BASE_URL || "http://127.0.0.1:3000";
const API_URL = process.env.API_URL || "http://127.0.0.1:8000";
const ARTIFACTS_DIR = path.join(__dirname, "../artifacts");

function parseFixtureOutput(stdout, operation) {
  const lines = stdout.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  for (let index = lines.length - 1; index >= 0; index -= 1) {
    const firstObject = lines[index].indexOf("{");
    if (firstObject < 0) continue;
    try {
      const result = JSON.parse(lines[index].slice(firstObject));
      if (result && typeof result === "object" && !Array.isArray(result)) return result;
    } catch {
      // Laravel bootstrap output may precede the JSON fixture result.
    }
  }
  throw new Error(operation + " did not return a JSON object: " + stdout.slice(0, 1200));
}

function setupFixture() {
  const stdout = execFileSync("php", [FIXTURE_PHP, "setup-draft"], {
    cwd: REPO_ROOT,
    encoding: "utf8",
    timeout: 30000,
  });
  const fixture = parseFixtureOutput(stdout, "E2E fixture setup");
  assert.ok(fixture.centerId && fixture.centerSlug && fixture.courseSlug && fixture.cohortId);
  assert.equal(fixture.cohortStatus, "draft", "Timetable editor acceptance uses a draft cohort to preserve published-version immutability.");
  console.log("Created isolated center fixture " + fixture.centerSlug + " with a draft cohort.");
  return fixture;
}

function teardownFixture(centerId) {
  if (!centerId) return;
  const stdout = execFileSync("php", [FIXTURE_PHP, "teardown", String(centerId)], {
    cwd: REPO_ROOT,
    encoding: "utf8",
    timeout: 30000,
  });
  const result = parseFixtureOutput(stdout, "E2E fixture teardown");
  assert.equal(result.status, "cleaned");
  assert.equal(Number(result.centerId), Number(centerId));
  console.log("Removed isolated center fixture " + centerId + ".");
}

async function waitForService(name, url) {
  let lastError;
  for (let attempt = 0; attempt < 60; attempt += 1) {
    try {
      const response = await fetch(url, { signal: AbortSignal.timeout(5000) });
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

async function authenticateAdmin(page, fixture) {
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

  await page.locator('input[name="email"]').fill(fixture.adminEmail);
  await page.locator('input[name="password"]').fill(fixture.adminPassword);
  const loginResponsePromise = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.pathname === "/api/auth/login" && response.request().method() === "POST";
  }, { timeout: 15000 });
  await page.locator('button[type="submit"]').click();
  const loginResponse = await loginResponsePromise;
  const responseBody = await loginResponse.text();
  assert.equal(loginResponse.status(), 200, "Admin login failed: " + responseBody);

  const dashboardPath = "/admin/centers/" + encodeURIComponent(fixture.centerSlug) + "/dashboard";
  await page.waitForURL((url) => url.pathname === dashboardPath, { timeout: 15000 });
}

async function main() {
  let fixture = null;
  let browser = null;
  let primaryError = null;
  const pageErrors = [];
  const consoleErrors = [];

  try {
    await waitForService("Next.js frontend", BASE_URL + "/login");
    await waitForService("Laravel CSRF endpoint", API_URL + "/api/auth/csrf-cookie");

    fixture = setupFixture();
    browser = await chromium.launch({ headless: true });
    const context = await browser.newContext({
      viewport: { width: 1440, height: 1000 },
      locale: "en-US",
      timezoneId: "Africa/Casablanca",
    });
    const page = await context.newPage();
    page.on("pageerror", (error) => pageErrors.push(error.message));
    page.on("console", (message) => {
      if (message.type() !== "error") return;
      const messageText = message.text();
      // The 422 response below is an intentional API failure fixture, not an unexpected browser error.
      if (messageText.includes("status of 422 (Unprocessable Entity)")) return;
      consoleErrors.push(messageText);
    });

    await authenticateAdmin(page, fixture);

    const manageUrl = new URL("/admin/timetable/manage", BASE_URL);
    manageUrl.searchParams.set("center", fixture.centerSlug);
    manageUrl.searchParams.set("course", fixture.courseSlug);
    const manageResponse = await page.goto(manageUrl.toString(), { waitUntil: "networkidle" });
    assert.equal(manageResponse && manageResponse.status(), 200, "Timetable management page must load.");

    await page.getByRole("heading", { name: "Create or edit class schedules", exact: true })
      .waitFor({ state: "visible", timeout: 15000 });
    const availabilityPanel = page.locator('section[aria-labelledby="center-opening-hours-title"]');
    await availabilityPanel.getByRole("heading", { name: "Center opening hours", exact: true })
      .waitFor({ state: "visible", timeout: 15000 });
    await availabilityPanel.getByRole("button", { name: "Edit opening hours", exact: true }).click();

    const mondayHours = availabilityPanel.getByRole("heading", { name: "Monday", exact: true })
      .locator("xpath=ancestor::section[1]");
    let availabilityPutCount = 0;
    page.on("request", (request) => {
      if (request.method() === "PUT"
        && new URL(request.url()).pathname.endsWith("/admin/timetable/availability")) {
        availabilityPutCount += 1;
      }
    });

    await mondayHours.getByRole("button", { name: /Add period/ }).click();
    const mondayStart1 = mondayHours.getByLabel("Monday From 1");
    const mondayEnd1 = mondayHours.getByLabel("Monday To 1");
    await mondayStart1.fill("13:00");
    await mondayEnd1.fill("12:00");
    await availabilityPanel.getByRole("button", { name: "Save opening hours", exact: true }).click();
    await availabilityPanel.getByRole("alert")
      .filter({ hasText: "Each period must end after it starts." })
      .waitFor({ state: "visible" });
    assert.equal(availabilityPutCount, 0, "Invalid center hours must be rejected before an API write.");

    await mondayStart1.fill("09:00");
    await mondayEnd1.fill("12:00");
    await mondayHours.getByRole("button", { name: /Add period/ }).click();
    await mondayHours.getByLabel("Monday From 2").fill("14:00");
    await mondayHours.getByLabel("Monday To 2").fill("17:00");

    const availabilityPath = "/api/centers/" + encodeURIComponent(fixture.centerSlug) + "/admin/timetable/availability";
    const availabilitySavePromise = page.waitForResponse((response) =>
      new URL(response.url()).pathname === availabilityPath
        && response.request().method() === "PUT",
    { timeout: 15000 });
    await availabilityPanel.getByRole("button", { name: "Save opening hours", exact: true }).click();
    const availabilitySave = await availabilitySavePromise;
    const availabilityBody = await availabilitySave.json();
    assert.equal(availabilitySave.status(), 200, "Saving center hours failed: " + JSON.stringify(availabilityBody));
    const savedAvailability = availabilityBody.data || availabilityBody;
    assert.equal(savedAvailability.revision, 1);
    assert.deepEqual(savedAvailability.days["1"], [
      { start: "09:00", end: "12:00" },
      { start: "14:00", end: "17:00" },
    ]);

    await page.reload({ waitUntil: "networkidle" });
    const reloadedHours = page.locator('section[aria-labelledby="center-opening-hours-title"]');
    await reloadedHours.getByRole("button", { name: "Edit opening hours", exact: true }).click();
    await reloadedHours.getByLabel("Monday From 1").waitFor({ state: "visible" });
    assert.equal(await reloadedHours.getByLabel("Monday From 1").inputValue(), "09:00");
    assert.equal(await reloadedHours.getByLabel("Monday To 1").inputValue(), "12:00");
    assert.equal(await reloadedHours.getByLabel("Monday From 2").inputValue(), "14:00");
    assert.equal(await reloadedHours.getByLabel("Monday To 2").inputValue(), "17:00");
    console.log("PASS: center opening hours validate, save, and survive a browser reload.");

    const cohortName = "Cohort " + fixture.uniq;
    await page.getByText(cohortName, { exact: true }).waitFor({ state: "visible", timeout: 15000 });
    await page.getByRole("button", { name: "Edit schedule", exact: true }).click();
    const weeklyPlan = page.locator('section[aria-labelledby="cohort-weekly-schedule-title"]');
    await weeklyPlan.getByRole("heading", { name: "Weekly lesson plan", exact: true })
      .waitFor({ state: "visible", timeout: 10000 });

    const weeklyCalendar = weeklyPlan.getByRole("region", { name: "Weekly calendar", exact: true });
    await weeklyCalendar.waitFor({ state: "visible", timeout: 5000 });

    const currentWeekRange = await weeklyCalendar.getByTestId("cohort-week-range").innerText();
    await weeklyCalendar.getByRole("button", { name: "Previous week", exact: true }).click();
    await weeklyCalendar.getByText("No published timetable exists for this group in the selected week.", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });
    const previousWeekRange = await weeklyCalendar.getByTestId("cohort-week-range").innerText();
    assert.notEqual(previousWeekRange, currentWeekRange, "Previous week navigation must change the displayed date range.");
    await weeklyCalendar.getByRole("button", { name: "This week", exact: true }).click();
    assert.equal(await weeklyCalendar.getByTestId("cohort-week-range").innerText(), currentWeekRange,
      "This week should return the calendar to the center's current week.");

    assert.equal(await weeklyPlan.getByRole("tab").count(), 7, "The weekly editor must expose all seven days.");
    await page.getByRole("heading", { name: "Edit class group details", exact: true }).waitFor({ state: "detached" });
    const mondayTab = weeklyPlan.getByRole("tab", { name: /Monday/ });
    await mondayTab.focus();
    await mondayTab.press("ArrowRight");
    assert.equal(await weeklyPlan.getByRole("tab", { name: /Tuesday/ }).getAttribute("aria-selected"), "true",
      "ArrowRight should move keyboard selection to the next weekday.");
    await weeklyPlan.getByRole("tab", { name: /Tuesday/ }).press("ArrowLeft");
    assert.equal(await mondayTab.getAttribute("aria-selected"), "true",
      "ArrowLeft should move keyboard selection back to Monday.");
    await mondayTab.click();
    const mondayLessons = weeklyPlan.getByRole("tabpanel");
    let schedulePutCount = 0;
    page.on("request", (request) => {
      const url = new URL(request.url());
      if (request.method() === "PUT"
        && url.pathname.endsWith("/admin/cohorts/" + fixture.cohortId + "/schedules")) {
        schedulePutCount += 1;
      }
    });

    await weeklyPlan.getByRole("button", { name: /Add lesson/ }).click();
    await weeklyPlan.getByRole("button", { name: /Add lesson/ }).click();
    const starts = mondayLessons.getByLabel("Start");
    const ends = mondayLessons.getByLabel("End");
    const rooms = mondayLessons.getByLabel("Room");
    assert.equal(await starts.count(), 2, "Monday should contain two editable lessons.");

    await starts.nth(0).fill("09:00");
    await ends.nth(0).fill("10:00");
    await rooms.nth(0).fill("Room 101");
    await starts.nth(1).fill("09:30");
    await ends.nth(1).fill("10:30");
    await rooms.nth(1).fill("Room 102");
    await weeklyPlan.getByRole("button", { name: "Save draft schedule", exact: true }).click();
    await weeklyPlan.getByRole("alert")
      .filter({ hasText: "Lessons in the same group cannot overlap." })
      .waitFor({ state: "visible" });
    assert.equal(schedulePutCount, 0, "Overlapping lessons in one cohort must be blocked before an API write.");

    await starts.nth(1).fill("14:00");
    await ends.nth(1).fill("15:00");

    const liveCalendarEvents = weeklyCalendar.getByTestId("cohort-calendar-event");
    await liveCalendarEvents.filter({ hasText: "09:00–10:00" }).first().waitFor({ state: "visible" });
    await liveCalendarEvents.filter({ hasText: "14:00–15:00" }).first().waitFor({ state: "visible" });
    await starts.nth(0).fill("09:15");
    await liveCalendarEvents.filter({ hasText: "09:15–10:00" }).first().waitFor({ state: "visible" });
    await starts.nth(0).fill("09:00");

    const mondayPreview = await mondayTab.innerText();
    assert.match(mondayPreview, /09:00–10:00/, "The weekly overview should preview the first Monday lesson.");
    assert.match(mondayPreview, /14:00–15:00/, "The weekly overview should preview the second Monday lesson.");

    mkdirSync(ARTIFACTS_DIR, { recursive: true });
    await page.addStyleTag({ content: "nextjs-portal { display: none !important; }" });
    await weeklyPlan.locator("div.min-h-0.flex-1.overflow-y-auto").evaluate((element) => {
      element.scrollTop = 0;
    });
    await page.screenshot({
      path: path.join(ARTIFACTS_DIR, "timetable-editor-desktop.png"),
      fullPage: false,
    });
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileWidth = await page.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      content: document.documentElement.scrollWidth,
      overflowingElements: Array.from(document.querySelectorAll("body *"))
        .map((element) => {
          const rect = element.getBoundingClientRect();
          const style = getComputedStyle(element);
          return {
            tag: element.tagName,
            id: element.id,
            className: typeof element.className === "string" ? element.className : "",
            left: Math.round(rect.left),
            right: Math.round(rect.right),
            width: Math.round(rect.width),
            scrollWidth: element.scrollWidth,
            clientWidth: element.clientWidth,
            overflowX: style.overflowX,
            display: style.display,
          };
        })
        .filter((element) => element.display !== "none" && element.width > 0
          && (element.left < -1 || element.right > document.documentElement.clientWidth + 1))
        .slice(0, 20),
    }));
    console.log("Mobile overflow diagnostics: " + JSON.stringify(mobileWidth));
    await page.screenshot({
      path: path.join(ARTIFACTS_DIR, "timetable-editor-mobile.png"),
      fullPage: false,
    });
    assert.ok(mobileWidth.content <= mobileWidth.viewport,
      "The timetable editor must not create horizontal page overflow on mobile: " + JSON.stringify(mobileWidth));
    await page.setViewportSize({ width: 1440, height: 1000 });
    console.log("Captured desktop and mobile timetable editor screenshots.");

    const schedulesPath = "/api/centers/" + encodeURIComponent(fixture.centerSlug)
      + "/admin/cohorts/" + fixture.cohortId + "/schedules";
    const scheduleSavePromise = page.waitForResponse((response) =>
      new URL(response.url()).pathname === schedulesPath
        && response.request().method() === "PUT",
    { timeout: 15000 });
    await weeklyPlan.getByRole("button", { name: "Save draft schedule", exact: true }).click();
    const scheduleSave = await scheduleSavePromise;
    const scheduleBody = await scheduleSave.text();
    assert.equal(scheduleSave.status(), 200, "Saving weekly lessons failed: " + scheduleBody);

    await page.reload({ waitUntil: "networkidle" });
    const cohortRow = page.getByText(cohortName, { exact: true }).locator("xpath=ancestor::li[1]");
    await cohortRow.waitFor({ state: "visible", timeout: 15000 });

    await cohortRow.getByRole("button", { name: "Edit details", exact: true }).click();
    await page.getByRole("heading", { name: "Edit class group details", exact: true }).waitFor({ state: "visible" });
    assert.equal(await page.locator('section[aria-labelledby="cohort-weekly-schedule-title"]').count(), 0,
      "Editing group metadata must not also open the timetable drawer.");
    await page.getByRole("button", { name: "Close", exact: true }).click();

    const cohortSummary = await cohortRow.innerText();
    assert.match(cohortSummary, /Mon 09:00.10:00/, "Draft schedule summary must be present after reload.");
    assert.match(cohortSummary, /Mon 14:00.15:00/, "Second draft slot must be present after reload.");
    assert.ok(cohortSummary.includes("Room 101") && cohortSummary.includes("Room 102"));

    await cohortRow.getByRole("button", { name: "Edit schedule", exact: true }).click();
    const reopenedPlan = page.locator('section[aria-labelledby="cohort-weekly-schedule-title"]');
    await reopenedPlan.getByRole("tab", { name: /Monday/ }).click();
    const reopenedStartInputs = reopenedPlan.getByTestId("cohort-lesson-start-time");
    const reopenedEndInputs = reopenedPlan.getByTestId("cohort-lesson-end-time");
    await reopenedStartInputs.first().waitFor({ state: "visible" });
    const reopenedRoomInputs = reopenedPlan.getByTestId("cohort-lesson-room");
    assert.equal(await reopenedStartInputs.nth(0).inputValue(), "09:00");
    assert.equal(await reopenedEndInputs.nth(0).inputValue(), "10:00");
    assert.equal(await reopenedRoomInputs.nth(0).inputValue(), "Room 101");
    assert.equal(await reopenedStartInputs.nth(1).inputValue(), "14:00");
    assert.equal(await reopenedEndInputs.nth(1).inputValue(), "15:00");
    assert.equal(await reopenedRoomInputs.nth(1).inputValue(), "Room 102");

    await reopenedStartInputs.first().fill("09:15");
    await page.route("**" + schedulesPath, async (route) => {
      if (route.request().method() === "PUT") {
        await route.fulfill({
          status: 422,
          contentType: "application/json",
          body: JSON.stringify({ message: "The updated schedule conflicts with another group." }),
        });
        return;
      }
      await route.continue();
    });
    const failedSavePromise = page.waitForResponse((response) =>
      new URL(response.url()).pathname === schedulesPath
        && response.request().method() === "PUT",
    { timeout: 15000 });
    await reopenedPlan.getByRole("button", { name: "Save draft schedule", exact: true }).click();
    const failedSave = await failedSavePromise;
    assert.equal(failedSave.status(), 422);
    await reopenedPlan.getByRole("alert")
      .filter({ hasText: "The updated schedule conflicts with another group." })
      .waitFor({ state: "visible" });
    await page.unroute("**" + schedulesPath);
    await reopenedPlan.getByLabel("Start").first().fill("09:00");
    await reopenedPlan.getByLabel("Start").first().fill("09:15");
    await reopenedPlan.getByText("Close editor", { exact: true }).click();
    await reopenedPlan.getByRole("heading", { name: "Close without saving?", exact: true }).waitFor({ state: "visible" });
    await reopenedPlan.getByRole("button", { name: "Stay here", exact: true }).click();
    assert.equal(await reopenedPlan.getByLabel("Start").first().inputValue(), "09:15",
      "Choosing to stay must preserve the unsaved input.");
    await reopenedPlan.getByTestId("cohort-lesson-start-time").first().fill("09:00");
    await reopenedPlan.getByText("Close editor", { exact: true }).click();
    await reopenedPlan.waitFor({ state: "detached" });

    console.log("PASS: weekly lessons reject overlaps, save through the API, persist after reload, and warn before discarding edits.");

    assert.deepEqual(pageErrors, [], "Unexpected page errors: " + JSON.stringify(pageErrors));
    assert.deepEqual(consoleErrors, [], "Unexpected console errors: " + JSON.stringify(consoleErrors));
    await context.close();
  } catch (error) {
    primaryError = error;
  } finally {
    if (browser) {
      try {
        await browser.close();
      } catch (closeError) {
        primaryError = primaryError
          ? new AggregateError([primaryError, closeError], "Browser test and cleanup both failed.")
          : closeError;
      }
    }
    if (fixture) {
      try {
        teardownFixture(fixture.centerId);
      } catch (cleanupError) {
        primaryError = primaryError
          ? new AggregateError([primaryError, cleanupError], "Browser test and fixture cleanup both failed.")
          : cleanupError;
      }
    }
  }

  if (primaryError) throw primaryError;
  console.log("ALL TIMETABLE PLAYWRIGHT ACCEPTANCE CHECKS PASSED.");
}

main().catch((error) => {
  console.error("Timetable Playwright acceptance failed:", error);
  process.exitCode = 1;
});
