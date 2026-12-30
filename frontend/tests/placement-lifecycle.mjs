import { chromium } from "playwright";
import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { expectedTasksBySkill, expectedResponseTypesByTask, expectedResponseLabelsByType } from "./placement-taxonomy-matrix.mjs";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const FIXTURE = path.join(ROOT, "backend/tests/fixtures/E2EFixtureManager.php");
const BASE_URL = process.env.BASE_URL || "http://127.0.0.1:3000";
const CENTER_PATH = (slug) => `/api/centers/${encodeURIComponent(slug)}`;

function fixtureCommand(operation, centerId) {
  const command = operation === "setup"
    ? `php "${FIXTURE}" setup`
    : `php "${FIXTURE}" teardown ${Number(centerId)}`;
  const output = execSync(command, { cwd: ROOT, encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] });
  const lines = output.trim().split(/\r?\n/);
  for (let index = lines.length - 1; index >= 0; index -= 1) {
    try { return JSON.parse(lines[index]); } catch { /* fixture command may print framework logs */ }
  }
  throw new Error(`Could not parse fixture ${operation} output:\n${output}`);
}

async function login(page, email, password) {
  await page.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });
  const csrf = await page.evaluate(async () => {
    const response = await fetch("/api/auth/csrf-cookie", { credentials: "include", headers: { Accept: "application/json" } });
    return { status: response.status, cookie: document.cookie.split("; ").find(item => item.startsWith("XSRF-TOKEN=")) ?? null };
  });
  assert.ok([200, 204].includes(csrf.status), "CSRF cookie endpoint is available.");
  assert.ok(csrf.cookie, "Browser received the XSRF cookie.");
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  const responsePromise = page.waitForResponse(response => new URL(response.url()).pathname === "/api/auth/login" && response.request().method() === "POST");
  await page.locator('button[type="submit"]').click();
  const response = await responsePromise;
  assert.equal(response.status(), 200, `Login succeeded for ${email}.`);
  await page.waitForURL(url => !url.pathname.includes("/login"), { timeout: 10000 });
}

