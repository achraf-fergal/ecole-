import { chromium } from "playwright";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { expectedTasksBySkill, expectedResponseTypesByTask } from "./placement-taxonomy-matrix.mjs";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const FIXTURE = path.join(ROOT, "backend/tests/fixtures/E2EFixtureManager.php");
const BASE_URL = process.env.BASE_URL || "http://127.0.0.1:3000";
const CENTER_PATH = slug => `/api/centers/${encodeURIComponent(slug)}`;

function fixtureCommand(operation, centerId) {
  const args = operation === "setup" ? [FIXTURE, "setup"] : [FIXTURE, "teardown", String(Number(centerId))];
  const output = execFileSync("php", args, { cwd: ROOT, encoding: "utf8" });
  const lines = output.trim().split(/\r?\n/);
  for (let index = lines.length - 1; index >= 0; index -= 1) {
    try { return JSON.parse(lines[index]); } catch { /* Ignore framework log lines. */ }
  }
  throw new Error(`Could not parse fixture ${operation} output:\n${output}`);
}

async function login(page, email, password) {
  await page.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });
  const csrf = await page.evaluate(async () => {
    const response = await fetch("/api/auth/csrf-cookie", {
      credentials: "include",
      headers: { Accept: "application/json" },
    });
    return {
      status: response.status,
      cookie: document.cookie.split("; ").find(item => item.startsWith("XSRF-TOKEN=")) ?? null,
    };
  });
  assert.ok([200, 204].includes(csrf.status), "CSRF cookie endpoint is available.");
  assert.ok(csrf.cookie, "Browser received the XSRF cookie.");
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  const responsePromise = page.waitForResponse(response =>
    new URL(response.url()).pathname === "/api/auth/login" && response.request().method() === "POST",
  );
  await page.locator('button[type="submit"]').click();
  const response = await responsePromise;
  assert.equal(response.status(), 200, `Login succeeded for ${email}.`);
  await page.waitForURL(url => !url.pathname.includes("/login"), { timeout: 10000 });
}

async function api(page, url, method = "GET", body = undefined) {
  return page.evaluate(async ({ url, method, body }) => {
    const cookie = document.cookie.split("; ").find(item => item.startsWith("XSRF-TOKEN="));
    const headers = { Accept: "application/json" };
    if (cookie && method !== "GET") {
      headers["X-XSRF-TOKEN"] = decodeURIComponent(cookie.slice("XSRF-TOKEN=".length));
    }
    if (body !== undefined) headers["Content-Type"] = "application/json";
    const response = await fetch(url, {
      method,
      credentials: "include",
      headers,
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    const text = await response.text();
    let json = {};
    try { json = text ? JSON.parse(text) : {}; } catch { json = { raw: text }; }
    return { status: response.status, body: json };
  }, { url, method, body });
}

async function reviewExactRevision(page, title, reviewerName) {
  const itemButton = page.getByRole("button").filter({ hasText: title });
  await itemButton.waitFor({ state: "visible" });
  await itemButton.click();
  await page.getByRole("heading", { name: "Review this exact revision" }).waitFor({ state: "visible" });

  const checks = [
    "Content accuracy",
    "CEFR alignment",
    "Task validity",
    "Answer key",
    "Distractors",
    "Language quality",
    "Fairness and accessibility",
    "Source rights and licensing",
  ];
  for (const check of checks) {
    await page.getByLabel(check).selectOption("satisfied");
  }
  await page.getByLabel("Decision").selectOption("approve");
  await page.getByLabel("Review note").fill(
    `${reviewerName}: reviewed the exact immutable revision, prompt, key, distractors, working CEFR rationale, accessibility and E2E content provenance.`,
  );
  const responsePromise = page.waitForResponse(response => {
    const pathname = new URL(response.url()).pathname;
    return pathname.includes("/admin/placement-item-bank/")
      && pathname.endsWith("/reviews")
      && response.request().method() === "POST";
  }, { timeout: 15000 });
  await page.getByRole("button", { name: "Record review", exact: true }).click();
  const response = await responsePromise;
  assert.equal(response.status(), 201, `${reviewerName} records an independent review: ${await response.text()}`);
  await page.getByText("Review recorded in the append-only history.", { exact: true }).waitFor();
}

function createSyntheticWavBuffer() {
  const sampleRate = 8000;
  const sampleCount = 1600;
  const samples = Buffer.alloc(sampleCount * 2);
  for (let index = 0; index < sampleCount; index += 1) {
    const value = Math.round(Math.sin(2 * Math.PI * 440 * index / sampleRate) * 10000);
    samples.writeInt16LE(value, index * 2);
  }
  const header = Buffer.alloc(44);
  header.write("RIFF", 0, "ascii");
  header.writeUInt32LE(36 + samples.length, 4);
  header.write("WAVE", 8, "ascii");
  header.write("fmt ", 12, "ascii");
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * 2, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write("data", 36, "ascii");
  header.writeUInt32LE(samples.length, 40);
  return Buffer.concat([header, samples]);
}

async function assertNoHorizontalOverflow(page, label) {
  const diagnostics = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    document: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
    overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
  }));
  assert.equal(diagnostics.viewport, 390, `${label} uses the intended 390px viewport.`);
  assert.equal(diagnostics.overflow, false, `${label} has no horizontal overflow: ${JSON.stringify(diagnostics)}`);
}