async function api(page, path, method = "GET", body = undefined) {
  return page.evaluate(async ({ path, method, body }) => {
    const cookie = document.cookie.split("; ").find(item => item.startsWith("XSRF-TOKEN="));
    const headers = { Accept: "application/json" };
    if (cookie && method !== "GET") headers["X-XSRF-TOKEN"] = decodeURIComponent(cookie.slice("XSRF-TOKEN=".length));
    if (body !== undefined) headers["Content-Type"] = "application/json";
    const response = await fetch(path, {
      method, credentials: "include", headers,
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    const text = await response.text();
    let json = {};
    try { json = text ? JSON.parse(text) : {}; } catch { json = { raw: text }; }
    return { status: response.status, body: json };
  }, { path, method, body });
}

async function assertQuestionPromptFocused(page, label) {
  const prompt = page.locator("[data-question-prompt]");
  await prompt.waitFor({ state: "visible" });
  await page.waitForFunction(() => {
    const element = document.querySelector("[data-question-prompt]");
    if (!(element instanceof HTMLTextAreaElement)) return false;
    const rect = element.getBoundingClientRect();
    return document.activeElement === element && rect.top >= 0 && rect.bottom <= window.innerHeight;
  }, null, { timeout: 10000 });
  assert.equal(await prompt.evaluate(element => document.activeElement === element), true,
    `${label}: the newly added question prompt receives focus.`);
}

function relativeLuminance(color) {
  const [red, green, blue] = [color.r, color.g, color.b].map(channel => {
    const value = channel / 255;
    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

async function assertTextContrast(locator, label) {
  const colors = await locator.evaluate(element => {
    const style = window.getComputedStyle(element);
    const canvas = document.createElement("canvas");
    const context = canvas.getContext("2d", { colorSpace: "srgb" });
    if (!context) throw new Error("A 2D canvas context is required for color contrast checks.");
    const sample = cssColor => {
      context.clearRect(0, 0, 1, 1);
      context.fillStyle = cssColor;
      context.fillRect(0, 0, 1, 1);
      const [r, g, b, a] = context.getImageData(0, 0, 1, 1).data;
      return { r, g, b, a };
    };
    return {
      foreground: sample(style.color),
      background: sample(style.backgroundColor),
      foregroundCss: style.color,
      backgroundCss: style.backgroundColor,
    };
  });
  assert.equal(colors.background.a, 255, `${label} needs an opaque background; received ${colors.backgroundCss}.`);
  const foreground = relativeLuminance(colors.foreground);
  const background = relativeLuminance(colors.background);
  const ratio = (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05);
  assert.ok(ratio >= 4.5, `${label} contrast is ${ratio.toFixed(2)}:1 (${colors.foregroundCss} on ${colors.backgroundCss}); normal text requires at least 4.5:1.`);
  return ratio;
}

function wavFixture() {
  const sampleRate = 8000;
  const samples = sampleRate;
  const buffer = Buffer.alloc(44 + samples * 2);
  buffer.write("RIFF", 0); buffer.writeUInt32LE(36 + samples * 2, 4);
  buffer.write("WAVE", 8); buffer.write("fmt ", 12); buffer.writeUInt32LE(16, 16);
  buffer.writeUInt16LE(1, 20); buffer.writeUInt16LE(1, 22);
  buffer.writeUInt32LE(sampleRate, 24); buffer.writeUInt32LE(sampleRate * 2, 28);
  buffer.writeUInt16LE(2, 32); buffer.writeUInt16LE(16, 34);
  buffer.write("data", 36); buffer.writeUInt32LE(samples * 2, 40);
  for (let i = 0; i < samples; i += 1) buffer.writeInt16LE(Math.round(Math.sin(2 * Math.PI * 440 * i / sampleRate) * 2500), 44 + i * 2);
  return buffer;
}

async function main() {
  let fixture;
  let browser;
  let primaryError = null;
  try {
    fixture = fixtureCommand("setup");
    browser = await chromium.launch({ headless: true });
    const adminContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const admin = await adminContext.newPage();
    await login(admin, fixture.adminEmail, fixture.adminPassword);

    const center = CENTER_PATH(fixture.centerSlug);
    const templatesResult = await api(admin, `${center}/admin/placement-tests/level-templates`);
    assert.equal(templatesResult.status, 200, "Admin can load CEFR templates.");
    const templates = templatesResult.body.data ?? templatesResult.body;
    const a1 = templates.find(item => item.code === "A1");
    const b1 = templates.find(item => item.code === "B1");
    assert.ok(a1?.id && b1?.id, "A1 and B1 CEFR templates are available.");

    const directoryUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-tests`;
    const directoryResponse = await admin.goto(directoryUrl, { waitUntil: "networkidle" });
    assert.equal(directoryResponse.status(), 200, "Admin placement test directory loads.");
    await admin.getByRole("button", { name: "Create test", exact: true }).click();
    await admin.getByRole("heading", { name: "New placement test", exact: true }).waitFor();
    await admin.getByLabel("Title").fill("E2E Four-Skill Placement Lifecycle");
    await admin.getByLabel("Language").selectOption(String(fixture.languageId));
    await admin.getByPlaceholder("Write clear instructions for students…").fill("Answer each question. This is a controlled test fixture.");
    await admin.getByLabel("Time limit per attempt (minutes)").fill("60");
    await admin.getByLabel("Allow students to retake the exam").check();
    await admin.getByLabel("Number of retakes after the first attempt").fill("2");
    // The backend requires a valid score mapping before a draft record can exist.
    await admin.getByLabel("Minimum %").nth(0).fill("0");
    await admin.getByLabel("Maximum %").nth(0).fill("20");
    await admin.getByLabel("Recommended level").nth(0).selectOption(String(a1.id));
    await admin.getByRole("button", { name: "Add score band", exact: true }).click();
    await admin.getByLabel("Minimum %").nth(1).fill("50");
    await admin.getByLabel("Maximum %").nth(1).fill("100");
    await admin.getByLabel("Recommended level").nth(1).selectOption(String(b1.id));
    const createPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith("/admin/placement-tests") && response.request().method() === "POST",
    { timeout: 15000 });
    await admin.getByRole("button", { name: "Save draft and continue", exact: true }).click();
    const createResponse = await createPromise;
    assert.equal(createResponse.status(), 201, `Admin UI creates an empty draft before skill authoring: ${await createResponse.text()}`);
    const createBody = await createResponse.json();
    const testId = Number((createBody.data ?? createBody).id);
    assert.ok(testId > 0, "Admin UI created a persistent placement test.");
    await admin.getByRole("heading", { name: "Build skill content", exact: true }).waitFor();
    await admin.getByRole("button", { name: "1. Details", exact: true }).click();
    const existingDraftUpdate = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${testId}`) && response.request().method() === "PUT",
    { timeout: 15000 });
    await admin.getByRole("button", { name: "Save draft and continue", exact: true }).click();
    const updateResponse = await existingDraftUpdate;
    assert.equal(updateResponse.status(), 200, `Saving Details on an existing draft returns to skill authoring: ${await updateResponse.text()}`);
    await admin.getByRole("heading", { name: "Build skill content", exact: true }).waitFor();
    const skills = ["grammar", "vocabulary", "reading", "listening"];
    const taskTypes = ["selected_response", "word_in_context", "read_and_select", "listen_and_select"];

    // Skill selection precedes stimulus authoring. Each skill shows only its own materials.
    await admin.getByRole("button", { name: "Reading", exact: true }).click();
    const readingWorkspace = admin.locator('[data-placement-active-skill="reading"] [data-placement-stimulus-kind="reading_passage"]');
    assert.equal(await readingWorkspace.getByRole("button", { name: "Add Listening audio", exact: true }).count(), 0, "Reading authoring does not show Listening-only controls.");
    await readingWorkspace.getByRole("button", { name: "Add Reading passage", exact: true }).click();
    await readingWorkspace.getByLabel("Title").fill("E2E Reading Passage");
    const readingBlocks = [
      { type: "heading", text: "The library" },
      { type: "paragraph", text: "Mina visits the library every Saturday to borrow books." },
      { type: "list", items: ["She borrows books.", "She returns them on time."] },
    ];
    await readingWorkspace.getByRole("button", { name: "Add heading", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 1 text").fill(readingBlocks[0].text);
    await readingWorkspace.getByRole("button", { name: "Add paragraph", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 2 text").fill(readingBlocks[1].text);
    await readingWorkspace.getByRole("button", { name: "Add list", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 3 list item 1").fill(readingBlocks[2].items[0]);
    await readingWorkspace.getByRole("button", { name: "Add list item", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 3 list item 2").fill(readingBlocks[2].items[1]);
    await readingWorkspace.getByLabel("Attribution").fill("Synthetic E2E content");
    await readingWorkspace.getByLabel("Content license").fill("Created for isolated automated testing");
    const stimulusSourceUrl = readingWorkspace.getByLabel("Source URL (HTTPS)");
    assert.equal(await stimulusSourceUrl.getAttribute("pattern"), "https://.+", "Shared stimulus source input enforces HTTPS.");
    await stimulusSourceUrl.fill("http://example.test/source");
    assert.equal(await readingWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).isDisabled(), true, "An HTTP source URL cannot be saved.");
    assert.match(await readingWorkspace.getByRole("alert").innerText(), /HTTPS/i, "The source URL message explains the required scheme.");
    await stimulusSourceUrl.fill("");
    assert.equal(await readingWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).isEnabled(), true, "The optional source URL may be blank.");
    const createReadingResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith("/admin/placement-tests/" + testId + "/stimuli") && response.request().method() === "POST",
    { timeout: 15000 });
    await readingWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).click();
    const createReadingResponse = await createReadingResponsePromise;
    assert.equal(createReadingResponse.status(), 201, "Reading passage is created through the admin UI.");
    const createdReadingBody = await createReadingResponse.json();
    const readingStimulusId = createdReadingBody.data.id;
    assert.deepEqual(createdReadingBody.data.reading_content.blocks, readingBlocks, "The authored heading, paragraph and list blocks are preserved on creation.");
    await readingWorkspace.getByText("E2E Reading Passage", { exact: true }).waitFor();

    // A metadata-only edit must not flatten headings or list blocks into paragraphs.
    const readingCard = readingWorkspace.locator("li").filter({ hasText: "E2E Reading Passage" });
    await readingCard.getByRole("button", { name: "Edit", exact: true }).click();
    await readingWorkspace.getByLabel("Title").fill("E2E Reading Passage Revised");
    const updateReadingResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith("/admin/placement-tests/" + testId + "/stimuli/" + readingStimulusId) && response.request().method() === "PUT",
    { timeout: 15000 });
    await readingWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).click();
    const updateReadingResponse = await updateReadingResponsePromise;
    assert.equal(updateReadingResponse.status(), 200, "The Reading stimulus metadata edit is saved.");
    const updatedReadingBody = await updateReadingResponse.json();
    assert.deepEqual(updatedReadingBody.data.reading_content.blocks, readingBlocks, "Editing only the title preserves exact Reading block types, contents and order.");
    await readingWorkspace.getByText("E2E Reading Passage Revised", { exact: true }).waitFor();

    await admin.getByRole("button", { name: "Listening", exact: true }).click();
    const stimulusContexts = admin.locator("[data-placement-stimulus-kind]");
    const renderedStimulusContexts = await stimulusContexts.evaluateAll(elements => elements.map(element => ({
      kind: element.getAttribute("data-placement-stimulus-kind"),
      activeSkill: element.closest("[data-placement-active-skill]")?.getAttribute("data-placement-active-skill") ?? null,
      heading: element.querySelector("h3")?.textContent?.trim() ?? null,
    })));
    console.log("[Placement stimulus context diagnostic]", JSON.stringify(renderedStimulusContexts));
    assert.deepEqual(renderedStimulusContexts, [{ kind: "listening_audio", activeSkill: "listening", heading: "Shared Listening audio" }], `Only one stimulus workspace may exist, and it must match the selected Listening skill: ${JSON.stringify(renderedStimulusContexts)}`);
    const listeningWorkspace = admin.locator('[data-placement-active-skill="listening"] [data-placement-stimulus-kind="listening_audio"]');
    assert.equal(await listeningWorkspace.getByRole("button", { name: "Add Reading passage", exact: true }).count(), 0, "Listening authoring does not show Reading-only controls.");
    await listeningWorkspace.getByRole("button", { name: "Add Listening audio", exact: true }).click();
    await listeningWorkspace.getByLabel("Title").fill("E2E Listening Audio");
    await listeningWorkspace.getByLabel("Private transcript for authorized staff").fill("The library opens at nine in the morning.");
    const audioInput = listeningWorkspace.locator('input[type="file"]');
    const listeningSaveButton = listeningWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true });
    assert.equal(await listeningSaveButton.isEnabled(), false, "A new Listening stimulus cannot be saved without its audio file.");
    await audioInput.setInputFiles({
      name: "placement-e2e.wav",
      mimeType: "audio/wav",
      buffer: wavFixture(),
    });
    assert.equal(await audioInput.evaluate(input => input.files?.length ?? 0), 1, "Listening audio file is attached to the admin form.");
    await listeningWorkspace.getByText("Selected audio: placement-e2e.wav", { exact: true }).waitFor();
    assert.equal(await listeningSaveButton.isEnabled(), false, "Audio alone is insufficient without source attribution and content license.");
    await listeningWorkspace.getByLabel("Attribution").fill("Synthetic E2E audio");
    await listeningWorkspace.getByLabel("Content license").fill("Created for isolated automated testing");
    assert.equal(await listeningSaveButton.isEnabled(), true, "Listening stimulus can be saved after audio and required provenance metadata are provided.");
    const createListeningResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${testId}/stimuli`) && response.request().method() === "POST",
    { timeout: 15000 }).then(response => ({ response })).catch(error => ({ error }));
    const uploadListeningResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.includes(`/admin/placement-tests/${testId}/stimuli/`) && new URL(response.url()).pathname.endsWith("/audio") && response.request().method() === "POST",
    { timeout: 15000 }).then(response => ({ response })).catch(error => ({ error }));
    await listeningSaveButton.click();
    const createListeningOutcome = await createListeningResponsePromise;
    if (createListeningOutcome.error) {
      const alert = listeningWorkspace.getByRole("alert");
      const alertText = await alert.count() ? await alert.innerText() : "No inline validation message was rendered.";
      throw new Error(`Listening stimulus create request was not sent. ${alertText} Form: ${await listeningWorkspace.innerText()}. ${createListeningOutcome.error.message}`);
    }
    const createListeningResponse = createListeningOutcome.response;
    const createListeningBody = await createListeningResponse.text();
    assert.equal(createListeningResponse.status(), 201, `Listening stimulus is created through the admin UI: ${createListeningBody}`);
    const createdListeningPayload = JSON.parse(createListeningBody);
    const createdListeningStimulus = createdListeningPayload.data ?? createdListeningPayload;
    const listeningStimulusId = Number(createdListeningStimulus.id);
    assert.ok(listeningStimulusId > 0, "The first Listening audio stimulus response exposes its persisted ID.");
    const uploadListeningOutcome = await uploadListeningResponsePromise;
    if (uploadListeningOutcome.error) {
      const alert = listeningWorkspace.getByRole("alert");
      const alertText = await alert.count() ? await alert.innerText() : "No inline upload error was rendered.";
      throw new Error(`Listening audio upload request was not sent. ${alertText} Form: ${await listeningWorkspace.innerText()}. ${uploadListeningOutcome.error.message}`);
    }
    const uploadListeningResponse = uploadListeningOutcome.response;
    const uploadListeningBody = await uploadListeningResponse.text();
    assert.equal(uploadListeningResponse.status(), 201, `Listening audio is uploaded through the admin UI: ${uploadListeningBody}`);
    await listeningWorkspace.getByText("E2E Listening Audio", { exact: true }).waitFor();

    // Select a skill first, then add a question already assigned to that skill.
    const questionAuthoring = admin.locator('section[aria-label="Assessment question authoring"]');
    const prompts = [
      "Choose the correct form of the verb.",
      "Choose the word closest in meaning to happy.",
      "Read the passage and choose the correct detail.",
      "Listen to the short recording and choose the correct detail.",
    ];
    for (let index = 0; index < skills.length; index += 1) {
      const skill = ["Grammar", "Vocabulary", "Reading", "Listening"][index];
      await admin.getByRole("button", { name: skill, exact: true }).click();
      await admin.getByLabel("New question task type").selectOption(taskTypes[index]);
      if (skill === "Reading" || skill === "Listening") {
        const stimulusKind = skill === "Reading" ? "reading_passage" : "listening_audio";
        const action = skill === "Reading" ? "Add question for E2E Reading Passage Revised" : "Add question for E2E Listening Audio";
        await admin.locator(`[data-placement-active-skill="${skill.toLowerCase()}"] [data-placement-stimulus-kind="${stimulusKind}"]`)
          .getByRole("button", { name: action, exact: true }).first().click();
        await assertQuestionPromptFocused(admin, `${skill} material card`);
      } else {
        await questionAuthoring.getByRole("button", { name: "+ Add question", exact: true }).click();
      }

      const questionTask = questionAuthoring.getByLabel("Question 1 task type");
      assert.equal(await questionTask.inputValue(), taskTypes[index], "A new question inherits the task chosen before it was added.");
      const expectedSkillTasks = expectedTasksBySkill[skills[index]];
      assert.deepEqual(
        await questionTask.locator("option").evaluateAll(options => options.map(option => option.value)),
        expectedSkillTasks,
        `The ${skills[index]} workspace exposes exactly its supported task families.`,
      );
      const responseFormats = questionAuthoring.getByRole("radiogroup", { name: "Response format" });
      const responseFormatDialogs = [];
      const acceptResponseFormatConfirmation = async dialog => {
        responseFormatDialogs.push({ type: dialog.type(), message: dialog.message() });
        await dialog.accept();
      };
      admin.on("dialog", acceptResponseFormatConfirmation);
      try {
        for (const task of expectedSkillTasks) {
          const expectedLabels = expectedResponseTypesByTask[task].map(type => expectedResponseLabelsByType[type]);
          await questionTask.selectOption(task);
          await admin.waitForFunction(expected => {
            const group = document.querySelector('[role="radiogroup"][aria-label="Response format"]');
            if (!group) return false;
            const labels = Array.from(group.querySelectorAll('button[role="radio"] > span'))
              .map(element => element.textContent?.trim());
            return JSON.stringify(labels) === JSON.stringify(expected);
          }, expectedLabels);
          const actualLabels = await responseFormats.locator('button[role="radio"] > span').evaluateAll(elements => elements.map(element => element.textContent?.trim()));
          assert.deepEqual(actualLabels, expectedLabels, `The ${task} task only offers its supported response editors.`);
        }
      } finally {
        admin.off("dialog", acceptResponseFormatConfirmation);
      }
      // Confirmation behavior is asserted separately below after answer data is authored.
      await questionTask.selectOption(taskTypes[index]);
      const authoringOrderIsCorrect = await questionAuthoring.evaluate(root => {
        const task = root.querySelector('[aria-label="Question 1 task type"]');
        const response = root.querySelector('[role="radiogroup"][aria-label="Response format"]');
        const prompt = Array.from(root.querySelectorAll("label")).find(element => element.textContent?.trim().startsWith("Prompt"))?.querySelector("textarea");
        return Boolean(task && response && prompt
          && (task.compareDocumentPosition(response) & Node.DOCUMENT_POSITION_FOLLOWING)
          && (response.compareDocumentPosition(prompt) & Node.DOCUMENT_POSITION_FOLLOWING));
      });
      assert.equal(authoringOrderIsCorrect, true, "Task and response format are chosen before the question prompt is written.");

      await questionAuthoring.getByLabel("Question 1 CEFR target").selectOption(String(a1.id));
      if (skills[index] === "reading") {
        assert.equal(await questionAuthoring.getByLabel("Question 1 shared stimulus").inputValue(), String(readingStimulusId),
          "Adding a question from a Reading passage card links that question to the selected passage.");
      } else if (skills[index] === "listening") {
        assert.equal(await questionAuthoring.getByLabel("Question 1 shared stimulus").inputValue(), String(listeningStimulusId),
          "Adding a question from a Listening audio card links that question to the selected recording.");
      }
      await questionAuthoring.getByLabel("Prompt").fill(prompts[index]);
      await questionAuthoring.getByLabel("Question 1 option 1").fill("Correct answer");
      await questionAuthoring.getByLabel("Question 1 option 2").fill("Distractor");
      if (index === 0) {
        let cancelledChangeMessage = "";
        admin.once("dialog", async dialog => {
          cancelledChangeMessage = dialog.message();
          await dialog.dismiss();
        });
        await questionTask.selectOption("open_gap_fill");
        assert.match(cancelledChangeMessage, /only the selected response format/i,
          "Changing away from an authored choice item explains that only the selected format is saved.");
        assert.equal(await questionTask.inputValue(), "selected_response",
          "Dismissing the warning cancels the task and response-format change.");
        assert.equal(await responseFormats.getByRole("radio").filter({ hasText: "Single choice" }).getAttribute("aria-checked"), "true",
          "The original response format remains selected after cancellation.");
        assert.equal(await questionAuthoring.getByLabel("Question 1 option 1").inputValue(), "Correct answer",
          "The original option text remains intact after cancellation.");
        assert.equal(await questionAuthoring.getByLabel("Question 1 option 2").inputValue(), "Distractor");

        let acceptedChangeMessage = "";
        admin.once("dialog", async dialog => {
          acceptedChangeMessage = dialog.message();
          await dialog.accept();
        });
        await questionTask.selectOption("open_gap_fill");
        assert.match(acceptedChangeMessage, /save and reopen/i);
        assert.equal(await questionTask.inputValue(), "open_gap_fill");
        assert.equal(await responseFormats.getByRole("radio").filter({ hasText: "Fill in the Blanks" }).getAttribute("aria-checked"), "true");
        const fitbEditorDiagnostics = await questionAuthoring.evaluate(root => ({
          text: (root.textContent ?? "").replace(/\\s+/g, " ").slice(0, 1800),
          blanksGroups: Array.from(root.querySelectorAll('[role="group"][aria-label*="blanks configuration"]')).map(group => ({
            label: group.getAttribute("aria-label"),
            text: (group.textContent ?? "").replace(/\\s+/g, " ").slice(0, 500),
          })),
          inputs: Array.from(root.querySelectorAll("input,textarea")).map(input => ({
            ariaLabel: input.getAttribute("aria-label"),
            label: input.labels?.[0]?.textContent?.trim(),
            value: "value" in input ? input.value : undefined,
          })).slice(-20),
          prompt: root.querySelector('textarea[aria-label="Prompt"]')?.value ?? null,
        }));
        console.log("Placement FITB response editor diagnostics:", JSON.stringify(fitbEditorDiagnostics));
        assert.equal(fitbEditorDiagnostics.prompt, `${prompts[index]} [blank_1]`,
          "Switching back to FITB keeps the latest authored prompt and adds its blank placeholder.");
        assert.equal(fitbEditorDiagnostics.blanksGroups.length, 1,
          "The restored FITB editor contains one configured blank.");
        assert.match(fitbEditorDiagnostics.blanksGroups[0].text, /Blank ID/);
        await questionAuthoring.getByLabel("Blank 1 accepted answer 1").fill("goes");

        let cancelledReturnMessage = "";
        admin.once("dialog", async dialog => {
          cancelledReturnMessage = dialog.message();
          await dialog.dismiss();
        });
        await questionTask.selectOption("selected_response");
        assert.match(cancelledReturnMessage, /answers and settings/i,
          "Returning from a populated blank-response setup also warns before replacing it.");
        assert.equal(await questionTask.inputValue(), "open_gap_fill",
          "Dismissing the second warning leaves the blank-response task intact.");
        assert.equal(await questionAuthoring.getByLabel("Blank 1 accepted answer 1").inputValue(), "goes",
          "The authored blank answer remains intact after cancelling the switch.");

        admin.once("dialog", async dialog => dialog.accept());
        await questionTask.selectOption("selected_response");
        assert.equal(await questionTask.inputValue(), "selected_response");
        assert.equal(await responseFormats.getByRole("radio").filter({ hasText: "Single choice" }).getAttribute("aria-checked"), "true");
        assert.equal(await questionAuthoring.getByLabel("Question 1 option 1").inputValue(), "Correct answer",
          "Returning to the original format within the same authoring session restores its option data.");
        assert.equal(await questionAuthoring.getByLabel("Question 1 option 2").inputValue(), "Distractor");
      }
      if (skills[index] === "reading") {
        await questionAuthoring.getByLabel("Points").fill("0.34");
        assert.equal(await questionAuthoring.getByLabel("Points").inputValue(), "0.34", "The three Reading questions divide one skill point without changing skill weighting.");
      } else if (skills[index] === "listening") {
        await questionAuthoring.getByLabel("Points").fill("0.34");
        assert.equal(await questionAuthoring.getByLabel("Points").inputValue(), "0.34", "The first of three Listening questions starts with one third of the skill point.");
      }
      assert.equal(await admin.locator(`[data-placement-active-skill="${skills[index]}"]`).count(), 1,
        "The selected skill tab is the question's authoritative assessment category.");
      assert.equal(await questionAuthoring.locator('select[aria-label*="assessment category"]').count(), 0,
        "Question metadata does not duplicate the active skill selector.");
    }

    // A single Reading passage can support multiple related questions.
    await admin.getByRole("button", { name: "Reading", exact: true }).click();
    await readingWorkspace.getByRole("button", { name: "Add question for E2E Reading Passage Revised", exact: true }).click();
    await assertQuestionPromptFocused(admin, "Second Reading question for the same passage");
    await questionAuthoring.getByLabel("Question 2 task type").selectOption("read_and_select");
    await questionAuthoring.getByLabel("Question 2 CEFR target").selectOption(String(a1.id));
    assert.equal(await questionAuthoring.getByLabel("Question 2 shared stimulus").inputValue(), String(readingStimulusId),
      "The passage card creates a second question already linked to the same shared passage.");
    await questionAuthoring.getByLabel("Points").fill("0.33");
    await questionAuthoring.getByLabel("Prompt").fill("Which action does Mina take at the library?");
    await questionAuthoring.getByLabel("Question 2 option 1").fill("She borrows books.");
    await questionAuthoring.getByLabel("Question 2 option 2").fill("She buys a new library.");
    await readingWorkspace.getByText("2 linked questions", { exact: true }).waitFor();

    // A second Reading passage creates an independent material/question group.
    await readingWorkspace.getByRole("button", { name: "Add Reading passage", exact: true }).click();
    await readingWorkspace.getByLabel("Title").fill("E2E Reading Passage 2");
    await readingWorkspace.getByRole("button", { name: "Add heading", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 1 text").fill("A day at the museum");
    await readingWorkspace.getByRole("button", { name: "Add paragraph", exact: true }).click();
    await readingWorkspace.getByLabel("Reading block 2 text").fill("Omar visits the museum every Friday. He looks at old maps and paintings.");
    await readingWorkspace.getByLabel("Attribution").fill("Synthetic second E2E reading passage");
    await readingWorkspace.getByLabel("Content license").fill("Created for isolated automated testing");
    const createSecondReadingPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${testId}/stimuli`)
      && response.request().method() === "POST", { timeout: 15000 });
    await readingWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).click();
    const secondReadingResponse = await createSecondReadingPromise;
    assert.equal(secondReadingResponse.status(), 201, "A second independent Reading passage can be added to the same test.");
    const secondReadingBody = await secondReadingResponse.json();
    const secondReadingStimulusId = Number((secondReadingBody.data ?? secondReadingBody).id);
    assert.ok(secondReadingStimulusId > 0 && secondReadingStimulusId !== Number(readingStimulusId),
      "The second Reading passage has its own stimulus identity.");
    assert.deepEqual((secondReadingBody.data ?? secondReadingBody).reading_content.blocks, [
      { type: "heading", text: "A day at the museum" },
      { type: "paragraph", text: "Omar visits the museum every Friday. He looks at old maps and paintings." },
    ], "The second passage preserves its own ordered content blocks.");
    const secondReadingCard = readingWorkspace.locator("li").filter({ hasText: "E2E Reading Passage 2" });
    await secondReadingCard.getByRole("button", { name: "Add question for E2E Reading Passage 2", exact: true }).waitFor({ state: "visible" });
    await secondReadingCard.getByRole("button", { name: "Add question for E2E Reading Passage 2", exact: true }).click();
    await assertQuestionPromptFocused(admin, "Question linked to the second Reading passage");
    await questionAuthoring.getByLabel("Question 3 task type").selectOption("read_and_select");
    await questionAuthoring.getByLabel("Question 3 CEFR target").selectOption(String(a1.id));
    assert.equal(await questionAuthoring.getByLabel("Question 3 shared stimulus").inputValue(), String(secondReadingStimulusId),
      "A question created from the second Reading card links to that passage, not the first.");
    await questionAuthoring.getByLabel("Points").fill("0.33");
    await questionAuthoring.getByLabel("Prompt").fill("Where does Omar go every Friday?");
    await questionAuthoring.getByLabel("Question 3 option 1").fill("The museum.");
    await questionAuthoring.getByLabel("Question 3 option 2").fill("The library.");

    // Two distinct Listening clips may serve two independent question groups.
    await admin.getByRole("button", { name: "Listening", exact: true }).click();
    assert.equal(await listeningWorkspace.getByText("1 linked question", { exact: true }).count(), 1,
      "The first audio card reports the question already attached to it.");
    const firstAudioCard = listeningWorkspace.locator("li").filter({ hasText: "E2E Listening Audio" });
    await firstAudioCard.getByRole("button", { name: "Add question for E2E Listening Audio", exact: true }).click();
    await assertQuestionPromptFocused(admin, "Second question linked to the first Listening recording");
    await questionAuthoring.getByLabel("Question 2 task type").selectOption("listen_and_select");
    await questionAuthoring.getByLabel("Question 2 CEFR target").selectOption(String(a1.id));
    assert.equal(await questionAuthoring.getByLabel("Question 2 shared stimulus").inputValue(), String(listeningStimulusId),
      "A second Listening question created from the same audio card reuses the exact first recording.");
    await questionAuthoring.getByLabel("Points").fill("0.33");
    await questionAuthoring.getByLabel("Prompt").fill("Which place is mentioned in the recording?");
    await questionAuthoring.getByLabel("Question 2 option 1").fill("The library.");
    await questionAuthoring.getByLabel("Question 2 option 2").fill("The airport.");
    await firstAudioCard.getByText("2 linked questions", { exact: true }).waitFor();

    await listeningWorkspace.getByRole("button", { name: "Add Listening audio", exact: true }).click();
    await listeningWorkspace.getByLabel("Title").fill("E2E Listening Audio 2");
    await listeningWorkspace.getByLabel("Private transcript for authorized staff").fill("The museum closes at five in the afternoon.");
    await listeningWorkspace.locator('input[type="file"]').setInputFiles({
      name: "placement-e2e-2.wav", mimeType: "audio/wav", buffer: wavFixture(),
    });
    await listeningWorkspace.getByLabel("Attribution").fill("Synthetic second E2E audio");
    await listeningWorkspace.getByLabel("Content license").fill("Created for isolated automated testing");
    const createSecondAudioPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${testId}/stimuli`)
      && response.request().method() === "POST", { timeout: 15000 });
    const uploadSecondAudioPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.includes(`/admin/placement-tests/${testId}/stimuli/`)
      && new URL(response.url()).pathname.endsWith("/audio")
      && response.request().method() === "POST", { timeout: 15000 });
    await listeningWorkspace.getByRole("button", { name: "Save stimulus and create revision", exact: true }).click();
    const secondAudioResponse = await createSecondAudioPromise;
    assert.equal(secondAudioResponse.status(), 201, "A second independent Listening audio stimulus can be added to the same test.");
    const secondAudioBody = await secondAudioResponse.json();
    const secondListeningStimulusId = Number((secondAudioBody.data ?? secondAudioBody).id);
    assert.ok(secondListeningStimulusId > 0 && secondListeningStimulusId !== listeningStimulusId,
      "The second audio has its own stimulus identity.");
    assert.equal((await uploadSecondAudioPromise).status(), 201, "The second audio file is stored as private media.");
    await listeningWorkspace.getByText("E2E Listening Audio 2", { exact: true }).waitFor();
    assert.equal(await listeningWorkspace.getByText("No questions linked yet", { exact: true }).count(), 1,
      "A newly created audio card starts with no linked questions.");
    await listeningWorkspace.getByRole("button", { name: "Add question for E2E Listening Audio 2", exact: true }).click();
    await assertQuestionPromptFocused(admin, "Question linked to the second Listening recording");
    await questionAuthoring.getByLabel("Question 3 task type").selectOption("listen_and_select");
    await questionAuthoring.getByLabel("Question 3 CEFR target").selectOption(String(a1.id));
    assert.equal(await questionAuthoring.getByLabel("Question 3 shared stimulus").inputValue(), String(secondListeningStimulusId),
      "A question created from the second audio card links to that second recording, not the first.");
    await questionAuthoring.getByLabel("Points").fill("0.33");
    await questionAuthoring.getByLabel("Prompt").fill("When does the museum close?");
    await questionAuthoring.getByLabel("Question 3 option 1").fill("At five in the afternoon.");
    await questionAuthoring.getByLabel("Question 3 option 2").fill("At nine in the morning.");

    // Capture the skill-first authoring workspace at desktop and mobile widths.
    await admin.setViewportSize({ width: 1440, height: 1000 });
    await admin.screenshot({ path: "playwright-placement-lifecycle-skill-authoring-desktop.png", fullPage: true });
    await admin.setViewportSize({ width: 390, height: 844 });
    const skillBuilderMobile = await admin.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(skillBuilderMobile.overflow, false, `Skill-first builder has no mobile horizontal overflow: ${JSON.stringify(skillBuilderMobile)}`);
    await admin.screenshot({ path: "playwright-placement-lifecycle-skill-authoring-mobile.png", fullPage: true });
    await admin.setViewportSize({ width: 1440, height: 1000 });
    await admin.getByRole("button", { name: "Blueprint & placement outcome", exact: true }).click();
    // Generate exact Blueprint v2 cells from the authored questions, then inspect the derived counts.
    const blueprint = admin.locator('section[aria-labelledby="blueprint-heading"]');
    await blueprint.getByRole("button", { name: "Generate from questions", exact: true }).click();
    assert.equal(await blueprint.getByLabel("Exact count").count(), skills.length, "The Blueprint generator creates one cell for each distinct authored task/skill combination.");
    assert.deepEqual(
      await blueprint.getByLabel("Exact count").evaluateAll(inputs => inputs.map(input => input.value)),
      skills.map(skill => skill === "reading" || skill === "listening" ? "3" : "1"),
      "Each Blueprint cell counts all questions by skill/task/format/policy across shared passage and audio groups.",
    );

    const saveRevisionPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/admin/placement-tests/${testId}`) && response.request().method() === "PUT",
    { timeout: 15000 });
    await admin.getByRole("button", { name: "Save draft", exact: true }).click();
    const saveRevisionResponse = await saveRevisionPromise;
    assert.equal(saveRevisionResponse.status(), 200, `Admin UI saves the four-skill Blueprint and authored questions: ${await saveRevisionResponse.text()}`);

    const refreshed = await api(admin, `${center}/admin/placement-tests/${testId}`);
    assert.equal(refreshed.status, 200, "Admin can reload the completed draft from the server.");
    const refreshedTest = refreshed.body.data ?? refreshed.body;
    assert.equal(refreshedTest.questions.length, 8, "All eight authored questions are persisted.");
    const expectedQuestionSkills = ["grammar", "vocabulary", "reading", "reading", "reading", "listening", "listening", "listening"];
    const expectedQuestionTasks = [taskTypes[0], taskTypes[1], "read_and_select", "read_and_select", "read_and_select", "listen_and_select", "listen_and_select", "listen_and_select"];
    assert.deepEqual(refreshedTest.questions.map(question => question.assessment_skill), expectedQuestionSkills, "All eight questions retain their explicit skill categories and skill-first ordering.");
    assert.deepEqual(refreshedTest.questions.map(question => question.placement_task_type), expectedQuestionTasks, "Each question's exact task family is persisted.");
    assert.deepEqual(refreshedTest.questions.map(question => question.target_cefr_level_template_id), Array.from({ length: 8 }, () => a1.id), "Each question's CEFR target is persisted.");
    assert.deepEqual(refreshedTest.questions.map(question => Number(question.points)), [1, 1, 0.34, 0.33, 0.33, 0.34, 0.33, 0.33], "Question weights preserve one point per skill across three Reading and three Listening questions.");
    assert.equal(refreshedTest.questions.reduce((total, question) => total + Number(question.points), 0), 4, "The eight-question form preserves four equally weighted skill points.");
    const readingStimulusIds = refreshedTest.questions.slice(2, 5).map(question => Number(question.placement_stimulus_id));
    assert.deepEqual(readingStimulusIds, [Number(readingStimulusId), Number(readingStimulusId), secondReadingStimulusId],
      "Two Reading questions share the first passage and the third uses the second passage.");
    const listeningStimulusIds = refreshedTest.questions.slice(5, 8).map(question => Number(question.placement_stimulus_id));
    assert.deepEqual(listeningStimulusIds, [listeningStimulusId, listeningStimulusId, secondListeningStimulusId],
      "Two Listening questions share the first recording while the third question uses the second recording.");
    const refreshedStimuliResponse = await api(admin, `${center}/admin/placement-tests/${testId}/stimuli`);
    assert.equal(refreshedStimuliResponse.status, 200, "All shared materials can be reloaded after saving the draft.");
    const refreshedStimuli = refreshedStimuliResponse.body.data ?? refreshedStimuliResponse.body;
    const persistedReadingStimuli = refreshedStimuli.filter(stimulus => stimulus.kind === "reading_passage");
    assert.deepEqual(persistedReadingStimuli.map(stimulus => Number(stimulus.id)).sort((a, b) => a - b),
      [Number(readingStimulusId), secondReadingStimulusId].sort((a, b) => a - b),
      "Reopening the draft returns both independently saved Reading passages.");
    const persistedListeningStimuli = refreshedStimuli.filter(stimulus => stimulus.kind === "listening_audio");
    assert.deepEqual(persistedListeningStimuli.map(stimulus => Number(stimulus.id)).sort((a, b) => a - b),
      [listeningStimulusId, secondListeningStimulusId].sort((a, b) => a - b),
      "Reopening the draft returns both independent Listening recordings.");
    assert.equal(persistedListeningStimuli.find(stimulus => Number(stimulus.id) === listeningStimulusId)?.media_asset?.original_filename,
      "placement-e2e.wav", "The first Listening recording survives save and reload.");
    assert.equal(persistedListeningStimuli.find(stimulus => Number(stimulus.id) === secondListeningStimulusId)?.media_asset?.original_filename,
      "placement-e2e-2.wav", "The second Listening recording survives save and reload.");
    assert.deepEqual(persistedReadingStimuli.find(stimulus => Number(stimulus.id) === secondReadingStimulusId)?.reading_content?.blocks, [
      { type: "heading", text: "A day at the museum" },
      { type: "paragraph", text: "Omar visits the museum every Friday. He looks at old maps and paintings." },
    ], "The second Reading passage content survives a save-and-reload cycle.");
    assert.deepEqual(refreshedTest.blueprint.cells.map(cell => cell.skill), skills, "Blueprint cells retain one grouped distribution cell per skill.");
    assert.equal(refreshedTest.scoring_rules?.bands?.length, 2, `Both score bands persist after the admin saves the draft: ${JSON.stringify(refreshedTest.scoring_rules)}`);
    const revisionId = Number(refreshedTest.draft_revision.id);
    assert.ok(revisionId > 0, "Latest draft revision is available for approval.");

    // Capture the actual builder at desktop and mobile widths before review.
    await admin.setViewportSize({ width: 1440, height: 1000 });
    const builderDesktopLayout = await admin.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
    }));
    assert.ok(builderDesktopLayout.viewportWidth >= 1200, "Builder desktop evidence uses a desktop viewport.");
    assert.ok(builderDesktopLayout.documentWidth <= builderDesktopLayout.viewportWidth + 1, "Builder has no desktop horizontal overflow.");
    await admin.screenshot({ path: "playwright-placement-lifecycle-admin-builder-desktop.png", fullPage: true });
    await admin.setViewportSize({ width: 390, height: 844 });
    const builderMobileLayout = await admin.evaluate(() => {
      const viewportWidth = document.documentElement.clientWidth;
      const documentWidth = document.documentElement.scrollWidth;
      const overflowCandidates = Array.from(document.querySelectorAll("body *"))
        .map(element => {
          const rect = element.getBoundingClientRect();
          const style = window.getComputedStyle(element);
          return {
            tag: element.tagName.toLowerCase(),
            id: element.id || null,
            className: typeof element.className === "string" ? element.className : element.getAttribute("class"),
            left: Math.round(rect.left),
            right: Math.round(rect.right),
            width: Math.round(rect.width),
            scrollWidth: element.scrollWidth,
            clientWidth: element.clientWidth,
            overflowX: style.overflowX,
            text: (element.textContent || "").trim().replace(/\s+/g, " ").slice(0, 90),
          };
        })
        .filter(element => element.right > viewportWidth + 1 || element.left < -1)
        .sort((left, right) => right.right - left.right)
        .slice(0, 15);
      return { viewportWidth, documentWidth, overflowCandidates };
    });
    await admin.screenshot({ path: "playwright-placement-lifecycle-admin-builder-mobile.png", fullPage: true });
    assert.equal(builderMobileLayout.viewportWidth, 390, "Builder mobile evidence uses a 390px viewport.");
    assert.ok(
      builderMobileLayout.documentWidth <= builderMobileLayout.viewportWidth + 1,
      `Builder has no mobile horizontal overflow. Candidates: ${JSON.stringify(builderMobileLayout.overflowCandidates)}`,
    );
    await admin.setViewportSize({ width: 1440, height: 1000 });

    await admin.goto(directoryUrl, { waitUntil: "networkidle" });
    await admin.getByRole("heading", { name: "Placement tests", level: 1 }).waitFor();
    await admin.getByText("E2E Four-Skill Placement Lifecycle", { exact: true }).waitFor();
    await admin.screenshot({ path: "playwright-placement-lifecycle-admin-desktop.png", fullPage: true });

    const reviewerContext = await browser.newContext();
    const reviewer = await reviewerContext.newPage();
    await login(reviewer, fixture.reviewerEmail, fixture.reviewerPassword);
    const secondReviewerContext = await browser.newContext();
    const secondReviewer = await secondReviewerContext.newPage();
    await login(secondReviewer, fixture.secondReviewerEmail, fixture.secondReviewerPassword);

    const reviewerMe = await api(reviewer, "/api/auth/me");
    assert.equal(reviewerMe.status, 200, "Independent reviewer can load their authenticated identity.");
    const reviewerCenter = (reviewerMe.body.user?.centers ?? []).find(centerRecord => centerRecord.slug === fixture.centerSlug);
    assert.ok(reviewerCenter?.roles?.some(role => role.key === "assessment_reviewer"), "Reviewer fixture grants the assessment_reviewer role in the active center.");
    const reviewerTest = await api(reviewer, `${center}/admin/placement-tests/${testId}`);
    assert.equal(reviewerTest.status, 200, "Independent reviewer can load the draft placement test.");
    assert.equal(reviewerTest.body.data?.draft_revision?.id, revisionId, "Reviewer receives the exact pending draft revision.");
    assert.equal(reviewerTest.body.data?.draft_revision?.approved_at, null, "The draft remains unapproved until the independent reviewer acts.");
    assert.equal(reviewerTest.body.data?.scoring_rules?.bands?.length, 2, `Reviewer API returns both score bands from the current draft revision: ${JSON.stringify(reviewerTest.body.data?.scoring_rules)}`);

    const authorApprovalAttempt = await api(admin, `${center}/admin/placement-tests/${testId}/revisions/${revisionId}/approve`, "POST", {});
    assert.equal(authorApprovalAttempt.status, 403, "A center admin without the independent reviewer role cannot approve the draft.");
    const prematurePublishAttempt = await api(admin, `${center}/admin/placement-tests/${testId}/publish`, "POST", {});
    assert.equal(prematurePublishAttempt.status, 409, "A draft cannot be published before its exact revision is approved.");

    await reviewer.goto(directoryUrl, { waitUntil: "networkidle" });
    await reviewer.getByText("E2E Four-Skill Placement Lifecycle", { exact: true }).click();
    await reviewer.getByRole("button", { name: "1. Details", exact: true }).click();
    const reviewerBandSection = reviewer.locator('section[aria-labelledby="score-band-heading"]');
    // The editor is selected before its detail request resolves. Wait for the
    // second persisted band rather than treating the initial one-row state as loaded.
    await reviewerBandSection.getByLabel("Minimum %").nth(1).waitFor({ state: "visible" });
    assert.equal(await reviewerBandSection.getByLabel("Minimum %").count(), 2, "Reviewer editor renders both persisted score bands.");
    await reviewer.getByRole("button", { name: "Blueprint & placement outcome", exact: true }).click();
    const approveButton = reviewer.getByRole("button", { name: "Approve this draft revision", exact: true });
    const readinessText = await reviewer.locator("aside").filter({ hasText: "Publication readiness" }).innerText();
    assert.equal(await approveButton.isEnabled(), true, `Approval must be enabled only after all readiness checks pass. Current readiness:\n${readinessText}`);
    const approvePromise = reviewer.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/revisions/${revisionId}/approve`) && response.request().method() === "POST",
    { timeout: 15000 });
    await approveButton.focus();
    await reviewer.keyboard.press("Enter");
    const approveResponse = await approvePromise;
    assert.equal(approveResponse.status(), 200, `Independent reviewer approves revision through the admin UI: ${await approveResponse.text()}`);

    await admin.goto(directoryUrl, { waitUntil: "networkidle" });
    await admin.getByText("E2E Four-Skill Placement Lifecycle", { exact: true }).click();
    const publishButton = admin.getByRole("button", { name: "Publish test", exact: true });
    const publicationReadinessPanel = admin.locator("aside details").filter({ hasText: "Publication readiness" });
    await publicationReadinessPanel.locator("summary").click();
    await admin.getByText("Approved by authorized reviewer", { exact: false }).waitFor({ state: "visible" });
    await admin.getByRole("button", { name: "Blueprint & placement outcome", exact: true }).click();
    await admin.waitForFunction(() => {
      const button = Array.from(document.querySelectorAll("button")).find(candidate => candidate.textContent?.trim() === "Publish test");
      return Boolean(button && !button.disabled);
    }, null, { timeout: 15000 }).catch(() => undefined);
    const publicationReadiness = await admin.locator("aside").filter({ hasText: "Publication readiness" }).innerText();
    console.log("Admin publication readiness after reloading the approved draft:", publicationReadiness);
    assert.equal(await publishButton.isEnabled(), true, `Admin can publish after reference data and reviewer approval load. Current readiness:\n${publicationReadiness}`);
    await admin.screenshot({ path: "playwright-placement-lifecycle-admin-approved-desktop.png", fullPage: true });
    await assertTextContrast(publishButton, "Admin publish action");
    const publishPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/publish`) && response.request().method() === "POST",
    { timeout: 15000 });
    await publishButton.focus();
    await admin.keyboard.press("Enter");
    const publishResponse = await publishPromise;
    assert.equal(publishResponse.status(), 200, `Center admin publishes approved test through the admin UI: ${await publishResponse.text()}`);
    const publishBody = await publishResponse.json();
    assert.equal((publishBody.data ?? publishBody).status, "published", "Published test is persisted as published.");

    const pilotCreated = await api(admin, `${center}/admin/placement-tests/${testId}/pilot-runs`, "POST", {
      revision_id: revisionId, name: "E2E controlled four-skill pilot",
      purpose: "Verify attempt exposure, scoring and item analysis on isolated synthetic candidates.",
      target_population_notes: "Synthetic test-only cohort; not representative of a real CEFR population.",
    });
    assert.equal(pilotCreated.status, 201, `Controlled pilot run created: ${JSON.stringify(pilotCreated.body)}`);
    const pilotRunId = Number((pilotCreated.body.data ?? pilotCreated.body).id);
    const itemIds = (refreshed.body.data ?? refreshed.body).questions.map(question => Number(question.id));
    const checklist = {
      target_alignment: "satisfied", objective_alignment: "satisfied", linguistic_clarity: "satisfied",
      answer_key: "satisfied", distractors: "satisfied", fairness_accessibility: "satisfied",
      stimulus_rights_quality: "satisfied",
    };
    for (const questionId of itemIds) {
      for (const [reviewerPage, reviewerName] of [[reviewer, "reviewer-one"], [secondReviewer, "reviewer-two"]]) {
        const itemReview = await api(reviewerPage, `${center}/admin/placement-tests/${testId}/revisions/${revisionId}/item-reviews`, "POST", {
          question_id: questionId, stage: "pre_pilot", round: 1, decision: "approved_for_pilot",
          note: `Independent E2E pre-pilot review by ${reviewerName}.`, checklist,
        });
        assert.equal(itemReview.status, 201, `Question ${questionId} receives independent pre-pilot approval: ${JSON.stringify(itemReview.body)}`);
      }
    }
    const openPilot = await api(admin, `${center}/admin/placement-pilots/${pilotRunId}`, "PATCH", { status: "open" });
    assert.equal(openPilot.status, 200, `Pilot opens after two independent approvals per item: ${JSON.stringify(openPilot.body)}`);

    const studentAdminUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/students/${fixture.studentProfileId}/placement-tests`;
    const studentAdminResponse = await admin.goto(studentAdminUrl, { waitUntil: "networkidle" });
    assert.equal(studentAdminResponse.status(), 200, "Admin student placement assignment page loads.");
    const assignPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/assignments`) && response.request().method() === "POST",
    { timeout: 15000 });
    await admin.getByLabel("Student maximum attempts").fill("3");
    await admin.getByLabel("Student access starts at").fill("2020-01-01T00:00");
    await admin.getByLabel("Student access ends at").fill("2035-01-01T00:00");
    const assignButton = admin.getByRole("button", { name: "Grant access to E2E Four-Skill Placement Lifecycle", exact: true });
    await assignButton.focus();
    await admin.keyboard.press("Enter");
    const assignResponse = await assignPromise;
    assert.equal(assignResponse.status(), 201, `Admin assigns the test through the student workspace: ${await assignResponse.text()}`);
    const assignBody = await assignResponse.json();
    const assignmentId = Number((assignBody.data ?? assignBody).id);
    assert.ok(assignmentId > 0, "Primary student assignment is persisted.");
    const accessDashboardUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-tests/${testId}/assignments`;
    const accessDashboardResponse = await admin.goto(accessDashboardUrl, { waitUntil: "networkidle" });
    assert.equal(accessDashboardResponse.status(), 200, "Student access dashboard route loads.");
    await admin.getByRole("heading", { name: "Student exam access", exact: true }).waitFor();
    await admin.getByText("Time limit per attempt:", { exact: false }).waitFor();
    assert.equal(await admin.getByTestId("placement-assignment-row").count(), 1, "The existing assigned student appears in the access registry.");
    await admin.locator(`[data-student-profile-id="${fixture.incompleteStudentProfileId}"]`).check();
    await admin.getByLabel("Group maximum attempts").fill("2");
    await admin.getByLabel("Group access starts at").fill("2020-01-01T00:00");
    await admin.getByLabel("Group access ends at").fill("2035-01-01T00:00");
    const bulkAssignPromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/assignments/bulk`) && response.request().method() === "POST",
    { timeout: 15000 });
    await admin.getByRole("button", { name: "Grant access to 1 student(s)", exact: true }).click();
    const bulkAssignResponse = await bulkAssignPromise;
    assert.equal(bulkAssignResponse.status(), 200, `Admin grants access to a selected student: ${await bulkAssignResponse.text()}`);
    const bulkAssignBody = await bulkAssignResponse.json();
    assert.equal(bulkAssignBody.data.created_count, 1, "Bulk access assignment reports the newly assigned student.");
    await admin.getByTestId("placement-assignment-row").nth(1).waitFor();
    const assignmentRoster = await api(admin, `${center}/admin/placement-tests/${testId}/assignments`);
    assert.equal(assignmentRoster.status, 200, "The access registry API is available after bulk assignment.");
    assert.equal(assignmentRoster.body.data.length, 2, "Both eligible students are listed in the access registry.");
    const incompleteAssignment = assignmentRoster.body.data.find(item => item.student_profile_id === fixture.incompleteStudentProfileId);
    const incompleteAssignmentId = Number(incompleteAssignment?.id);
    assert.ok(incompleteAssignmentId > 0, "Incomplete-pilot candidate assignment is persisted.");

    const incompleteRow = admin.locator(`[data-assignment-id="${incompleteAssignmentId}"]`);
    await incompleteRow.getByRole("button", { name: "Edit access", exact: true }).click();
    await incompleteRow.locator('input[type="number"]').fill("4");
    await incompleteRow.locator('input[type="datetime-local"]').nth(0).fill("2020-01-01T00:00");
    await incompleteRow.locator('input[type="datetime-local"]').nth(1).fill("2035-01-01T00:00");
    const editResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/assignments/${incompleteAssignmentId}`) && response.request().method() === "PATCH",
    { timeout: 15000 });
    await incompleteRow.getByRole("button", { name: "Save / restore", exact: true }).click();
    const editResponse = await editResponsePromise;
    assert.equal(editResponse.status(), 200, `Admin can edit access for one student: ${await editResponse.text()}`);
    assert.equal((await editResponse.json()).data.max_attempts, 4, "The individual attempt limit is updated.");

    const revokeResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/assignments/${incompleteAssignmentId}/revoke`) && response.request().method() === "POST",
    { timeout: 15000 });
    admin.once("dialog", dialog => dialog.accept());
    await incompleteRow.getByRole("button", { name: "Revoke", exact: true }).click();
    const revokeResponse = await revokeResponsePromise;
    assert.equal(revokeResponse.status(), 200, `Admin can revoke one student's access: ${await revokeResponse.text()}`);
    assert.equal((await revokeResponse.json()).data.access_status, "revoked", "The assignment is marked revoked.");

    await incompleteRow.getByRole("button", { name: "Edit / regrant", exact: true }).click();
    await incompleteRow.locator('input[type="number"]').fill("5");
    await incompleteRow.locator('input[type="datetime-local"]').nth(0).fill("2020-01-01T00:00");
    await incompleteRow.locator('input[type="datetime-local"]').nth(1).fill("2035-01-01T00:00");
    const regrantResponsePromise = admin.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/${testId}/assignments/${incompleteAssignmentId}`) && response.request().method() === "PATCH",
    { timeout: 15000 });
    await incompleteRow.getByRole("button", { name: "Save / restore", exact: true }).click();
    const regrantResponse = await regrantResponsePromise;
    assert.equal(regrantResponse.status(), 200, `Admin can restore access for one student: ${await regrantResponse.text()}`);
    const regrantBody = await regrantResponse.json();
    assert.equal(regrantBody.data.access_status, "available", "The regranted assignment is active again.");
    assert.equal(regrantBody.data.max_attempts, 5, "The regranted policy replaces only this student's prior settings.");

    const linkAssignment = await api(admin, `${center}/admin/placement-pilots/${pilotRunId}/assignments`, "POST", { assignment_ids: [assignmentId, incompleteAssignmentId] });
    assert.equal(linkAssignment.status, 200, `Both assignments are linked to the pinned pilot revision: ${JSON.stringify(linkAssignment.body)}`);
    assert.equal((linkAssignment.body.data ?? linkAssignment.body).linked_count, 2, "Two isolated candidates are linked to the pilot.");

    const studentContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const student = await studentContext.newPage();
    const audioAccessResponses = [];
    student.on("response", response => {
      try {
        const responsePath = new URL(response.url()).pathname;
        if (listeningStimulusIds.some(stimulusId => responsePath.endsWith(`/stimuli/${stimulusId}/access`))) audioAccessResponses.push(response);
      } catch {
        // Ignore non-URL or browser-internal response entries.
      }
    });
    await login(student, fixture.studentEmail, fixture.studentPassword);
    const playerUrl = `${BASE_URL}/my-learning/placement-tests/${assignmentId}?center=${encodeURIComponent(fixture.centerSlug)}`;
    const playerResponse = await student.goto(playerUrl, { waitUntil: "networkidle" });
    assert.equal(playerResponse.status(), 200, "Student placement player route loads.");
    await student.getByRole("heading", { name: "E2E Four-Skill Placement Lifecycle", level: 1 }).waitFor();
    await student.getByTestId("placement-exam-rules").waitFor({ state: "visible" });
    assert.match(await student.getByTestId("placement-time-limit").innerText(), /1 hour/i,
      "The student sees the configured time limit before starting.");
    assert.match(await student.getByTestId("placement-availability").innerText(), /Any time after assignment/i,
      "The student sees the configured availability policy before starting.");
    assert.match(await student.getByTestId("placement-attempts-remaining").innerText(), /3\s*\/\s*3/,
      "The student sees the remaining and total attempt count before starting.");
    await student.screenshot({ path: "playwright-placement-lifecycle-student-intro.png", fullPage: true });
    const overflow = await student.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(overflow, false, "Student placement intro has no horizontal overflow.");

    const startAttemptButton = student.getByRole("button", { name: "Start or resume attempt" });
    const attemptStartResponsePromise = student.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith("/placement-tests/assignments/" + assignmentId + "/attempts")
      && response.request().method() === "POST",
    { timeout: 15000 });
    await startAttemptButton.focus();
    await student.keyboard.press("Enter");
    const attemptStartResponse = await attemptStartResponsePromise;
    assert.equal(attemptStartResponse.status(), 201, "Student attempt starts successfully.");
    await student.getByRole("timer").waitFor({ state: "visible" });
    const attemptStartBody = await attemptStartResponse.json();
    const attemptStartPayload = attemptStartBody.data ?? attemptStartBody;
    console.log("[Placement attempt stimulus payload]", JSON.stringify({
      questions: (attemptStartPayload.questions ?? []).map(question => ({
        id: question.id,
        skill: question.assessment_skill,
        stimulus_id: question.placement_stimulus_id,
      })),
      stimuli: (attemptStartPayload.stimuli ?? []).map(stimulus => ({
        id: stimulus.id,
        kind: stimulus.kind,
        title: stimulus.title,
        reading_block_count: stimulus.reading_content?.blocks?.length ?? 0,
        access_route: stimulus.access_route ?? null,
      })),
    }));
    const attemptReadingQuestions = attemptStartPayload.questions?.slice(2, 5) ?? [];
    assert.deepEqual(attemptReadingQuestions.map(question => Number(question.placement_stimulus_id)), readingStimulusIds,
      "A student's published attempt preserves the exact passage-to-question relationships.");
    const attemptReadingStimuli = (attemptStartPayload.stimuli ?? []).filter(stimulus => stimulus.kind === "reading_passage");
    assert.ok(attemptReadingStimuli.some(stimulus => Number(stimulus.id) === Number(readingStimulusId)
      && stimulus.title === "E2E Reading Passage Revised" && stimulus.reading_content?.blocks?.length === 3),
      "The published attempt includes the first complete Reading passage snapshot.");
    assert.ok(attemptReadingStimuli.some(stimulus => Number(stimulus.id) === secondReadingStimulusId
      && stimulus.title === "E2E Reading Passage 2" && stimulus.reading_content?.blocks?.length === 2),
      "The published attempt includes the second independent Reading passage snapshot.");
    const attemptListeningQuestions = attemptStartPayload.questions?.slice(5, 8) ?? [];
    const attemptListeningStimuli = (attemptStartPayload.stimuli ?? []).filter(stimulus => stimulus.kind === "listening_audio");
    assert.deepEqual(attemptListeningQuestions.map(question => Number(question.placement_stimulus_id)), listeningStimulusIds,
      "The student attempt keeps each Listening question linked to its selected audio, including the shared first recording.");
    assert.deepEqual(attemptListeningStimuli.map(stimulus => Number(stimulus.id)).sort((a, b) => a - b),
      [listeningStimulusId, secondListeningStimulusId].sort((a, b) => a - b),
      "The published revision snapshot includes both distinct Listening audio assets.");
    assert.ok(attemptListeningStimuli.every(stimulus => typeof stimulus.access_route === "string" && stimulus.access_route.length > 0),
      "Each Listening audio asset receives its own authorized student access route.");
    const firstResponse = student.locator('input[type="radio"][data-option-id]').first();
    await firstResponse.waitFor({ state: "visible" });
    await firstResponse.focus();
    await student.keyboard.press("Space");
    assert.equal(await firstResponse.isChecked(), true, "Student can select an answer using the keyboard.");
    const nextQuestionButton = student.getByRole("button", { name: "Next" });
    await nextQuestionButton.focus();
    await student.keyboard.press("Enter");
    await student.getByText("Question 2 of 8").waitFor({ state: "visible" });
    await student.reload({ waitUntil: "networkidle" });
    await student.getByRole("button", { name: "Start or resume attempt" }).click();
    assert.equal(await student.locator('input[type="radio"][data-option-id]').first().isChecked(), true, "Saved response is restored when the student resumes after reload.");

    for (let index = 0; index < 8; index += 1) {
      await student.getByText(`Question ${index + 1} of 8`, { exact: true }).waitFor({ state: "visible" });
      const firstOption = student.locator('input[type="radio"][data-option-id]').first();
      await firstOption.check();
      assert.equal(await firstOption.isChecked(), true, `The first response is selected for question ${index + 1}.`);
      const labelledControls = await student.locator('input[type="radio"][data-option-id]').evaluateAll(nodes => nodes.length > 0 && nodes.every(node => Boolean(node.getAttribute("aria-label")?.trim())));
      assert.equal(labelledControls, true, "Student response controls expose accessible names.");
      if (index === 2 || index === 3) {
        const reading = student.locator('section[aria-label="Reading passage"]');
        await reading.getByRole("heading", { name: "E2E Reading Passage Revised", level: 2 }).waitFor({ state: "visible" });
        await reading.getByRole("heading", { name: "The library", level: 3 }).waitFor({ state: "visible" });
        assert.equal(await reading.getByText("Mina visits the library every Saturday to borrow books.", { exact: true }).count(), 1, "The first passage is displayed for both questions linked to it.");
        assert.equal(await student.getByText("The library opens at nine in the morning.", { exact: true }).count(), 0, "The private Listening transcript is never shown to the student.");
      }
      if (index === 4) {
        const reading = student.locator('section[aria-label="Reading passage"]');
        await reading.getByRole("heading", { name: "E2E Reading Passage 2", level: 2 }).waitFor({ state: "visible" });
        await reading.getByRole("heading", { name: "A day at the museum", level: 3 }).waitFor({ state: "visible" });
        await reading.getByText("Omar visits the museum every Friday. He looks at old maps and paintings.", { exact: true }).waitFor({ state: "visible" });
      }
      if (index === 5 || index === 6 || index === 7) {
        const expectedStimulusId = listeningStimulusIds[index - 5];
        const expectedAudioTitle = index < 7 ? "E2E Listening Audio" : "E2E Listening Audio 2";
        const audio = student.locator(`audio[aria-label="${expectedAudioTitle}"]`);
        await audio.waitFor({ state: "visible", timeout: 10000 });
        await audio.evaluate(element => element.load());
        await student.waitForFunction(title => {
          const element = document.querySelector(`audio[aria-label="${title}"]`);
          return Boolean(element && element.readyState >= 1 && Number.isFinite(element.duration) && element.duration > 0);
        }, expectedAudioTitle, { timeout: 10000 });
        const playbackState = await audio.evaluate(element => ({
          paused: element.paused,
          autoplay: element.hasAttribute("autoplay"),
          source: element.currentSrc,
        }));
        assert.equal(playbackState.paused, true, `${expectedAudioTitle} never starts automatically when the student changes questions.`);
        assert.equal(playbackState.autoplay, false, "Listening playback requires an explicit student action.");
        assert.ok(playbackState.source, `${expectedAudioTitle} has a playable source for stimulus ${expectedStimulusId}.`);
      }
      if (index < 7) {
        await student.getByRole("button", { name: "Next" }).click();
        await student.getByText(`Question ${index + 2} of 8`, { exact: true }).waitFor({ state: "visible" });
      }
    }
    await student.getByRole("button", { name: "Previous" }).click();
    await student.getByText("Question 7 of 8", { exact: true }).waitFor({ state: "visible" });
    const firstAudioOnPreviousQuestion = student.locator('audio[aria-label="E2E Listening Audio"]');
    await firstAudioOnPreviousQuestion.waitFor({ state: "visible" });
    assert.equal(await firstAudioOnPreviousQuestion.evaluate(element => element.paused), true, "Navigating back to the first Listening question does not autoplay its recording.");
    assert.equal(await student.locator('input[type="radio"][data-option-id]').first().isChecked(), true, "The saved answer remains selected when navigating back to a question sharing the same audio.");
    await student.getByRole("button", { name: "Next" }).click();
    await student.getByText("Question 8 of 8", { exact: true }).waitFor({ state: "visible" });
    const secondAudioOnNextQuestion = student.locator('audio[aria-label="E2E Listening Audio 2"]');
    await secondAudioOnNextQuestion.waitFor({ state: "visible" });
    await secondAudioOnNextQuestion.evaluate(element => element.load());
    await student.waitForFunction(title => {
      const element = document.querySelector(`audio[aria-label="${title}"]`);
      return Boolean(element && element.readyState >= 1 && Number.isFinite(element.duration) && element.duration > 0);
    }, "E2E Listening Audio 2", { timeout: 10000 });
    const secondAudioReturnState = await secondAudioOnNextQuestion.evaluate(element => ({
      paused: element.paused,
      source: element.getAttribute("src"),
      autoplay: element.hasAttribute("autoplay"),
    }));
    assert.equal(secondAudioReturnState.paused, true, "Navigating back to the second audio question does not autoplay its distinct recording.");
    assert.equal(secondAudioReturnState.autoplay, false, "The revisited recording still requires an explicit student action.");
    assert.ok(secondAudioReturnState.source, "The second recording retains its authorized playable source when revisiting its question.");
    const accessCountsByStimulus = Object.fromEntries(listeningStimulusIds.map(stimulusId => [
      stimulusId,
      audioAccessResponses.filter(response => new URL(response.url()).pathname.endsWith(`/stimuli/${stimulusId}/access`)).length,
    ]));
    assert.ok(listeningStimulusIds.every(stimulusId => accessCountsByStimulus[stimulusId] >= 1),
      `Each distinct Listening recording receives at least one successful authorized access response; re-navigation may reuse its still-valid signed URL: ${JSON.stringify(accessCountsByStimulus)}.`);
    const audioAccessPayloads = await Promise.all(audioAccessResponses.map(async response => ({
      status: response.status(),
      body: await response.json(),
    })));
    assert.ok(audioAccessPayloads.every(item => item.status === 200), "Every Listening question receives a successful authorized audio-access response for its assigned recording.");
    assert.ok(audioAccessPayloads.every(item => {
      const payload = item.body.data ?? item.body;
      return typeof payload.url === "string" && payload.url.length > 0
        && typeof payload.expires_at === "string" && Number.isFinite(Date.parse(payload.expires_at));
    }), "Each independent audio asset returns only a playable URL and an expiry timestamp.");
    assert.ok(audioAccessPayloads.every(item => !JSON.stringify(item.body).includes("storage_key")), "Private storage keys are never returned in audio access payloads.");

    const progressName = await student.getByRole("progressbar").getAttribute("aria-label");
    assert.ok(progressName?.includes("Question 8 of 8"), "Question progress exposes a meaningful accessible label for all eight questions.");
    await student.screenshot({ path: "playwright-placement-lifecycle-student-last-question.png", fullPage: true });
    await student.setViewportSize({ width: 390, height: 844 });
    const activeMobile = await student.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(activeMobile.overflow, false, "Active student question has no horizontal overflow on mobile.");
    await student.screenshot({ path: "playwright-placement-lifecycle-student-active-mobile.png", fullPage: true });
    await student.setViewportSize({ width: 1440, height: 1000 });
    const reviewSubmissionButton = student.getByRole("button", { name: "Review submission" });
    await assertTextContrast(reviewSubmissionButton, "Student review-submission action");
    await reviewSubmissionButton.focus();
    await student.keyboard.press("Enter");
    const firstSubmissionDialog = student.getByRole("dialog");
    await firstSubmissionDialog.getByText("8 answered · 0 unanswered", { exact: true }).waitFor({ state: "visible" });
    const submitForReviewButton = firstSubmissionDialog.getByRole("button", { name: "Submit for review" });
    await assertTextContrast(submitForReviewButton, "Student submit-for-review action");
    await submitForReviewButton.focus();
    await student.keyboard.press("Enter");
    await student.getByRole("heading", { name: "Your result is awaiting review." }).waitFor({ timeout: 15000 });
    await student.getByRole("paragraph").filter({ hasText: "Your answers are recorded." }).waitFor();
    assert.equal(await student.getByText(/100%/).count(), 0, "Student does not see internal score bands or provisional score.");
    await student.getByText("Attempts remaining: 2", { exact: true }).waitFor();
    assert.equal(await student.getByTestId("placement-exam-rules").count(), 1,
      "The full exam rules are shown again before the student starts a retake.");

    await student.getByRole("button", { name: "Start next attempt" }).click();
    for (let index = 0; index < 8; index += 1) {
      await student.getByText(`Question ${index + 1} of 8`, { exact: true }).waitFor({ state: "visible" });
      const answerOption = student.locator('input[type="radio"][data-option-id]').nth(index < 2 ? 0 : 1);
      await answerOption.check();
      assert.equal(await answerOption.isChecked(), true, `Retake response is selected for question ${index + 1}.`);
      if (index < 7) {
        await student.getByRole("button", { name: "Next" }).click();
        await student.getByText(`Question ${index + 2} of 8`, { exact: true }).waitFor({ state: "visible" });
      }
    }
    await student.getByRole("button", { name: "Review submission" }).click();
    const retakeSubmissionDialog = student.getByRole("dialog");
    await retakeSubmissionDialog.getByText("8 answered · 0 unanswered", { exact: true }).waitFor({ state: "visible" });
    await retakeSubmissionDialog.getByRole("button", { name: "Submit for review" }).click();
    await student.getByRole("heading", { name: "Your result is awaiting review." }).waitFor({ timeout: 15000 });
    await student.getByText("Attempts remaining: 1", { exact: true }).waitFor();
    assert.equal(await student.getByTestId("placement-exam-rules").count(), 1,
      "The exam rules remain visible before the next allowed retake.");

    // The third attempt scores 25% (one of four equally weighted skills).
    // The configured 21–49.99 gap must not produce an automatic CEFR level.
    await student.getByRole("button", { name: "Start next attempt" }).click();
    for (let index = 0; index < 8; index += 1) {
      await student.getByText(`Question ${index + 1} of 8`, { exact: true }).waitFor({ state: "visible" });
      const answerOption = student.locator('input[type="radio"][data-option-id]').nth(index === 0 ? 0 : 1);
      await answerOption.check();
      assert.equal(await answerOption.isChecked(), true, `Manual-review response is selected for question ${index + 1}.`);
      if (index < 7) {
        await student.getByRole("button", { name: "Next" }).click();
        await student.getByText(`Question ${index + 2} of 8`, { exact: true }).waitFor({ state: "visible" });
      }
    }
    await student.getByRole("button", { name: "Review submission" }).click();
    const manualReviewSubmissionDialog = student.getByRole("dialog");
    await manualReviewSubmissionDialog.getByText("8 answered · 0 unanswered", { exact: true }).waitFor({ state: "visible" });
    await manualReviewSubmissionDialog.getByRole("button", { name: "Submit for review" }).click();
    await student.getByRole("heading", { name: "Your result is awaiting review." }).waitFor({ timeout: 15000 });
    await student.getByText("Attempts remaining: 0", { exact: true }).waitFor();
    assert.equal(await student.getByRole("button", { name: "Start next attempt" }).count(), 0,
      "The student cannot start a fourth attempt when the configured total is three.");
    assert.equal(
      await student.getByText(/25%|manual review|required/i).count(),
      0,
      "Student does not see the provisional percentage or internal manual-review state.",
    );

    const incompleteStudentContext = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const incompleteStudent = await incompleteStudentContext.newPage();
    await login(incompleteStudent, fixture.incompleteStudentEmail, fixture.incompleteStudentPassword);
    const incompletePlayerUrl = `${BASE_URL}/my-learning/placement-tests/${incompleteAssignmentId}?center=${encodeURIComponent(fixture.centerSlug)}`;
    const incompletePlayerResponse = await incompleteStudent.goto(incompletePlayerUrl, { waitUntil: "networkidle" });
    assert.equal(incompletePlayerResponse.status(), 200, "Second candidate can open their assigned placement test.");
    const incompleteStartPromise = incompleteStudent.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/assignments/${incompleteAssignmentId}/attempts`) && response.request().method() === "POST",
    { timeout: 15000 });
    await incompleteStudent.getByRole("button", { name: "Start or resume attempt" }).click();
    const incompleteStartResponse = await incompleteStartPromise;
    assert.equal(incompleteStartResponse.status(), 201, `Second candidate starts a separate attempt: ${await incompleteStartResponse.text()}`);
    const incompleteAttemptBody = await incompleteStartResponse.json();
    const incompleteAttemptId = Number((incompleteAttemptBody.data ?? incompleteAttemptBody).id);
    assert.ok(incompleteAttemptId > 0, "Incomplete candidate attempt is persisted.");
    const incompleteFirstAnswer = incompleteStudent.locator('input[type="radio"][data-option-id]').first();
    await incompleteFirstAnswer.waitFor({ state: "visible" });
    const incompleteSavePromise = incompleteStudent.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith(`/placement-tests/assignments/${incompleteAssignmentId}/attempts/${incompleteAttemptId}`) && response.request().method() === "PATCH",
    { timeout: 15000 });
    await incompleteFirstAnswer.check();
    // Move to the next item to flush the player's debounced autosave before
    // the browser context closes; the candidate deliberately does not submit.
    await incompleteStudent.getByRole("button", { name: "Next" }).click();
    await incompleteStudent.getByText("Question 2 of 8", { exact: true }).waitFor({ state: "visible" });
    const incompleteSaveResponse = await incompleteSavePromise;
    assert.equal(incompleteSaveResponse.status(), 200, `One answer is saved before the candidate leaves the attempt: ${await incompleteSaveResponse.text()}`);
    await incompleteStudentContext.close();

    const results = await api(reviewer, `${center}/admin/placement-tests/${testId}/results`);
    assert.equal(results.status, 200, "Reviewer can inspect submitted placement results.");
    const resultRows = results.body.data ?? results.body;
    console.log("Placement result payloads used for score verification:", JSON.stringify(resultRows, null, 2));
    assert.equal(resultRows.length, 3, `The two scored attempts and one manual-review result remain separately auditable. Payload: ${JSON.stringify(resultRows)}`);
    const perfectResult = resultRows.find(record => Number(record.overall_percentage) === 100);
    const lowerBoundaryResult = resultRows.find(record => Number(record.overall_percentage) === 50);
    const manualReviewResult = resultRows.find(record => Number(record.overall_percentage) === 25);
    assert.ok(perfectResult?.id, `Six questions with balanced per-skill weights produce a separately auditable 100% result. Actual results: ${JSON.stringify(resultRows)}`);
    assert.ok(lowerBoundaryResult?.id, `Two correct skill responses across the balanced eight-question form produce an exact 50% boundary result. Actual results: ${JSON.stringify(resultRows)}`);
    assert.ok(manualReviewResult?.id, `One correct skill response produces the 25% result inside the configured score-band gap. Actual results: ${JSON.stringify(resultRows)}`);
    assert.equal(manualReviewResult.manual_review_required, true, "A score inside a CEFR band gap explicitly requires manual review.");
    assert.equal(manualReviewResult.review_status, "manual_review_required", "The result is kept in the manual-review state.");
    assert.equal(manualReviewResult.recommended_level, null, "The system does not invent a CEFR recommendation for a score-band gap.");
    assert.equal(manualReviewResult.confirmed_level, null, "No level is confirmed before the reviewer acts.");
    for (const [skill, expected] of [["grammar", 100], ["vocabulary", 0], ["reading", 0], ["listening", 0]]) {
      assert.equal(Number(manualReviewResult.skill_scores?.[skill]?.percentage), expected, `The manual-review scenario preserves the expected ${skill} score.`);
    }
    for (const skill of ["grammar", "vocabulary", "reading", "listening"]) {
      assert.equal(Number(perfectResult.skill_scores?.[skill]?.percentage), 100, `The ${skill} score matches all eight item responses.`);
    }
    for (const [skill, expected] of [["grammar", 100], ["vocabulary", 100], ["reading", 0], ["listening", 0]]) {
      assert.equal(Number(lowerBoundaryResult.skill_scores?.[skill]?.percentage), expected, `The 50% boundary attempt has the expected ${skill} score.`);
    }
    assert.equal(perfectResult.recommended_level?.code, "B1", "A 100% score maps to the configured upper B1 boundary.");
    assert.equal(lowerBoundaryResult.recommended_level?.code, "B1", "The exact 50% lower boundary is inclusive in the B1 score band.");
    assert.equal(perfectResult.review_status, "pending", "Result awaits human confirmation before student sees a confirmed level.");
    assert.equal(lowerBoundaryResult.review_status, "pending", "The boundary result also awaits human confirmation.");

    const closePilot = await api(admin, `${center}/admin/placement-pilots/${pilotRunId}`, "PATCH", { status: "closed" });
    assert.equal(closePilot.status, 200, `Pilot closes after the controlled attempt: ${JSON.stringify(closePilot.body)}`);
    const blockedPostPilotReview = await api(reviewer, `${center}/admin/placement-tests/${testId}/revisions/${revisionId}/item-reviews`, "POST", {
      question_id: itemIds[0], stage: "post_pilot", round: 1, decision: "retain",
      note: "Post-pilot review must wait until the separately assigned incomplete candidate finishes.", checklist,
    });
    assert.equal(blockedPostPilotReview.status, 409, `Post-pilot review remains blocked while an assigned candidate has an in-progress attempt: ${JSON.stringify(blockedPostPilotReview.body)}`);
    assert.match(blockedPostPilotReview.body?.message ?? "", /all in-progress pilot attempts.*finish/i, "The API explains why post-pilot review is blocked.");
    const pilotReport = await api(reviewer, `${center}/admin/placement-pilots/${pilotRunId}`);
    assert.equal(pilotReport.status, 200, "Reviewer can inspect the completed controlled pilot report.");
    const report = pilotReport.body.data ?? pilotReport.body;
    assert.equal(report.population.assigned_students, 2, "Pilot population includes both assigned candidates.");
    assert.equal(report.population.completed_attempts, 3, "Pilot report counts all three completed attempts, including manual review.");
    assert.equal(report.population.incomplete_attempts, 1, "Pilot separately counts the second candidate's unfinished attempt.");
    assert.equal(Number(report.population.completion_rate), 0.5, "Pilot completion rate excludes the unfinished candidate.");
    assert.equal(report.population.first_attempt_students, 1, "Pilot distinguishes the first completed attempt per candidate.");
    assert.equal(report.population.retake_attempts, 2, "Pilot reports both retakes separately from the first attempt.");
    assert.equal(Number(report.population.first_attempt_mean_percentage), 100, "Pilot's first-attempt mean excludes the retake.");
    assert.equal(Number(report.population.retake_mean_percentage), 37.5, "Pilot averages the 50% and 25% retakes separately from the first attempt.");
    assert.equal(report.items.length, 8, "Pilot report analyzes all eight skill items across multiple Reading passages and shared/separate Listening recordings.");
    assert.ok(report.items.every(item => item.candidate_exposure.attempt_exposure_count === 4), "Each item records three completed and one incomplete attempt delivery.");
    assert.ok(report.items.every(item => item.candidate_exposure.distinct_candidate_count === 2), "Exposure counts two distinct candidate profiles.");
    assert.ok(report.items.every(item => item.candidate_exposure.incomplete_attempt_exposure_count === 1), "Incomplete delivery exposure remains separate from completed responses.");
    assert.ok(report.items.every(item => item.usage.bank_import_count === 0), "Synthetic direct-authored items do not report bank imports as candidate exposure.");
    assert.ok(report.items.every(item => item.n === 1), "Response statistics use one first completed attempt per candidate, not both attempts.");
    assert.ok(report.items.every(item => Number(item.facility?.value) === 1), "First-attempt item facility reflects all eight correct responses.");
    assert.ok(report.items.every(item => item.unanswered_count === 0 && Number(item.omission_proportion) === 0), "Response and omission metrics are explicit and separate from exposure.");
    assert.ok(report.items.every(item => item.reviews.some(review => review.stage === "pre_pilot" && review.decision === "approved_for_pilot")), "Pilot report retains the independent pre-pilot review history.");
    assert.ok(report.items.every(item => !item.reviews.some(review => review.stage === "post_pilot")), "Post-pilot decisions are not recorded while an assigned attempt remains in progress.");

    await reviewer.goto(directoryUrl, { waitUntil: "networkidle" });
    await reviewer.getByRole("heading", { name: "Pilot workspace", level: 2 }).waitFor();
    await reviewer.getByLabel("Published placement test").selectOption(String(testId));
    await reviewer.getByLabel("Pilot run").selectOption(String(pilotRunId));
    await reviewer.getByRole("heading", { name: /Aggregate pilot report/ }).waitFor();
    await reviewer.getByRole("heading", { name: "Revision-specific item statistics", level: 3 }).waitFor();
    await reviewer.getByRole("columnheader", { name: "Candidate exposure", exact: true }).waitFor();
    await reviewer.setViewportSize({ width: 1440, height: 1000 });
    await reviewer.screenshot({ path: "playwright-placement-lifecycle-pilot-report-desktop.png", fullPage: true });
    const pilotDesktop = await reviewer.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(pilotDesktop, false, "Pilot workspace has no desktop horizontal overflow.");
    await reviewer.setViewportSize({ width: 390, height: 844 });
    const pilotMobile = await reviewer.evaluate(() => {
      const viewport = document.documentElement.clientWidth;
      const candidates = Array.from(document.body.querySelectorAll("*"))
        .map(element => {
          const rect = element.getBoundingClientRect();
          const style = window.getComputedStyle(element);
          const scrollContainer = element.closest(".overflow-x-auto, .overflow-auto, .overflow-scroll");
          return {
            tag: element.tagName.toLowerCase(),
            id: element.id || null,
            className: typeof element.className === "string" ? element.className : element.getAttribute("class"),
            left: Math.round(rect.left),
            right: Math.round(rect.right),
            width: Math.round(rect.width),
            scrollWidth: element.scrollWidth,
            clientWidth: element.clientWidth,
            overflowX: style.overflowX,
            scrollContainer: scrollContainer ? (scrollContainer.getAttribute("class") || scrollContainer.tagName.toLowerCase()) : null,
            text: (element.textContent || "").trim().replace(/\s+/g, " ").slice(0, 100),
          };
        })
        .filter(element => element.right > viewport + 1 || element.left < -1)
        .sort((left, right) => right.right - left.right)
        .slice(0, 25);
      return {
        viewport,
        document: document.documentElement.scrollWidth,
        body: document.body.scrollWidth,
        overflow: document.documentElement.scrollWidth > viewport + 1,
        candidates,
      };
    });
    console.log("Pilot workspace mobile layout diagnostics:", JSON.stringify(pilotMobile));
    await reviewer.screenshot({ path: "playwright-placement-lifecycle-pilot-report-mobile.png", fullPage: true });
    assert.equal(pilotMobile.overflow, false, `Pilot workspace has no mobile horizontal overflow. Diagnostics: ${JSON.stringify(pilotMobile)}`);

    await reviewer.goto(directoryUrl, { waitUntil: "networkidle" });
    await reviewer.getByText("E2E Four-Skill Placement Lifecycle", { exact: true }).click();
    await reviewer.getByRole("heading", { name: "Results inbox", exact: true }).waitFor();
    const resultInbox = reviewer.getByTestId("placement-results-inbox");
    await resultInbox.waitFor({ state: "visible" });
    await reviewer.getByText("3 result(s)", { exact: true }).waitFor({ state: "visible" });
    await reviewer.getByText(/Manual review required/).first().waitFor({ state: "visible" });
    const resultInboxApi = await api(reviewer, `${center}/admin/placement-tests/${testId}/results`);
    assert.equal(resultInboxApi.status, 200, "Reviewer result-inbox data can be reloaded independently of the visual test.");
    const resultInboxRows = resultInboxApi.body.data ?? resultInboxApi.body;
    const expectedReviewForms = resultInboxRows.filter(result => !result.confirmed_level).length;
    const resultCardDiagnostics = await resultInbox.getByTestId("placement-result-review-card").evaluateAll(cards => cards.map(card => ({
      id: card.getAttribute("data-result-id"),
      status: card.getAttribute("data-review-status"),
      confirmedLevel: card.getAttribute("data-confirmed-level"),
      selectCount: card.querySelectorAll('select[aria-label="Confirm level"]').length,
      labels: Array.from(card.querySelectorAll("label")).map(label => label.textContent?.trim().replace(/\\s+/g, " ")),
      text: (card.textContent ?? "").trim().replace(/\\s+/g, " ").slice(0, 280),
    })));
    const reviewFormCount = await resultInbox.locator('select[aria-label="Confirm level"]').count();
    console.log("Placement Results inbox control diagnostics:", JSON.stringify({
      api: resultInboxRows.map(result => ({ id: result.id, status: result.review_status, confirmedLevel: result.confirmed_level?.code ?? null })),
      cards: resultCardDiagnostics,
      reviewFormCount,
      expectedReviewForms,
    }));
    assert.equal(resultCardDiagnostics.length, 3, "The full-width inbox renders exactly three result cards.");
    assert.equal(reviewFormCount, expectedReviewForms,
      `Every unconfirmed result has one accessible review form. API rows: ${JSON.stringify(resultInboxRows.map(result => ({ id: result.id, review_status: result.review_status, confirmed_level: result.confirmed_level })))}; DOM: ${JSON.stringify(resultCardDiagnostics)}`);
    assert.equal(await reviewer.getByLabel("Confirm level").count(), expectedReviewForms,
      "Reviewers can find every level-confirmation control by its accessible name.");
    await reviewer.setViewportSize({ width: 1440, height: 1000 });
    const resultInboxDesktop = await resultInbox.boundingBox();
    assert.ok(resultInboxDesktop && resultInboxDesktop.width >= 900,
      `Results inbox uses a readable full-width desktop workspace, not the 340px publication sidebar: ${JSON.stringify(resultInboxDesktop)}`);
    await reviewer.screenshot({ path: "playwright-placement-lifecycle-review-inbox-desktop.png", fullPage: true });
    await reviewer.setViewportSize({ width: 390, height: 844 });
    const reviewMobileLayout = await reviewer.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(reviewMobileLayout.overflow, false, `Reviewer result inbox has no mobile horizontal overflow: ${JSON.stringify(reviewMobileLayout)}`);
    await reviewer.screenshot({ path: "playwright-placement-lifecycle-review-inbox-mobile.png", fullPage: true });
    await reviewer.setViewportSize({ width: 1440, height: 1000 });

    for (let index = 0; index < resultRows.length; index += 1) {
      const confirmLevel = reviewer.getByLabel("Confirm level").first();
      await confirmLevel.selectOption(String(a1.id));
      await reviewer.getByLabel("Review note / override reason").first().fill(
        "Controlled E2E review: confirm A1 after checking the automated B1 recommendation or the manual-review requirement.",
      );
      const reviewResponsePromise = reviewer.waitForResponse(response => {
        const url = new URL(response.url());
        return url.pathname.includes(`/admin/placement-tests/${testId}/results/`) && url.pathname.endsWith("/review") && response.request().method() === "POST";
      }, { timeout: 15000 });
      const saveReviewButton = reviewer.getByRole("button", { name: "Save review", exact: true }).first();
      await assertTextContrast(saveReviewButton, "Reviewer result save action");
      await saveReviewButton.focus();
      await reviewer.keyboard.press("Enter");
      const reviewResponse = await reviewResponsePromise;
      assert.equal(reviewResponse.status(), 200, `Reviewer UI saves result ${index + 1}: ${await reviewResponse.text()}`);
      const reviewBody = await reviewResponse.json();
      const reviewed = reviewBody.data ?? reviewBody;
      assert.equal(reviewed.review_status, "overridden", "A reviewer-confirmed level is recorded as an audited override.");
      if (reviewed.manual_review_required) {
        assert.equal(reviewed.recommended_level, null, "Manual review remains distinct from an automated recommendation after confirmation.");
      } else {
        assert.equal(reviewed.recommended_level?.code, "B1", "The original automated recommendation remains visible to staff.");
      }
      assert.equal(reviewed.confirmed_level?.code, "A1", "The reviewer-confirmed level records the explicit decision.");
      assert.match(reviewed.review_note ?? "", /manual-review requirement/i, "The reviewer records why the decision was made.");
      await reviewer.getByText("Result review saved. Student enrollment and cohort were not changed.", { exact: true }).waitFor();
      await reviewer.waitForFunction(expected => Array.from(document.querySelectorAll("button")).filter(button => button.textContent?.trim() === "Save review").length === expected, resultRows.length - index - 1, { timeout: 10000 });
    }
    const confirmedResults = await api(reviewer, `${center}/admin/placement-tests/${testId}/results`);
    assert.equal(confirmedResults.status, 200, "Reviewer UI updates remain readable from the result audit endpoint.");
    const confirmedRows = confirmedResults.body.data ?? confirmedResults.body;
    assert.equal(confirmedRows.length, 3, "All three completed results remain separately auditable.");
    assert.ok(confirmedRows.every(record => record.review_status === "overridden" && record.confirmed_level?.code === "A1"), "Every result records the reviewer's explicit A1 confirmation.");
    const confirmedManualReview = confirmedRows.find(record => record.id === manualReviewResult.id);
    assert.equal(confirmedManualReview?.manual_review_required, true, "The audit record still identifies the result as having required manual review.");
    assert.equal(confirmedManualReview?.recommended_level, null, "Manual confirmation does not fabricate an automated recommendation.");
    assert.ok(confirmedManualReview?.reviewed_at, "The manual-review decision is timestamped in the audit record.");
    assert.match(confirmedManualReview?.review_note ?? "", /manual-review requirement/i, "The manual-review reason is retained in the audit record.");

    await student.reload({ waitUntil: "networkidle" });
    await student.getByRole("heading", { name: "Confirmed placement", level: 2 }).waitFor();
    await student.getByText("Review completed", { exact: true }).waitFor();
    await student.getByText("Your center has reviewed your result and confirmed this placement level.", { exact: true }).waitFor();
    assert.equal(await student.getByText("Submitted for review", { exact: true }).count(), 0, "The confirmed result no longer displays the pending-review status.");
    await student.getByText("A1", { exact: true }).waitFor();
    assert.equal(await student.getByText("A1", { exact: true }).count(), 1, "The confirmed level name and code are not duplicated.");
    await student.getByRole("heading", { name: "Performance in this attempt", level: 3 }).waitFor();
    await student.getByText("Overall performance", { exact: true }).waitFor();
    for (const skillLabel of ["Grammar", "Vocabulary", "Reading", "Listening"]) {
      await student.getByText(skillLabel, { exact: true }).waitFor();
    }
    await student.getByText(/not separately calibrated CEFR levels/i).waitFor();
    await student.screenshot({ path: "playwright-placement-lifecycle-student-result.png", fullPage: true });

    await student.setViewportSize({ width: 390, height: 844 });
    await student.reload({ waitUntil: "networkidle" });
    const mobile = await student.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(mobile.overflow, false, "Student confirmed-result page has no mobile horizontal overflow.");
    await student.screenshot({ path: "playwright-placement-lifecycle-student-mobile.png", fullPage: true });
    assert.ok(await student.getByRole("heading", { name: "Confirmed placement", level: 2 }).isVisible(), "Confirmed result remains readable on mobile.");

    // Verify the Arabic student-facing result, RTL layout and translated skill summary.
    await student.getByLabel("Language").selectOption("ar");
    await student.waitForURL(url => url.searchParams.get("locale") === "ar", { timeout: 10000 });
    await student.getByRole("heading", { name: "المستوى المؤكد", level: 2 }).waitFor({ state: "visible" });
    await student.getByRole("heading", { name: "الأداء في هذه المحاولة" }).waitFor({ state: "visible" });
    assert.equal(await student.locator('main[dir="rtl"][lang="ar"]').count(), 1, "Arabic result uses RTL direction and Arabic language metadata.");
    const arabicMobile = await student.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(arabicMobile.viewport, 390);
    assert.equal(arabicMobile.overflow, false, `Arabic student result has no mobile horizontal overflow: ${JSON.stringify(arabicMobile)}`);
    await student.screenshot({ path: "playwright-placement-lifecycle-student-mobile-ar.png", fullPage: true });

    await studentContext.close();
    await reviewerContext.close();
    await adminContext.close();
    console.log("PASS: placement lifecycle browser workflow (admin create → independent approval → publish → assign → student start/save/resume/submit/retake → 50% CEFR boundary → 25% manual-review result → incomplete candidate exposure → post-pilot review guard → reviewer result inbox override/manual confirmation → confirmed student result).");
  } catch (error) {
    primaryError = error;
    throw error;
  } finally {
    if (browser) await browser.close();
    if (fixture?.centerId) {
      try {
        fixtureCommand("teardown", fixture.centerId);
      } catch (cleanupError) {
        console.error("Fixture teardown failed after the lifecycle run.", cleanupError);
        if (!primaryError) throw cleanupError;
      }
    }
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