async function main() {
  let fixture;
  let browser;
  let primaryError = null;
  const title = "E2E Item Bank A1 Grammar — possessive determiner";
  try {
    fixture = fixtureCommand("setup");
    browser = await chromium.launch({ headless: true });

    const adminContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const admin = await adminContext.newPage();
    await login(admin, fixture.adminEmail, fixture.adminPassword);
    const center = CENTER_PATH(fixture.centerSlug);
    const itemBankUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-item-bank`;

    const levelResponse = await api(admin, `${center}/admin/placement-tests/level-templates`);
    assert.equal(levelResponse.status, 200, "Admin can load active CEFR templates.");
    const levels = levelResponse.body.data ?? levelResponse.body;
    const a1 = levels.find(level => level.code === "A1");
    const b1 = levels.find(level => level.code === "B1");
    assert.ok(a1?.id && b1?.id, "A1 and B1 templates exist in the isolated database.");

    const bankResponse = await admin.goto(itemBankUrl, { waitUntil: "networkidle" });
    assert.equal(bankResponse.status(), 200, "Placement Item Bank workspace loads.");
    await admin.getByRole("heading", { name: "Placement item bank", level: 1 }).waitFor();
    await admin.getByRole("button", { name: "New bank item", exact: true }).click();
    const authorForm = admin.locator("form");
    assert.equal(await authorForm.getByLabel("Source title").inputValue(), "", "Source title must not claim an unverified default source.");
    assert.equal(await authorForm.getByLabel("Attribution").inputValue(), "", "Attribution must be supplied rather than assumed to belong to the centre.");
    assert.equal(await authorForm.getByLabel("Content license / usage rights").inputValue(), "", "Usage rights must be explicitly documented by the author.");
    const sourceUrlField = authorForm.getByLabel("Source URL (HTTPS)");
    assert.equal(await sourceUrlField.getAttribute("pattern"), "https://.+", "The browser enforces the API's HTTPS-only source URL contract.");
    assert.equal(await sourceUrlField.evaluate(input => input.required), false, "A source URL is optional when the source title and rights record are complete.");
    await sourceUrlField.fill("http://example.test/source");
    assert.equal(await sourceUrlField.evaluate(input => input.checkValidity()), false, "HTTP source URLs are rejected before form submission.");
    await sourceUrlField.fill("");

    await admin.setViewportSize({ width: 1440, height: 1000 });
    const bankDesktopLayout = await admin.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(bankDesktopLayout.document <= bankDesktopLayout.viewport + 1, `Item Bank desktop layout has no horizontal overflow: ${JSON.stringify(bankDesktopLayout)}`);
    await admin.screenshot({ path: "playwright-placement-item-bank-authoring-desktop.png", fullPage: true });

    await admin.setViewportSize({ width: 390, height: 844 });
    const bankMobileLayout = await admin.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(bankMobileLayout.document <= bankMobileLayout.viewport + 1, `Item Bank mobile layout has no horizontal overflow: ${JSON.stringify(bankMobileLayout)}`);
    await admin.screenshot({ path: "playwright-placement-item-bank-authoring-mobile.png", fullPage: true });
    await admin.setViewportSize({ width: 1440, height: 1000 });

    await authorForm.getByLabel("Item title").fill(title);
    await authorForm.getByLabel("Language").selectOption(String(fixture.languageId));
    const bankSkill = authorForm.getByLabel("Skill");
    const bankTask = authorForm.getByLabel("Task type");
    const responseFormatSelect = authorForm.getByLabel("Response format");
    const taskChangeDialogs = [];
    const acceptTaskChangeDialog = async dialog => {
      taskChangeDialogs.push(dialog.message());
      await dialog.accept();
    };
    admin.on("dialog", acceptTaskChangeDialog);
    try {
      let expectedResponseType = "single_choice";
      for (const skill of Object.keys(expectedTasksBySkill)) {
        const expectedSkillTasks = expectedTasksBySkill[skill];
        const defaultTask = skill === "reading"
          ? "extended_reading"
          : skill === "listening"
            ? "short_listening"
            : "selected_response";
        const defaultFormats = expectedResponseTypesByTask[defaultTask];
        // The editor's Skill onChange handler always chooses the first
        // response format supported by that skill's default task.
        const responseTypeAfterSkill = defaultFormats[0];
        const dialogsBeforeSkill = taskChangeDialogs.length;
        await bankSkill.selectOption(skill);
        await admin.waitForFunction(
          ({ expectedSkill, expectedTask, expectedFormats, expectedType }) => {
            const editorForm = document.querySelector("form[data-current-response-format]");
            const skillLabel = Array.from(editorForm?.querySelectorAll("label") ?? [])
              .find(label => label.textContent?.trim().startsWith("Skill"));
            const skillSelect = skillLabel?.querySelector("select");
            const taskSelect = editorForm?.querySelector('select[aria-label="Task type"]');
            const formatSelect = editorForm?.querySelector('select[aria-label="Response format"]');
            const actualFormats = Array.from(formatSelect?.options ?? []).map(option => option.value);
            return editorForm?.dataset.currentAssessmentSkill === expectedSkill
              && editorForm?.dataset.currentTaskType === expectedTask
              && editorForm?.dataset.currentResponseFormat === expectedType
              && skillSelect?.value === expectedSkill
              && taskSelect?.value === expectedTask
              && JSON.stringify(actualFormats) === JSON.stringify(expectedFormats);
          },
          { expectedSkill: skill, expectedTask: defaultTask, expectedFormats: defaultFormats, expectedType: responseTypeAfterSkill },
          { timeout: 5000 },
        );
        assert.equal(taskChangeDialogs.length, dialogsBeforeSkill,
          `An untouched Item Bank form must not require confirmation when switching to ${skill}. Unexpected dialogs: ${taskChangeDialogs.slice(dialogsBeforeSkill).join(" | ")}`);
        expectedResponseType = responseTypeAfterSkill;
        assert.deepEqual(
          await bankTask.locator("option").evaluateAll(options => options.map(option => option.value)),
          expectedSkillTasks,
          `The Item Bank ${skill} category exposes exactly its supported task families.`,
        );
        for (const task of expectedSkillTasks) {
          const expectedFormats = expectedResponseTypesByTask[task];
          const nextResponseType = expectedFormats.includes(expectedResponseType)
            ? expectedResponseType
            : expectedFormats[0];
          const dialogsBefore = taskChangeDialogs.length;
          await bankTask.selectOption(task);
          await admin.waitForFunction(
            ({ expectedTask, expectedFormats, expectedType }) => {
              const editorForm = document.querySelector("form[data-current-response-format]");
              const taskSelect = editorForm?.querySelector('select[aria-label="Task type"]');
              const formatSelect = editorForm?.querySelector('select[aria-label="Response format"]');
              const actualFormats = Array.from(formatSelect?.options ?? []).map(option => option.value);
              return editorForm?.dataset.currentTaskType === expectedTask
                && editorForm?.dataset.currentResponseFormat === expectedType
                && taskSelect?.value === expectedTask
                && JSON.stringify(actualFormats) === JSON.stringify(expectedFormats);
            },
            { expectedTask: task, expectedFormats, expectedType: nextResponseType },
            { timeout: 5000 },
          );
          assert.equal(taskChangeDialogs.length, dialogsBefore,
            `An untouched Item Bank form must not require confirmation when selecting ${task}. Unexpected dialogs: ${taskChangeDialogs.slice(dialogsBefore).join(" | ")}`);
          expectedResponseType = nextResponseType;
          assert.deepEqual(
            await responseFormatSelect.locator("option").evaluateAll(options => options.map(option => option.value)),
            expectedFormats,
            `The Item Bank ${task} task only offers its supported response formats (selected task: ${await bankTask.inputValue()}).`,
          );
        }
      }
    } finally {
      admin.off("dialog", acceptTaskChangeDialog);
    }
    await bankSkill.selectOption("grammar");
    await bankTask.selectOption("selected_response");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice", "Returning to the default category/task restores a compatible response format.");

    // Changing the skill must not silently detach a Reading stimulus from the next revision.
    await bankSkill.selectOption("reading");
    await authorForm.getByRole("button", { name: "Add heading", exact: true }).click();
    await authorForm.getByLabel("Heading 1").fill("The reading passage heading");
    await authorForm.getByLabel("Stimulus title").fill("Reading material retained during skill changes");
    let cancelledStimulusChangeMessage = "";
    admin.once("dialog", async dialog => {
      cancelledStimulusChangeMessage = dialog.message();
      await dialog.dismiss();
    });
    await bankSkill.selectOption("grammar");
    assert.match(cancelledStimulusChangeMessage, /Reading passage.*not be attached/i,
      "Changing away from Reading explains that the shared passage will not be part of the next revision.");
    assert.equal(await bankSkill.inputValue(), "reading", "Dismissing the stimulus warning leaves the Reading skill selected.");
    assert.equal(await authorForm.getByLabel("Heading 1").inputValue(), "The reading passage heading",
      "Dismissing the warning preserves the authored passage content.");
    await authorForm.getByLabel("Stimulus title").fill("Reading material retained during skill changes");

    let acceptedStimulusChangeMessage = "";
    admin.once("dialog", async dialog => {
      acceptedStimulusChangeMessage = dialog.message();
      await dialog.accept();
    });
    await bankSkill.selectOption("grammar");
    assert.match(acceptedStimulusChangeMessage, /not be available after saving and reopening/i);
    assert.equal(await bankSkill.inputValue(), "grammar", "The administrator can explicitly accept the skill change.");
    await bankSkill.selectOption("reading");
    assert.equal(await bankSkill.inputValue(), "reading");
    assert.equal(await authorForm.getByLabel("Heading 1").inputValue(), "The reading passage heading",
      "Switching back to Reading restores the still-unsaved stimulus draft.");
    await authorForm.getByRole("button", { name: "Clear form", exact: true }).click();
    await authorForm.getByLabel("Item title").fill(title);
    await authorForm.getByLabel("Language").selectOption(String(fixture.languageId));
    await bankSkill.selectOption("grammar");
    await bankTask.selectOption("selected_response");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice");

    const bankAuthoringOrder = await authorForm.evaluate(form => {
      const label = (prefix) => Array.from(form.querySelectorAll("label")).find(item => item.textContent?.trim().startsWith(prefix));
      const ordered = ["Skill", "Task type", "Response format", "Target CEFR level", "Learning objective", "CEFR descriptor", "Question prompt"].map(label);
      return ordered.every(Boolean) && ordered.slice(1).every((item, index) =>
        (ordered[index].compareDocumentPosition(item) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0);
    });
    assert.equal(bankAuthoringOrder, true, "Item Bank follows skill → task → response format → CEFR → question content.");
    await authorForm.getByLabel("Target CEFR level").selectOption(String(a1.id));
    await authorForm.getByLabel("Learning objective").fill("Select a basic possessive determiner before a familiar singular noun.");
    await authorForm.getByLabel(/CEFR descriptor/).fill(
      "CEFR Companion Volume (2020), Grammatical accuracy / General linguistic range, A1: a very basic repertoire of simple sentence patterns in familiar concrete situations. Working hypothesis only; independent expert confirmation is required.",
    );
    await authorForm.getByLabel("Question prompt").fill('Choose the correct word: "I am Ben. This is ___ school bag."');

    // True/False converts to an ordinary choice editor without losing its labels or answer key.
    await bankTask.selectOption("true_false");
    assert.equal(await responseFormatSelect.inputValue(), "true_false");
    await authorForm.getByLabel("Mark option 2 as correct").check();
    await bankTask.selectOption("selected_response");
    assert.equal(await bankTask.inputValue(), "selected_response");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice");
    assert.equal(await authorForm.getByLabel("Options (one per line)").inputValue(), "True\nFalse",
      "True/False option labels are preserved when converting to Single choice.");
    assert.equal(await authorForm.getByLabel("Mark option 2 as correct").isChecked(), true,
      "The selected False answer remains correct after conversion.");

    await authorForm.getByLabel("Options (one per line)").fill("my\nmine\nme\nI");
    await authorForm.getByLabel("Mark option 1 as correct").check();
    assert.equal(await authorForm.getByLabel("Mark option 1 as correct").isChecked(), true,
      "The first option is shown as the current correct answer.");
    assert.equal(await authorForm.getByLabel("Mark option 2 as correct").isChecked(), false);

    await responseFormatSelect.selectOption("multiple_select");
    await authorForm.getByLabel("Mark option 2 as correct").check();
    let cancelledMultipleToSingleMessage = "";
    admin.once("dialog", async dialog => {
      cancelledMultipleToSingleMessage = dialog.message();
      await dialog.dismiss();
    });
    await responseFormatSelect.selectOption("single_choice");
    assert.match(cancelledMultipleToSingleMessage, /first selected correct option/i,
      "Multi-select to single-choice explains that an additional correct answer would be removed.");
    assert.equal(await responseFormatSelect.inputValue(), "multiple_select");
    assert.equal(await authorForm.getByLabel("Mark option 1 as correct").isChecked(), true);
    assert.equal(await authorForm.getByLabel("Mark option 2 as correct").isChecked(), true,
      "Dismissing the warning keeps both correct options selected.");

    admin.once("dialog", async dialog => dialog.accept());
    await responseFormatSelect.selectOption("single_choice");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice");
    assert.equal(await authorForm.getByLabel("Mark option 1 as correct").isChecked(), true);
    assert.equal(await authorForm.getByLabel("Mark option 2 as correct").isChecked(), false,
      "Accepting the change retains exactly one correct option for the single-choice contract.");

    let cancelledBankChangeMessage = "";
    admin.once("dialog", async dialog => {
      cancelledBankChangeMessage = dialog.message();
      await dialog.dismiss();
    });
    await bankTask.selectOption("short_answer");
    assert.match(cancelledBankChangeMessage, /only the selected response format/i,
      "Changing from populated choice options to short answer explains the persistence boundary.");
    assert.equal(await bankTask.inputValue(), "selected_response",
      "Dismissing the Item Bank warning leaves the current task unchanged.");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice");
    assert.equal(await authorForm.getByLabel("Options (one per line)").inputValue(), "my\nmine\nme\nI");

    let acceptedBankChangeMessage = "";
    admin.once("dialog", async dialog => {
      acceptedBankChangeMessage = dialog.message();
      await dialog.accept();
    });
    await bankTask.selectOption("short_answer");
    assert.match(acceptedBankChangeMessage, /save and reopen/i);
    assert.equal(await bankTask.inputValue(), "short_answer");
    assert.equal(await responseFormatSelect.inputValue(), "short_answer");
    await authorForm.getByLabel("Accepted answers (one per line)").fill("my");

    let cancelledBankReturnMessage = "";
    admin.once("dialog", async dialog => {
      cancelledBankReturnMessage = dialog.message();
      await dialog.dismiss();
    });
    await bankTask.selectOption("selected_response");
    assert.match(cancelledBankReturnMessage, /answers and settings/i);
    assert.equal(await bankTask.inputValue(), "short_answer",
      "Dismissing a return-to-choice warning preserves the entered short answer.");
    assert.equal(await authorForm.getByLabel("Accepted answers (one per line)").inputValue(), "my");

    admin.once("dialog", async dialog => dialog.accept());
    await bankTask.selectOption("selected_response");
    assert.equal(await bankTask.inputValue(), "selected_response");
    assert.equal(await responseFormatSelect.inputValue(), "single_choice");
    assert.equal(await authorForm.getByLabel("Options (one per line)").inputValue(), "my\nmine\nme\nI",
      "Returning to the choice format in the current session restores the cached option data.");

    await authorForm.getByLabel("Points").fill("1");
    await authorForm.getByLabel(/Explanation/).fill(
      '"My" is the possessive determiner used before a noun. "Mine" is used without a following noun.',
    );
    await authorForm.getByLabel("Source title").fill("Original E2E item-bank authoring");
    await authorForm.getByLabel("Attribution").fill("Original synthetic content created only for the isolated automated test.");
    await authorForm.getByLabel("Content license / usage rights").fill("Internal E2E-only content; not for external distribution.");
    await authorForm.getByLabel("Accessibility notes").fill("Keyboard-operable single choice; no colour-only, visual-only or audio-only cue.");

    const createResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank`
      && response.request().method() === "POST",
    { timeout: 15000 });
    await admin.getByRole("button", { name: "Save draft item", exact: true }).click();
    const createResponse = await createResponsePromise;
    assert.equal(createResponse.status(), 201, `Admin UI saves a Draft bank item: ${await createResponse.text()}`);
    const createdBody = await createResponse.json();
    const item = createdBody.data ?? createdBody;
    const entryId = Number(item.id);
    const revisionId = Number(item.latest_revision.id);
    assert.ok(entryId > 0 && revisionId > 0, "Saved bank item and immutable draft revision have server identities.");
    await admin.getByText("Draft revision saved. It is not reusable until two independent reviewers approve it.", { exact: true }).waitFor();
    assert.equal(await admin.getByRole("heading", { name: "Review this exact revision" }).count(), 0,
      "The author/admin without the independent reviewer role cannot review their own item.");

    // The centre's two independent reviewer accounts must both review the same immutable revision.
    const reviewerContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const reviewer = await reviewerContext.newPage();
    await login(reviewer, fixture.reviewerEmail, fixture.reviewerPassword);
    await reviewer.goto(itemBankUrl, { waitUntil: "networkidle" });
    await reviewExactRevision(reviewer, title, "First independent reviewer");
    await reviewer.getByText("Independent reviews (1/2 required)", { exact: true }).waitFor();

    const secondReviewerContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const secondReviewer = await secondReviewerContext.newPage();
    await login(secondReviewer, fixture.secondReviewerEmail, fixture.secondReviewerPassword);
    await secondReviewer.goto(itemBankUrl, { waitUntil: "networkidle" });
    await reviewExactRevision(secondReviewer, title, "Second independent reviewer");
    await secondReviewer.getByText("Independent reviews (2/2 required)", { exact: true }).waitFor();
    const publishPromise = secondReviewer.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-item-bank/${entryId}/revisions/${revisionId}/publish`)
      && response.request().method() === "POST",
    { timeout: 15000 });
    await secondReviewer.getByRole("button", { name: "Approve reusable version", exact: true }).click();
    const publishResponse = await publishPromise;
    assert.equal(publishResponse.status(), 200, `Two independent approvals allow this exact version to be approved: ${await publishResponse.text()}`);
    await secondReviewer.getByText("This exact item revision is approved and can now be imported into draft placement tests.", { exact: true }).waitFor();

    const approvedDetailResponse = await api(secondReviewer, `${center}/admin/placement-item-bank/${entryId}`);
    assert.equal(approvedDetailResponse.status, 200, "Approved item can be reloaded from the center-scoped Item Bank API.");
    const approvedEntry = approvedDetailResponse.body.data ?? approvedDetailResponse.body;
    assert.equal(approvedEntry.latest_revision.status, "approved");
    assert.equal(approvedEntry.latest_revision.id, revisionId);
    assert.equal(approvedEntry.latest_revision.reviews.length, 2);
    assert.ok(approvedEntry.latest_revision.reviews.every(review => review.decision === "approve"));
    assert.equal(new Set(approvedEntry.latest_revision.reviews.map(review => review.reviewer_user_id)).size, 2,
      "The two approval records belong to different reviewers.");

    // Create a separate draft test so this import does not mutate the main
    // published student lifecycle fixture.
    const draftTestPayload = {
      language_id: fixture.languageId,
      title: "E2E Item Bank Import Target",
      instructions: "Controlled draft used to verify approved bank-item import.",
      max_attempts: 1,
      scoring_rules: { bands: [
        { min_score: 0, max_score: 49.99, level_template_id: a1.id },
        { min_score: 50, max_score: 100, level_template_id: b1.id },
      ] },
      blueprint: { skills: Object.fromEntries(["grammar", "vocabulary", "reading", "listening"].map(skill => [
        skill, { required: true, min_questions: 1 },
      ])) },
      questions: ["grammar", "vocabulary", "reading", "listening"].map(skill => ({
        prompt: `Select the ${skill} answer in this isolated draft.`,
        question_type: "single_choice",
        assessment_skill: skill,
        target_cefr_level_template_id: a1.id,
        points: 1,
        options: [
          { option_text: "Correct", is_correct: true, sort_order: 0 },
          { option_text: "Incorrect", is_correct: false, sort_order: 1 },
        ],
      })),
    };
    const draftTestResponse = await api(admin, `${center}/admin/placement-tests`, "POST", draftTestPayload);
    assert.equal(draftTestResponse.status, 201, `A separate draft import target is created: ${JSON.stringify(draftTestResponse.body)}`);
    const draftTest = draftTestResponse.body.data ?? draftTestResponse.body;
    const draftTestId = Number(draftTest.id);
    assert.ok(draftTestId > 0, "Draft import target has a server identity.");

    await admin.goto(itemBankUrl, { waitUntil: "networkidle" });
    const importHeading = admin.getByRole("heading", { name: "Import approved items into a draft placement test" });
    const importSection = admin.locator("section").filter({ has: importHeading });
    await importSection.getByLabel("Target placement test").selectOption(String(draftTestId));
    const itemRow = importSection.locator("label").filter({ hasText: title });
    await itemRow.waitFor({ state: "visible" });
    await itemRow.locator('input[type="checkbox"]').check();
    const importResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${draftTestId}/item-bank-imports`)
      && response.request().method() === "POST",
    { timeout: 15000 });
    await importSection.getByRole("button", { name: "Import selected (1)", exact: true }).click();
    const importResponse = await importResponsePromise;
    assert.equal(importResponse.status(), 201, `Approved bank revision imports into a draft test: ${await importResponse.text()}`);
    const importBody = await importResponse.json();
    const importData = importBody.data ?? importBody;
    assert.equal(importData.imported_count, 1);
    assert.equal(importData.question_ids.length, 1);
    assert.ok(importData.draft_revision_id > 0);
    await admin.getByText(`1 approved item(s) imported. New test draft revision: ${importData.draft_revision_id}.`, { exact: true }).waitFor();

    const reloadedTest = await api(admin, `${center}/admin/placement-tests/${draftTestId}`);
    assert.equal(reloadedTest.status, 200, "Imported draft test can be reloaded.");
    const reloadedData = reloadedTest.body.data ?? reloadedTest.body;
    assert.equal(reloadedData.draft_revision.id, importData.draft_revision_id);
    assert.equal(reloadedData.questions.length, 5, "The four draft questions plus one approved bank item are present.");
    assert.ok(reloadedData.questions.some(question => question.id === importData.question_ids[0]
      && question.prompt === 'Choose the correct word: "I am Ben. This is ___ school bag."'),
    "The imported question is present in the draft test.");

    // Exercise structured Reading authoring: create, reorder, reload and revise
    // headings, paragraphs and lists without flattening their persisted types.
    await admin.goto(itemBankUrl, { waitUntil: "networkidle" });
    await admin.getByRole("button", { name: "New bank item", exact: true }).click();
    const readingForm = admin.locator("form");
    const readingTitle = "E2E Item Bank A1 Reading — structured passage";
    await readingForm.getByLabel("Item title").fill(readingTitle);
    await readingForm.getByLabel("Language").selectOption(String(fixture.languageId));
    await readingForm.getByLabel("Skill").selectOption("reading");
    await readingForm.getByLabel("Task type").selectOption("extended_reading");
    await readingForm.getByLabel("Response format").selectOption("single_choice");
    await readingForm.getByLabel("Target CEFR level").selectOption(String(a1.id));
    await readingForm.getByLabel("Learning objective").fill("Identify explicit information in a short structured passage.");
    await readingForm.getByLabel(/CEFR descriptor/).fill("A1 working hypothesis: understand very short, simple texts with familiar concrete content.");
    await readingForm.getByLabel("Question prompt").fill("Where does Mina travel every morning?");
    await readingForm.getByLabel("Options (one per line)").fill("By bus\nBy train\nOn foot\nBy bicycle");
    await readingForm.getByLabel("Mark option 1 as correct").check();
    await readingForm.getByLabel("Points").fill("1");
    await readingForm.getByLabel(/Explanation/).fill("The passage states that Mina travels by bus.");
    await readingForm.getByLabel("Stimulus title").fill("A morning journey");
    await readingForm.getByRole("button", { name: "Add heading" }).click();
    await readingForm.getByLabel("Heading 1").fill("A morning journey");
    await readingForm.getByRole("button", { name: "Add paragraph" }).click();
    await readingForm.getByLabel("Paragraph 2").fill("Mina travels by bus every morning.");
    await readingForm.getByRole("button", { name: "Add list" }).click();
    await readingForm.getByLabel("List items 3").fill("She buys a ticket.\nShe reads on the journey.");
    await readingForm.getByLabel("Move block 3 up").click();
    await readingForm.getByLabel("Source title").fill("Original E2E structured Reading fixture");
    await readingForm.getByLabel("Attribution").fill("Original synthetic text created only for the isolated automated test.");
    await readingForm.getByLabel("Content license / usage rights").fill("Internal E2E-only content; not for external distribution.");
    await readingForm.getByLabel("Accessibility notes").fill("Heading, paragraph and list are available as semantic text.");
    const readingCreatePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank`
      && response.request().method() === "POST",
    { timeout: 15000 });
    await readingForm.getByRole("button", { name: "Save draft item", exact: true }).click();
    const readingCreateResponse = await readingCreatePromise;
    assert.equal(readingCreateResponse.status(), 201, `Structured Reading item is saved: ${await readingCreateResponse.text()}`);
    const readingCreateBody = await readingCreateResponse.json();
    const readingEntry = readingCreateBody.data ?? readingCreateBody;
    const readingEntryId = Number(readingEntry.id);
    const expectedReadingBlocks = [
      { type: "heading", text: "A morning journey" },
      { type: "list", items: ["She buys a ticket.", "She reads on the journey."] },
      { type: "paragraph", text: "Mina travels by bus every morning." },
    ];
    assert.deepEqual(readingEntry.latest_revision.content.stimulus.reading_content.blocks, expectedReadingBlocks,
      "Saving Reading blocks preserves the selected type and reordered sequence.");
    await admin.getByRole("button", { name: "Edit as new revision", exact: true }).click();
    assert.equal(await admin.getByLabel("Heading 1").inputValue(), "A morning journey");
    assert.equal(await admin.getByLabel("List items 2").inputValue(), "She buys a ticket.\nShe reads on the journey.");
    assert.equal(await admin.getByLabel("Paragraph 3").inputValue(), "Mina travels by bus every morning.");
    await admin.getByLabel("Learning objective").fill("Find a specific detail in the passage while retaining its structured layout.");
    const readingRevisionPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank/${readingEntryId}`
      && response.request().method() === "PUT",
    { timeout: 15000 });
    await readingForm.getByRole("button", { name: "Save next revision", exact: true }).click();
    const readingRevisionResponse = await readingRevisionPromise;
    assert.equal(readingRevisionResponse.request().method(), "PUT", "Editing an Item Bank item creates the next immutable revision through its update endpoint.");
    assert.equal(readingRevisionResponse.status(), 200, `Updated Reading draft revision is saved: ${await readingRevisionResponse.text()}`);
    const readingRevisionBody = await readingRevisionResponse.json();
    const revisedEntry = readingRevisionBody.data ?? readingRevisionBody;
    assert.deepEqual(revisedEntry.latest_revision.content.stimulus.reading_content.blocks, expectedReadingBlocks,
      "Metadata-only edits retain the exact Reading block structure and order.");
    const reopenedReadingResponse = await api(admin, `${center}/admin/placement-item-bank/${readingEntryId}`);
    assert.equal(reopenedReadingResponse.status, 200, "The revised Reading item can be reopened from the Item Bank API.");
    const reopenedReadingEntry = reopenedReadingResponse.body.data ?? reopenedReadingResponse.body;
    assert.equal(Number(reopenedReadingEntry.latest_revision.id), Number(revisedEntry.latest_revision.id));
    assert.deepEqual(reopenedReadingEntry.latest_revision.content.stimulus.reading_content.blocks, expectedReadingBlocks,
      "Reopening the revised Reading item preserves its structured passage blocks.");

    await admin.getByRole("button", { name: "New bank item", exact: true }).click();
    const listeningForm = admin.locator("form");
    const listeningTitle = "E2E Item Bank A1 Listening — morning announcement";
    await listeningForm.getByLabel("Item title").fill(listeningTitle);
    await listeningForm.getByLabel("Language").selectOption(String(fixture.languageId));
    await listeningForm.getByLabel("Skill").selectOption("listening");
    await listeningForm.getByLabel("Task type").selectOption("listen_and_select");
    await listeningForm.getByLabel("Response format").selectOption("single_choice");
    await listeningForm.getByLabel("Target CEFR level").selectOption(String(a1.id));
    await listeningForm.getByLabel("Learning objective").fill("Identify one explicit detail in a short spoken announcement.");
    await listeningForm.getByLabel(/CEFR descriptor/).fill(
      "CEFR A1 listening working hypothesis: understand familiar words and very basic phrases about immediate concrete needs. Independent expert confirmation is required.",
    );
    await listeningForm.getByLabel("Question prompt").fill("Listen to the announcement. When does the library open?");
    await listeningForm.getByLabel("Options (one per line)").fill(["At nine in the morning.", "At nine in the evening."].join(String.fromCharCode(10)));
    await listeningForm.getByLabel("Mark option 1 as correct").check();
    await listeningForm.getByLabel("Points").fill("1");
    await listeningForm.getByLabel(/Explanation/).fill("The announcement states that the library opens at nine in the morning.");
    await listeningForm.getByLabel("Stimulus title").fill("Morning library announcement");
    await listeningForm.getByLabel(/Transcript/).fill("Good morning. The library opens at nine in the morning today.");
    await listeningForm.getByLabel("Audio file (MP3, M4A, OGG, WAV or WebM)").setInputFiles({
      name: "e2e-listening-announcement.wav",
      mimeType: "audio/wav",
      buffer: createSyntheticWavBuffer(),
    });
    await listeningForm.getByLabel("Source title").fill("Original E2E Listening fixture");
    await listeningForm.getByLabel("Attribution").fill("Original synthetic test audio generated for this isolated browser workflow.");
    await listeningForm.getByLabel("Content license / usage rights").fill("Internal E2E-only content; not for external distribution.");
    await listeningForm.getByLabel("Accessibility notes").fill("Audio has a staff transcript; the student task requires listening rather than reading the transcript.");

    const listeningCreatePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank`
      && response.request().method() === "POST",
    { timeout: 15000 });
    const listeningUploadPromise = admin.waitForResponse(response => {
      const pathname = new URL(response.url()).pathname;
      return pathname.startsWith(`${center}/admin/placement-item-bank/`)
        && pathname.includes("/revisions/") && pathname.endsWith("/audio")
        && response.request().method() === "POST";
    }, { timeout: 20000 });
    await listeningForm.getByRole("button", { name: "Save draft item", exact: true }).click();
    const listeningCreateResponse = await listeningCreatePromise;
    assert.equal(listeningCreateResponse.status(), 201, `Listening draft item is saved: ${await listeningCreateResponse.text()}`);
    const listeningCreateBody = await listeningCreateResponse.json();
    const listeningEntry = listeningCreateBody.data ?? listeningCreateBody;
    const listeningUploadResponse = await listeningUploadPromise;
    assert.equal(listeningUploadResponse.status(), 200, `Listening audio uploads through the author UI: ${await listeningUploadResponse.text()}`);
    const listeningUploadBody = await listeningUploadResponse.json();
    assert.equal(listeningUploadBody.data.content.stimulus.audio_asset.available, true);
    assert.equal(listeningUploadBody.data.content.stimulus.audio_asset.original_filename, "e2e-listening-announcement.wav");
    await admin.getByText("Stored audio: e2e-listening-announcement.wav.").waitFor({ state: "visible" });
    const authorProfileResponse = await api(admin, "/api/auth/me");
    assert.equal(authorProfileResponse.status, 200, "The author identity can be reloaded before preview.");
    const authorProfile = authorProfileResponse.body.user;
    assert.equal(Number(authorProfile.id), Number(fixture.adminUserId), "The browser is still authenticated as the Item Bank author.");
    const authorMembership = authorProfile.centers.find(membership => membership.slug === fixture.centerSlug);
    assert.ok(authorMembership?.roles.some(role => role.key === "center_admin"), "The Item Bank author has the center-admin role.");
    assert.equal(authorMembership.roles.some(role => role.key === "assessment_reviewer"), false,
      "The preview path is tested with an author who is not an assessment reviewer.");

    const listeningDetailResponse = await api(admin, `${center}/admin/placement-item-bank/${listeningEntry.id}`);
    assert.equal(listeningDetailResponse.status, 200, "The saved Listening item can be reloaded after upload.");
    const listeningDetail = listeningDetailResponse.body.data ?? listeningDetailResponse.body;
    assert.equal(Number(listeningDetail.latest_revision.id), Number(listeningEntry.latest_revision.id));
    assert.equal(Number(listeningDetail.latest_revision.created_by_user_id), Number(authorProfile.id),
      "The previewed immutable revision belongs to the currently authenticated author.");

    const audioAuthoringPanel = admin.getByTestId("placement-item-bank-audio-authoring");
    await audioAuthoringPanel.waitFor({ state: "visible" });
    const audioPanelState = await audioAuthoringPanel.evaluate(element => ({
      audioAvailable: element.getAttribute("data-audio-available"),
      previewAuthorized: element.getAttribute("data-preview-authorized"),
      entryId: element.getAttribute("data-selected-entry-id"),
      revisionId: element.getAttribute("data-selected-revision-id"),
      revisionAuthorId: element.getAttribute("data-revision-author-id"),
      currentUserId: element.getAttribute("data-current-user-id"),
    }));
    assert.equal(audioPanelState.audioAvailable, "true");
    assert.equal(Number(audioPanelState.entryId), Number(listeningEntry.id));
    assert.equal(Number(audioPanelState.revisionId), Number(listeningEntry.latest_revision.id));
    assert.equal(Number(audioPanelState.revisionAuthorId), Number(authorProfile.id));
    assert.equal(Number(audioPanelState.currentUserId), Number(authorProfile.id));
    assert.equal(audioPanelState.previewAuthorized, "true",
      `The current author must be authorized to preview this revision: ${JSON.stringify(audioPanelState)}`);

    const previewButton = audioAuthoringPanel.getByRole("button", { name: "Preview listening audio", exact: true });
    await previewButton.waitFor({ state: "visible" });
    const previewEnabled = await previewButton.isEnabled();
    assert.equal(previewEnabled, true,
      `The revision author can preview their own audio without reviewer role (user=${authorProfile.id}, revisionAuthor=${listeningDetail.latest_revision.created_by_user_id}, roles=${authorMembership.roles.map(role => role.key).join(",")}, panel=${JSON.stringify(audioPanelState)}).`);

    const authorPreviewPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank/${listeningEntry.id}/revisions/${listeningEntry.latest_revision.id}/audio-preview`
      && response.request().method() === "GET",
    { timeout: 15000 });
    await previewButton.click();
    const authorPreviewResponse = await authorPreviewPromise;
    assert.equal(authorPreviewResponse.status(), 200, `The item author receives a short-lived audio preview URL: ${await authorPreviewResponse.text()}`);
    const authorPreviewBody = await authorPreviewResponse.json();
    assert.ok(authorPreviewBody.data.url.includes("signature="), "The author preview uses a signed temporary URL.");
    const audioPlayer = admin.locator("audio").last();
    await audioPlayer.waitFor({ state: "visible" });
    assert.equal(await audioPlayer.getAttribute("src"), authorPreviewBody.data.url, "The private audio preview is attached to the author audio player.");

    // Editing Listening creates a new immutable revision and must retain the
    // already-uploaded private audio unless the author explicitly replaces it.
    await admin.getByRole("button", { name: "Edit as new revision", exact: true }).click();
    const listeningEditForm = admin.locator("form");
    await listeningEditForm.getByLabel("Learning objective").fill(
      "Identify a specific detail in a short spoken announcement and retain its audio asset across revisions.",
    );
    await listeningEditForm.getByLabel(/Transcript/).fill(
      "Good morning. The library opens at nine in the morning today. Please use the main entrance.",
    );
    const listeningUpdatePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank/${listeningEntry.id}`
      && response.request().method() === "PUT",
    { timeout: 15000 });
    await listeningEditForm.getByRole("button", { name: "Save next revision", exact: true }).click();
    const listeningUpdateResponse = await listeningUpdatePromise;
    assert.equal(listeningUpdateResponse.status(), 200, `Listening revision update succeeds: ${await listeningUpdateResponse.text()}`);
    const listeningUpdateBody = await listeningUpdateResponse.json();
    const listeningUpdatedEntry = listeningUpdateBody.data ?? listeningUpdateBody;
    const listeningUpdatedRevisionId = Number(listeningUpdatedEntry.latest_revision.id);
    assert.equal(Number(listeningUpdatedEntry.latest_revision.version_number), Number(listeningEntry.latest_revision.version_number) + 1,
      "Editing Listening creates the next immutable revision.");
    assert.equal(listeningUpdatedEntry.latest_revision.content.stimulus.audio_asset.available, true,
      "The existing private audio remains attached when Listening metadata is revised without uploading a replacement.");
    assert.equal(listeningUpdatedEntry.latest_revision.content.stimulus.audio_asset.original_filename, "e2e-listening-announcement.wav");

    const reopenedListeningResponse = await api(admin, `${center}/admin/placement-item-bank/${listeningEntry.id}`);
    assert.equal(reopenedListeningResponse.status, 200, "The revised Listening item can be reopened from the Item Bank API.");
    const reopenedListeningEntry = reopenedListeningResponse.body.data ?? reopenedListeningResponse.body;
    assert.equal(Number(reopenedListeningEntry.latest_revision.id), listeningUpdatedRevisionId);
    assert.equal(reopenedListeningEntry.latest_revision.content.stimulus.audio_asset.available, true,
      "Reopening the revised Listening item retains its private audio asset.");

    await admin.goto(itemBankUrl, { waitUntil: "networkidle" });
    const listeningBankRow = admin.getByRole("button").filter({ hasText: listeningTitle });
    await listeningBankRow.waitFor({ state: "visible" });
    await listeningBankRow.click();

    // The list-row click triggers an asynchronous detail GET. Wait for the
    // selected item, latest revision and stored-audio panel before opening the
    // edit form; otherwise Playwright can race the previous selection state.
    await admin.getByRole("heading", { name: listeningTitle, exact: true }).waitFor({ state: "visible" });
    const reopenedDetailBeforeEdit = await api(admin, `${center}/admin/placement-item-bank/${listeningEntry.id}`);
    assert.equal(reopenedDetailBeforeEdit.status, 200, "The Listening row selection reloads the saved entry details.");
    const reopenedDetailBeforeEditEntry = reopenedDetailBeforeEdit.body.data ?? reopenedDetailBeforeEdit.body;
    assert.equal(Number(reopenedDetailBeforeEditEntry.latest_revision.id), listeningUpdatedRevisionId);
    assert.equal(reopenedDetailBeforeEditEntry.latest_revision.content.stimulus.audio_asset.available, true,
      "The selected latest Listening revision still exposes its private audio asset.");
    // Selecting a bank row updates the detail card, but the authoring form
    // remains in its default new-item state until the author explicitly opens
    // "Edit as new revision". The stored-audio panel belongs to that edit form,
    // so assert it only after the form has loaded the selected Listening data.
    await admin.getByRole("button", { name: "Edit as new revision", exact: true }).click();
    await admin.waitForFunction(expectedRevisionId => {
      const form = document.querySelector("form[data-current-assessment-skill]");
      const panel = document.querySelector('[data-testid="placement-item-bank-audio-authoring"]');
      return form?.dataset.currentAssessmentSkill === "listening"
        && Number(panel?.getAttribute("data-selected-revision-id")) === expectedRevisionId
        && panel?.getAttribute("data-audio-available") === "true";
    }, listeningUpdatedRevisionId, { timeout: 10000 });
    await admin.getByText("Stored audio: e2e-listening-announcement.wav.").waitFor({ state: "visible" });
    const reopenedAudioPanel = admin.getByTestId("placement-item-bank-audio-authoring");
    assert.equal(Number(await reopenedAudioPanel.getAttribute("data-selected-revision-id")), listeningUpdatedRevisionId,
      "The edit form loads the selected Listening revision with its retained private audio.");
    assert.equal(await reopenedAudioPanel.getAttribute("data-audio-available"), "true");
    const updatedPreviewPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname === `${center}/admin/placement-item-bank/${listeningEntry.id}/revisions/${listeningUpdatedRevisionId}/audio-preview`
      && response.request().method() === "GET",
    { timeout: 15000 });
    await reopenedAudioPanel.getByRole("button", { name: "Preview listening audio", exact: true }).click();
    const updatedPreviewResponse = await updatedPreviewPromise;
    assert.equal(updatedPreviewResponse.status(), 200, `The author can preview audio on the reopened revision: ${await updatedPreviewResponse.text()}`);
    const updatedPreviewBody = await updatedPreviewResponse.json();
    assert.ok(updatedPreviewBody.data.url.includes("signature="), "The reopened revision uses a signed temporary audio URL.");
    const reopenedAudioPlayer = admin.locator("audio").last();
    await reopenedAudioPlayer.waitFor({ state: "visible" });
    assert.equal(await reopenedAudioPlayer.getAttribute("src"), updatedPreviewBody.data.url,
      "The reopened Listening revision plays its retained private audio asset.");

    await admin.goto(itemBankUrl, { waitUntil: "networkidle" });
    await admin.getByRole("button").filter({ hasText: title }).click();
    await admin.setViewportSize({ width: 1440, height: 1000 });
    await admin.screenshot({ path: "playwright-placement-item-bank-desktop.png", fullPage: true });
    await admin.setViewportSize({ width: 390, height: 844 });
    await assertNoHorizontalOverflow(admin, "Placement Item Bank author workspace");
    await admin.screenshot({ path: "playwright-placement-item-bank-mobile.png", fullPage: true });

    await reviewer.setViewportSize({ width: 390, height: 844 });
    await reviewer.goto(itemBankUrl, { waitUntil: "networkidle" });
    await reviewer.getByRole("button").filter({ hasText: title }).click();
    await reviewer.getByRole("heading", { name: title, exact: true }).waitFor({ state: "visible" });
    await reviewer.getByText("Independent reviews (2/2 required)", { exact: true }).waitFor({ state: "visible" });
    await assertNoHorizontalOverflow(reviewer, "Placement Item Bank review workspace");
    await reviewer.screenshot({ path: "playwright-placement-item-bank-review-mobile.png", fullPage: true });

    await adminContext.close();
    await reviewerContext.close();
    await secondReviewerContext.close();
    console.log("PASS: Placement Item Bank browser workflow (admin creates draft → author cannot self-review → two independent reviewers approve the same immutable revision → publish approved bank item → create separate draft test → import approved revision → verify resulting test draft → desktop/mobile visual checks).");
  } catch (error) {
    primaryError = error;
    throw error;
  } finally {
    if (browser) await browser.close();
    if (fixture?.centerId) {
      try {
        fixtureCommand("teardown", fixture.centerId);
      } catch (cleanupError) {
        console.error("Fixture teardown failed after the Item Bank browser run.", cleanupError);
        if (!primaryError) throw cleanupError;
      }
    }
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});