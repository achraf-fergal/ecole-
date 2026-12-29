import { chromium } from "playwright";
import { PDFDocument } from "pdf-lib";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { execSync } from "node:child_process";

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, "../..");
const FIXTURE_PHP = path.join(REPO_ROOT, "backend/tests/fixtures/E2EFixtureManager.php");

const BASE_URL = process.env.BASE_URL || "http://localhost:3000";
const API_URL = process.env.API_URL || "http://127.0.0.1:8000";

async function getAdminExercises(page, fixture) {
  return page.evaluate(async ({ apiUrl, centerSlug, courseSlug, lessonId }) => {
    const response = await fetch(
      `${apiUrl}/api/centers/${encodeURIComponent(centerSlug)}/admin/courses/${encodeURIComponent(courseSlug)}/lessons/${lessonId}/exercises`,
      {
        credentials: "include",
        headers: { Accept: "application/json" },
      }
    );
    const json = await response.json();
    return { status: response.status, exercises: json.data ?? json };
  }, {
    apiUrl: BASE_URL,
    centerSlug: fixture.centerSlug,
    courseSlug: fixture.courseSlug,
    lessonId: fixture.lessonId,
  });
}

async function verifyAdminExerciseDraftBuilder(page, fixture, intentionalFailures) {
  await page.getByRole("button", { name: "Exercise Drafts", exact: true }).click();
  const builder = page.getByRole("region", { name: "Exercise draft builder" });
  await builder.waitFor({ state: "visible" });

  const title = "E2E V2 Four Type Assessment";
  const createPromise = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.pathname.endsWith("/exercises") && response.request().method() === "POST";
  }, { timeout: 15000 });
  await builder.getByRole("button", { name: "+ New Draft", exact: true }).click();
  const createResponse = await createPromise;
  assert.equal(createResponse.status(), 201, "Creating an exercise draft returns HTTP 201.");
  const createBody = await createResponse.json();
  const exerciseId = Number((createBody.data ?? createBody).id);
  assert.ok(exerciseId > 0, "Created exercise draft has an ID.");

  await builder.getByLabel("Exercise title").fill(title);
  const selectQuestion = async (root, idx) => {
    await root.locator('nav[aria-label="Question list"] button').nth(idx).click();
  };
  const activeCard = (root) => root.locator("fieldset.rounded-xl.border-slate-200").first();
  const questionTypeLabels = {
    single_choice: "Single choice",
    true_false: "True / False",
    multiple_select: "Multiple select",
    short_answer: "Short answer",
    fill_in_the_blanks: "Fill in the Blanks",
  };
  const selectQuestionType = async (card, type) => {
    const typeGroup = card.getByRole("radiogroup").first();
    const typeButton = typeGroup.getByRole("radio").filter({
      hasText: questionTypeLabels[type],
    });
    assert.equal(
      await typeButton.count(),
      1,
      `Question type "${type}" has exactly one selectable radio button.`
    );
    await typeButton.click();
  };
  const questionNavItems = builder.locator('nav[aria-label="Question list"] button');
  const addQuestion = builder.getByRole("button", { name: "+ Add question", exact: true });
  for (let index = 0; index < 5; index += 1) await addQuestion.click();
  assert.equal(await questionNavItems.count(), 5, "Draft builder adds five questions.");

  const prompts = [
    "Choose the greeting.",
    "The sky is blue.",
    "Select the colors of the Irish flag.",
    "Translate hello into French.",
    "I [blank_1] learning English because it [blank_2] useful.",
  ];

  // Q1: Single Choice
  await selectQuestion(builder, 0);
  await selectQuestionType(activeCard(builder), "single_choice");
  await activeCard(builder).getByLabel("Prompt").fill(prompts[0]);
  await activeCard(builder).getByLabel("Question 1 option 1").fill("Salut");
  await activeCard(builder).getByLabel("Question 1 option 2").fill("Au revoir");
  await activeCard(builder).getByLabel("Mark option 2 correct").check();
  await activeCard(builder).getByRole("button", { name: "+ Add option", exact: true }).click();
  await activeCard(builder).getByLabel("Question 1 option 3").fill("Temporary option");
  await activeCard(builder).getByRole("button", { name: "Remove option 3", exact: true }).click();
  assert.equal(await activeCard(builder).getByLabel("Question 1 option 3").count(), 0, "Draft builder removes an unused option.");

  await selectQuestionType(activeCard(builder), "short_answer");
  await activeCard(builder).locator('input[aria-label="Accepted answer 1"]').fill("hello");
  await activeCard(builder).getByLabel("Case sensitive").check();
  await selectQuestionType(activeCard(builder), "single_choice");
  assert.equal(await activeCard(builder).getByLabel("Question 1 option 1").inputValue(), "Salut", "Switching back restores the original single-choice options.");
  assert.equal(await activeCard(builder).getByLabel("Question 1 option 2").inputValue(), "Au revoir", "Switching back preserves option order and text.");
  assert.equal(await activeCard(builder).getByLabel("Mark option 2 correct").isChecked(), true, "Switching back preserves the correct option.");
  await selectQuestionType(activeCard(builder), "short_answer");
  assert.equal(await activeCard(builder).locator('input[aria-label="Accepted answer 1"]').inputValue(), "hello", "Short-answer settings are retained across type switches.");
  assert.equal(await activeCard(builder).getByLabel("Case sensitive").isChecked(), true, "Short-answer normalization settings are retained across type switches.");
  await selectQuestionType(activeCard(builder), "single_choice");

  // Q2: True / False
  await selectQuestion(builder, 1);
  await activeCard(builder).getByLabel("Prompt").fill(prompts[1]);
  await selectQuestionType(activeCard(builder), "multiple_select");
  await activeCard(builder).getByLabel("Question 2 option 1").fill("Yes");
  await activeCard(builder).getByLabel("Question 2 option 2").fill("No");
  await activeCard(builder).getByLabel("Question 2 option 3").fill("Maybe");
  await selectQuestionType(activeCard(builder), "true_false");
  await activeCard(builder).getByLabel("Mark True correct").check();
  await selectQuestionType(activeCard(builder), "multiple_select");
  assert.equal(await activeCard(builder).getByLabel("Question 2 option 1").inputValue(), "Yes", "Multiple-select option text is restored after switching types.");
  assert.equal(await activeCard(builder).getByLabel("Mark option 2 correct").isChecked(), true, "Multiple-select correct answers are restored after switching types.");
  await selectQuestionType(activeCard(builder), "true_false");
  assert.equal(await activeCard(builder).getByLabel("Mark True correct").isChecked(), true, "True/False configuration is restored after switching back.");

  // Q3: Multiple Select
  await selectQuestion(builder, 2);
  await activeCard(builder).getByLabel("Prompt").fill(prompts[2]);
  await selectQuestionType(activeCard(builder), "multiple_select");
  await activeCard(builder).getByLabel("Question 3 option 1").fill("Green");
  await activeCard(builder).getByLabel("Question 3 option 2").fill("Orange");
  await activeCard(builder).getByLabel("Question 3 option 3").fill("White");
  await activeCard(builder).getByLabel("Mark option 1 correct").check();
  await activeCard(builder).getByLabel("Mark option 2 correct").check();
  await activeCard(builder).getByLabel("Mark option 3 correct").uncheck();

  // Q4: Short Answer (initially missing accepted answer to test validation jump)
  await selectQuestion(builder, 3);
  await activeCard(builder).getByLabel("Prompt").fill(prompts[3]);
  await selectQuestionType(activeCard(builder), "short_answer");
  await activeCard(builder).getByLabel("Explanation").fill("Bonjour means hello.");

  // Q5: Fill in the Blanks
  await selectQuestion(builder, 4);
  await selectQuestionType(activeCard(builder), "fill_in_the_blanks");
  await activeCard(builder).getByLabel("Prompt").fill(prompts[4]);
  await activeCard(builder).locator('input[aria-label="Blank 1 accepted answer 1"]').fill("am");
  await activeCard(builder).getByRole("button", { name: "+ Add blank", exact: true }).click();
  await activeCard(builder).locator('input[aria-label="Blank 2 accepted answer 1"]').fill("is");
  assert.equal(
    await activeCard(builder).getByRole("heading", { name: "Blanks (2) · Total 2 pts", exact: true }).count(),
    1,
    "FITB question displays the sum of blank points as 2."
  );
  await selectQuestionType(activeCard(builder), "short_answer");
  await selectQuestionType(activeCard(builder), "fill_in_the_blanks");
  assert.equal(await activeCard(builder).locator('input[aria-label="Blank 1 accepted answer 1"]').inputValue(), "am", "FITB accepted answers survive changing question type.");
  assert.equal(await activeCard(builder).locator('input[aria-label="Blank 2 accepted answer 1"]').inputValue(), "is", "All FITB blanks return after changing question type.");

  await selectQuestion(builder, 4);
  await activeCard(builder).getByRole("button", { name: "Duplicate", exact: true }).click();
  assert.equal(await questionNavItems.count(), 6, "Duplicating a question adds a distinct draft question.");
  assert.equal(await activeCard(builder).locator('input[aria-label="Blank 1 accepted answer 1"]').inputValue(), "am", "Duplicating a FITB question copies its blank configuration.");
  await activeCard(builder).getByRole("button", { name: "Delete", exact: true }).click();
  assert.equal(await questionNavItems.count(), 5, "Deleting the duplicate removes it from the draft.");
  await selectQuestion(builder, 4);
  await activeCard(builder).getByRole("button", { name: "Move up", exact: true }).click();
  assert.ok((await activeCard(builder).locator("legend").innerText()).includes("Question 4"), "Moving a question updates its order.");
  await activeCard(builder).getByRole("button", { name: "Move down", exact: true }).click();
  assert.ok((await activeCard(builder).locator("legend").innerText()).includes("Question 5"), "Moving the question back restores the intended order.");

  // Switch away from Q4 then trigger Publish -> must reject and auto-select Q4
  let prematurePublishRequests = 0;
  const onPrematurePublish = (request) => {
    if (new URL(request.url()).pathname.endsWith(`/exercises/${exerciseId}/publish`)) {
      prematurePublishRequests += 1;
    }
  };
  page.on("request", onPrematurePublish);
  await builder.getByRole("button", { name: "Publish", exact: true }).click();
  await builder.getByRole("alert").filter({ hasText: "Review the marked fields before publishing." }).waitFor({ timeout: 5000 });
  await builder.getByText("Add at least one accepted answer.", { exact: true }).waitFor({ timeout: 5000 });
  await page.waitForTimeout(100);
  page.off("request", onPrematurePublish);
  assert.equal(prematurePublishRequests, 0, "Invalid exercise configuration is rejected before publishing.");
  const invalidDraft = await getAdminExercises(page, fixture);
  assert.equal(invalidDraft.status, 200);
  assert.equal(invalidDraft.exercises.find((row) => row.id === exerciseId)?.status, "draft", "Failed publish leaves the exercise as a draft.");

  await activeCard(builder).locator('input[aria-label="Accepted answer 1"]').fill("bonjour");
  await activeCard(builder).getByRole("button", { name: "+ Add accepted answer", exact: true }).click();
  await activeCard(builder).locator('input[aria-label="Accepted answer 2"]').fill("salut");

  await builder.getByLabel("Show correct answers").check();
  await builder.getByLabel("Show question explanations").check();

  const exerciseUrl = `${BASE_URL}/api/centers/${encodeURIComponent(fixture.centerSlug)}/admin/courses/${encodeURIComponent(fixture.courseSlug)}/lessons/${fixture.lessonId}/exercises/${exerciseId}`;
  const exerciseListUrl = `${BASE_URL}/api/centers/${encodeURIComponent(fixture.centerSlug)}/admin/courses/${encodeURIComponent(fixture.courseSlug)}/lessons/${fixture.lessonId}/exercises`;
  const exercisePath = new URL(exerciseUrl).pathname;
  intentionalFailures.add(`422:${exercisePath}`);
  intentionalFailures.add(`500:${exercisePath}`);
  let failedValidationInjected = false;
  let failedSaveInjected = false;
  await page.route(exerciseUrl, async (route) => {
    if (route.request().method() === "PATCH" && !failedValidationInjected) {
      failedValidationInjected = true;
      await route.fulfill({
        status: 422,
        contentType: "application/json",
        body: JSON.stringify({
          message: "Injected server-side validation error.",
          errors: { title: ["Server rejected the exercise title."] },
        }),
      });
      return;
    }
    if (route.request().method() === "PATCH" && !failedSaveInjected) {
      failedSaveInjected = true;
      await route.fulfill({
        status: 500,
        contentType: "application/json",
        body: JSON.stringify({ message: "Injected one-time E2E save failure." }),
      });
      return;
    }
    await route.continue();
  });

  const serverValidationPromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === exercisePath && response.request().method() === "PATCH",
  { timeout: 15000 });
  await builder.getByRole("button", { name: "Save Draft", exact: true }).click();
  const serverValidationResponse = await serverValidationPromise;
  assert.equal(serverValidationResponse.status(), 422, "Injected Laravel validation response is received.");
  const serverErrorLink = builder.getByRole("button", { name: /title: Server rejected the exercise title\./ });
  await serverErrorLink.waitFor({ state: "visible", timeout: 5000 });
  assert.equal(await builder.getByLabel("Exercise title").getAttribute("aria-invalid"), "true", "Server validation errors mark fields invalid even when local validation passes.");
  await serverErrorLink.click();
  await page.waitForFunction(() => document.activeElement?.getAttribute("data-field-path") === "title", { timeout: 5000 });
  assert.equal(await builder.getByLabel("Exercise title").evaluate((element) => element === document.activeElement), true, "Clicking a server error summary entry focuses its field.");
  await builder.getByLabel("Exercise title").fill(title);

  const failedSavePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === exercisePath && response.request().method() === "PATCH",
  { timeout: 15000 });
  await builder.getByRole("button", { name: "Save Draft", exact: true }).click();
  const failedSaveResponse = await failedSavePromise;
  assert.equal(failedSaveResponse.status(), 500, "Injected transient exercise save fails as expected.");
  await builder.getByRole("alert").first().waitFor({ state: "visible", timeout: 5000 });
  assert.equal(await builder.getByLabel("Exercise title").inputValue(), title, "Failed save preserves the exercise title.");
  assert.equal(await activeCard(builder).locator('input[aria-label="Accepted answer 1"]').inputValue(), "bonjour", "Failed save preserves accepted-answer edits.");
  await page.unroute(exerciseUrl);

  const initialSavePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === exercisePath && response.request().method() === "PATCH",
  { timeout: 15000 });
  intentionalFailures.add(`500:${new URL(exerciseListUrl).pathname}`);
  let failedListRefreshInjected = false;
  await page.route(exerciseListUrl, async (route) => {
    if (route.request().method() === "GET" && !failedListRefreshInjected) {
      failedListRefreshInjected = true;
      await route.fulfill({
        status: 500,
        contentType: "application/json",
        body: JSON.stringify({ message: "Injected one-time E2E list refresh failure." }),
      });
      return;
    }
    await route.continue();
  });
  await builder.getByRole("button", { name: "Save Draft", exact: true }).click();
  const initialSaveResponse = await initialSavePromise;
  const initialSaveBody = await initialSaveResponse.text();
  assert.equal(initialSaveResponse.status(), 200, `Exercise draft saves after retry. Response: ${initialSaveBody}`);
  await builder.getByRole("status").filter({ hasText: /^Saved$/ }).waitFor({ timeout: 5000 });
  await builder.getByRole("status").filter({ hasText: "Exercise saved successfully, but the exercise list could not refresh." }).waitFor({ timeout: 5000 });
  assert.equal(await builder.getByRole("alert").filter({ hasText: "Could not save" }).count(), 0, "A list refresh failure does not report that the successful save failed.");
  await page.unroute(exerciseListUrl);

  await page.reload({ waitUntil: "networkidle" });
  await page.getByRole("button", { name: "Exercise Drafts", exact: true }).click();
  const reopenedBuilder = page.getByRole("region", { name: "Exercise draft builder" });
  const savedExerciseButton = reopenedBuilder.getByRole("button").filter({ hasText: title });
  await savedExerciseButton.waitFor({ state: "visible", timeout: 10000 });
  await savedExerciseButton.click();

  const beforeResponse = await getAdminExercises(page, fixture);
  assert.equal(beforeResponse.status, 200);
  const before = beforeResponse.exercises.find((row) => row.id === exerciseId);
  assert.ok(before, "Saved exercise reopens from the server.");
  assert.deepEqual(before.questions.map((question) => question.question_type), [
    "single_choice", "true_false", "multiple_select", "short_answer", "fill_in_the_blanks",
  ]);
  assert.deepEqual(before.questions.map((question) => question.prompt), prompts);
  assert.deepEqual(before.questions[3].answer_config.accepted_answers, ["bonjour", "salut"]);
  assert.deepEqual(
    before.questions[4].answer_config.blanks.map((b) => ({ id: b.id, accepted: b.accepted_answers, points: Number(b.points) })),
    [
      { id: "blank_1", accepted: ["am"], points: 1 },
      { id: "blank_2", accepted: ["is"], points: 1 },
    ],
    "FITB blank IDs, points, and accepted answers persist after reload."
  );
  const originalQuestionIds = before.questions.map((question) => Number(question.id));
  const originalSingleOptionIds = before.questions[0].options.map((option) => Number(option.id));
  const originalMultipleOptionIds = before.questions[2].options.map((option) => Number(option.id));

  await selectQuestion(reopenedBuilder, 0);
  await activeCard(reopenedBuilder).getByLabel("Question 1 option 2").fill("Goodbye");
  await activeCard(reopenedBuilder).getByLabel("Mark option 1 correct").check();
  await selectQuestion(reopenedBuilder, 1);
  await selectQuestionType(activeCard(reopenedBuilder), "multiple_select");
  await selectQuestionType(activeCard(reopenedBuilder), "true_false");
  await activeCard(reopenedBuilder).getByLabel("Mark True correct").check();
  await selectQuestion(reopenedBuilder, 2);
  await activeCard(reopenedBuilder).getByRole("button", { name: "+ Add option", exact: true }).click();
  await activeCard(reopenedBuilder).getByLabel("Question 3 option 4").fill("Temporary option");
  await activeCard(reopenedBuilder).getByRole("button", { name: "Remove option 4", exact: true }).click();
  await selectQuestion(reopenedBuilder, 3);
  await activeCard(reopenedBuilder).locator('input[aria-label="Accepted answer 1"]').fill("Bonjour");
  await activeCard(reopenedBuilder).locator('input[aria-label="Accepted answer 2"]').fill("salut");

  const editSavePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === exercisePath && response.request().method() === "PATCH",
  { timeout: 15000 });
  await reopenedBuilder.getByRole("button", { name: "Save Draft", exact: true }).click();
  const editSaveResponse = await editSavePromise;
  assert.equal(editSaveResponse.status(), 200, "Edited exercise draft saves.");

  const afterResponse = await getAdminExercises(page, fixture);
  const after = afterResponse.exercises.find((row) => row.id === exerciseId);
  assert.deepEqual(after.questions.map((question) => Number(question.id)), originalQuestionIds, "Question IDs remain stable after edits and a type change.");
  assert.deepEqual(after.questions[0].options.map((option) => Number(option.id)), originalSingleOptionIds, "Single-choice option IDs remain stable when edited.");
  assert.deepEqual(after.questions[2].options.map((option) => Number(option.id)), originalMultipleOptionIds, "Multiple-select option IDs remain stable after add/remove.");
  assert.equal(after.questions[0].options[0].is_correct, true, "Correct-answer edits persist.");
  assert.deepEqual(after.questions[3].answer_config.accepted_answers, ["Bonjour", "salut"], "Accepted-answer edits persist.");

  const previewButton = reopenedBuilder.getByRole("button", { name: "Preview", exact: true });
  let previewAttemptRequests = 0;
  const onPreviewAttemptRequest = (request) => {
    if (new URL(request.url()).pathname.includes("/attempts")) previewAttemptRequests += 1;
  };
  page.on("request", onPreviewAttemptRequest);
  await previewButton.click();
  const preview = page.getByRole("dialog");
  await preview.waitFor({ state: "visible" });
  assert.ok((await preview.innerText()).toLowerCase().includes("no attempt is created"), "Admin preview explains that it creates no attempt.");
  assert.ok((await preview.innerText()).includes("Question 1 of 5"), "Preview shows one question and its position.");
  assert.equal(await preview.getByRole("button", { name: "Close", exact: true }).evaluate((element) => element === document.activeElement), true, "Preview focuses its Close button when opened.");
  await page.keyboard.press("Shift+Tab");
  assert.equal(await preview.getByRole("button", { name: "Next question", exact: true }).evaluate((element) => element === document.activeElement), true, "Preview keeps keyboard focus inside the dialog.");
  await page.keyboard.press("Tab");
  assert.equal(await preview.getByRole("button", { name: "Close", exact: true }).evaluate((element) => element === document.activeElement), true, "Preview wraps keyboard focus at the end of the dialog.");

  await preview.getByLabel("Question 1, option 1: Salut").check();
  await preview.getByRole("button", { name: "Next question", exact: true }).click();
  assert.ok((await preview.innerText()).includes(prompts[1]), "Preview navigates to the True/False question.");
  await preview.getByLabel("Question 2, option 1: True").check();
  await preview.getByRole("button", { name: "Next question", exact: true }).click();
  assert.ok((await preview.innerText()).includes(prompts[2]), "Preview navigates to the Multiple Select question.");
  await preview.getByLabel("Question 3, option 1: Green").check();
  await preview.getByRole("button", { name: "Next question", exact: true }).click();
  assert.ok((await preview.innerText()).includes(prompts[3]), "Preview navigates to the Short Answer question.");
  await preview.getByLabel("Your answer").fill("bonjour");
  await preview.getByRole("button", { name: "Next question", exact: true }).click();
  assert.ok((await preview.innerText()).includes("learning English because it"), "Preview includes the Fill in the Blanks inline prompt.");
  await preview.getByLabel("Question 5, blank 1").fill("am");
  await page.keyboard.press("Escape");
  await preview.waitFor({ state: "detached" });
  const previewButtonHandle = await previewButton.elementHandle();
  assert.ok(previewButtonHandle, "Preview button remains mounted after closing the dialog.");
  await page.waitForFunction(
    (button) => button === document.activeElement,
    previewButtonHandle,
    { timeout: 5000 }
  );
  assert.equal(await previewButton.evaluate((element) => element === document.activeElement), true, "Closing preview restores focus to the Preview button.");
  await previewButtonHandle.dispose();
  page.off("request", onPreviewAttemptRequest);
  assert.equal(previewAttemptRequests, 0, "Admin preview does not create or save a student attempt.");

  const finalSavePromise = page.waitForResponse((response) =>
    new URL(response.url()).pathname === exercisePath && response.request().method() === "PATCH",
  { timeout: 15000 });
  const publishPromise = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.pathname.endsWith(`/exercises/${exerciseId}/publish`) && response.request().method() === "POST";
  }, { timeout: 15000 });
  intentionalFailures.add(`500:${new URL(exerciseListUrl).pathname}`);
  let failedPublishRefreshInjected = false;
  await page.route(exerciseListUrl, async (route) => {
    if (route.request().method() === "GET" && !failedPublishRefreshInjected) {
      failedPublishRefreshInjected = true;
      await route.fulfill({
        status: 500,
        contentType: "application/json",
        body: JSON.stringify({ message: "Injected one-time E2E publish refresh failure." }),
      });
      return;
    }
    await route.continue();
  });
  await reopenedBuilder.getByRole("button", { name: "Publish", exact: true }).click();
  const [finalSaveResponse, publishResponse] = await Promise.all([finalSavePromise, publishPromise]);
  assert.equal(finalSaveResponse.status(), 200, "Publish saves the latest exercise draft first.");
  assert.equal(publishResponse.status(), 200, "Valid exercise publishes successfully.");
  await reopenedBuilder.getByRole("button", { name: "Insert into lesson", exact: true }).waitFor({ timeout: 5000 });
  await reopenedBuilder.getByRole("status").filter({ hasText: "Exercise published successfully, but the exercise list could not refresh." }).waitFor({ timeout: 5000 });
  assert.equal(await reopenedBuilder.getByRole("alert").filter({ hasText: "publishing failed" }).count(), 0, "A list refresh failure does not report that successful publication failed.");
  await page.unroute(exerciseListUrl);

  const publishedResponse = await getAdminExercises(page, fixture);
  const published = publishedResponse.exercises.find((row) => row.id === exerciseId);
  assert.equal(published?.status, "published", "Published status persists.");
  assert.deepEqual(published.questions.map((question) => question.question_type), [
    "single_choice", "true_false", "multiple_select", "short_answer", "fill_in_the_blanks",
  ]);

  const insertPromise = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.pathname.endsWith("/blocks/exercise") && response.request().method() === "POST";
  }, { timeout: 15000 });
  await reopenedBuilder.getByRole("button", { name: "Insert into lesson", exact: true }).click();
  const insertResponse = await insertPromise;
  assert.ok([200, 201].includes(insertResponse.status()), "Published exercise inserts into the draft lesson revision.");
  await reopenedBuilder.waitFor({ state: "detached", timeout: 10000 });
  await page.locator("article").filter({ hasText: title }).last().waitFor({ state: "visible", timeout: 10000 });

  return published;
}

/**
 * Resolve a Chromium-compatible browser without assuming hardcoded paths.
 */
async function launchBrowser() {
  const customExecutable = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH;
  if (customExecutable && fs.existsSync(customExecutable)) {
    return await chromium.launch({ executablePath: customExecutable, headless: true });
  }

  const possiblePaths = [
    "C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe",
    "C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe",
    "C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe",
    "C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe",
  ];

  for (const p of possiblePaths) {
    if (fs.existsSync(p)) {
      return await chromium.launch({ executablePath: p, headless: true });
    }
  }

  const channel = process.env.BROWSER_CHANNEL;
  if (channel) {
    return await chromium.launch({ channel, headless: true });
  }

  return await chromium.launch({ headless: true });
}

/**
 * Parse the final JSON object emitted by the PHP fixture CLI.
 *
 * Laravel bootstrap hooks may write diagnostic text to stdout before the
 * fixture manager writes its JSON result. Parse the structured result rather
 * than treating harmless preceding output as part of the JSON document.
 * A missing/invalid result still fails the test; execSync also propagates any
 * non-zero PHP exit status before this parser is reached.
 */
function parseFixtureCommandOutput(stdout, operation) {
  const lines = stdout.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);

  for (let lineIndex = lines.length - 1; lineIndex >= 0; lineIndex -= 1) {
    const line = lines[lineIndex];
    const firstObject = line.indexOf("{");

    if (firstObject === -1) continue;

    try {
      const data = JSON.parse(line.slice(firstObject));
      if (data && typeof data === "object" && !Array.isArray(data)) {
        const prefix = line.slice(0, firstObject);
        const precedingLines = lines.slice(0, lineIndex);

        if (prefix || precedingLines.length > 0) {
          const diagnostic = [...precedingLines, prefix].filter(Boolean).join(" ").slice(0, 500);
          console.warn(`⚠ ${operation} emitted non-JSON stdout before its result: ${diagnostic}`);
        }

        return data;
      }
    } catch {
      // Continue searching earlier lines for the fixture command's JSON result.
    }
  }

  throw new Error(
    `${operation} did not emit a valid JSON object. Output: ${stdout.trim().slice(0, 1200)}`
  );
}

/**
 * Setup an isolated E2E test fixture in backend.
 */
function setupFixture() {
  console.log("Setting up isolated E2E test fixture in backend...");
  const stdout = execSync(`php "${FIXTURE_PHP}" setup`, {
    encoding: "utf8",
    timeout: 30000,
  });
  const data = parseFixtureCommandOutput(stdout, "E2E fixture command");
  console.log(`✓ Isolated fixture created: Center ID ${data.centerId} (${data.centerSlug}), Lesson ID ${data.lessonId}`);
  return data;
}

/**
 * Teardown the isolated fixture in backend.
 * Propagates any teardown failure and asserts status is 'cleaned'.
 */
function teardownFixture(centerId) {
  if (!centerId) return;
  console.log(`Tearing down isolated fixture Center ID ${centerId}...`);
  const stdout = execSync(`php "${FIXTURE_PHP}" teardown ${centerId}`, {
    encoding: "utf8",
    timeout: 30000,
  });
  const data = parseFixtureCommandOutput(stdout, "E2E fixture command");
  if (data.status !== "cleaned" || Number(data.centerId) !== Number(centerId)) {
    throw new Error(`Teardown validation failed: status=${data.status}, centerId=${data.centerId}`);
  }
  console.log(`✓ Teardown complete: Center ID ${data.centerId} cleanly removed.`);
}

async function checkService(name, url) {
  try {
    const response = await fetch(url, {
      signal: AbortSignal.timeout(5000),
      redirect: "manual",
    });

    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`);
    }

    console.log(`✓ ${name} is reachable: ${url}`);
  } catch (error) {
    throw new Error(
      `${name} is not available at ${url}. `
      + `Start the required server before running acceptance tests.`,
      { cause: error }
    );
  }
}

async function verifyRequiredServices() {
  console.log("\nPreflight: checking application servers...");

  await checkService(
    "Next.js Frontend",
    `${BASE_URL}/login`
  );

  await checkService(
    "Laravel Backend",
    `${API_URL}/api/auth/csrf-cookie`
  );

  console.log("✓ All required application services are ready.");
}

async function main() {
  console.log("=================================================");
  console.log("G5.2.1 Production-Grade Reliable Browser Acceptance Suite");
  console.log("=================================================");

  let fixture = null;
  let browser = null;
  let primaryError = null;
  let authoredExercise = null;
  const intentionalAcceptanceFailures = new Set();
  const consoleErrors = [];
  const failedRequests = [];
  const successfulGetResponses = [];

  function trackPageResponse(pageName, response) {
    const request = response.request();
    const entry = {
      page: pageName,
      url: response.url(),
      method: request.method(),
      status: response.status(),
    };

    if (response.status() >= 400 && !response.url().includes("/favicon.ico")) {
      failedRequests.push(entry);
    } else if (request.method() === "GET" && response.status() === 200) {
      successfulGetResponses.push(entry);
    }
  }

  try {
    // 1. Validate frontend and backend first.
    await verifyRequiredServices();

    // 2. Launch browser before touching the database.
    browser = await launchBrowser();

    // 3. Create isolated fixture only after prerequisites pass.
    fixture = setupFixture();

    // -----------------------------------------------------------------------
    // ASSERTION 0: Public assistant conversation ownership through the proxy
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 0] Public assistant HttpOnly conversation cookie...");
    const assistantContext = await browser.newContext();
    const assistantPage = await assistantContext.newPage();
    await assistantPage.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });

    const assistantFirst = await assistantPage.evaluate(async (centerSlug) => {
      const response = await fetch(`/api/public/centers/${encodeURIComponent(centerSlug)}/assistant/messages`, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ message: "Hello, I need general course information.", locale: "en" }),
      });
      return { status: response.status, body: await response.json() };
    }, fixture.centerSlug);

    assert.equal(assistantFirst.status, 200, "Public assistant creates a website conversation through the same-origin proxy.");
    const assistantConversationId = assistantFirst.body.data.conversation_id;
    assert.ok(typeof assistantConversationId === "string", "Public assistant returns a conversation UUID.");
    assert.equal(assistantFirst.body.data.conversation_token, undefined, "The bearer secret is not exposed in JSON.");

    const assistantCookieName = `ecole_assistant_${assistantConversationId}`;
    const assistantCookies = await assistantContext.cookies(`${BASE_URL}/api/public/centers/${encodeURIComponent(fixture.centerSlug)}/assistant/messages`);
    const assistantCookie = assistantCookies.find((cookie) => cookie.name === assistantCookieName);
    assert.ok(assistantCookie, "The same-origin proxy forwards the assistant conversation cookie.");
    assert.equal(assistantCookie.httpOnly, true, "The assistant conversation cookie is HttpOnly.");
    assert.equal(assistantCookie.sameSite, "Lax", "The assistant conversation cookie uses SameSite=Lax.");
    assert.equal(assistantCookie.path, `/api/public/centers/${fixture.centerSlug}/assistant/messages`, "The cookie is scoped to the center assistant endpoint.");

    const assistantFollowUp = await assistantPage.evaluate(async ({ centerSlug, conversationId }) => {
      const response = await fetch(`/api/public/centers/${encodeURIComponent(centerSlug)}/assistant/messages`, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ message: "What about the price?", locale: "en", conversation_id: conversationId }),
      });
      return { status: response.status, body: await response.json() };
    }, { centerSlug: fixture.centerSlug, conversationId: assistantConversationId });

    assert.equal(assistantFollowUp.status, 200, "The browser automatically sends the HttpOnly cookie for a valid follow-up.");
    assert.equal(assistantFollowUp.body.data.conversation_id, assistantConversationId, "The follow-up remains in the same visitor-owned conversation.");

    const assistantWithoutCookie = await assistantPage.evaluate(async ({ centerSlug, conversationId }) => {
      const response = await fetch(`/api/public/centers/${encodeURIComponent(centerSlug)}/assistant/messages`, {
        method: "POST",
        credentials: "omit",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ message: "Try to reuse the conversation.", locale: "en", conversation_id: conversationId }),
      });
      return response.status;
    }, { centerSlug: fixture.centerSlug, conversationId: assistantConversationId });

    assert.equal(assistantWithoutCookie, 404, "A conversation UUID alone cannot be reused without its HttpOnly cookie.");

    // Exercise the real public widget, not only its underlying API endpoint.
    await assistantPage.route("**/api/public/centers/assistant-e2e/assistant/messages", async (route) => {
      if (route.request().method() !== "POST") {
        await route.continue();
        return;
      }

      await route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({
          data: {
            conversation_id: "widget-e2e-conversation",
            answer: "The E2E assistant response is working.",
            status: "answered_from_faq",
            sources: [],
          },
        }),
      });
    });

    await assistantPage.goto(`${BASE_URL}/`, { waitUntil: "domcontentloaded" });
    const openAssistant = assistantPage.getByRole("button", { name: "Open assistant", exact: true });
    await openAssistant.waitFor({ state: "visible", timeout: 10000 });
    await openAssistant.click();

    const assistantPanel = assistantPage.getByRole("region", { name: "Center assistant" });
    await assistantPanel.waitFor({ state: "visible" });
    const assistantInput = assistantPanel.getByPlaceholder("Type your question…");
    await assistantInput.fill("What courses are available?");
    await assistantPanel.getByRole("button", { name: "Send", exact: true }).click();

    await assistantPanel.getByText("The E2E assistant response is working.", { exact: true })
      .waitFor({ state: "visible", timeout: 10000 });
    assert.equal(
      await assistantPanel.getByText("What courses are available?", { exact: true }).count(),
      1,
      "The widget displays the visitor's submitted question."
    );
    console.log("✓ Public assistant widget opens, accepts a question, and renders the assistant response.");

    await assistantContext.close();
    console.log("✓ Public assistant conversation ownership and proxy cookie behavior verified.");

    // Continue with existing admin/student workflows...

    // -----------------------------------------------------------------------
    // ASSERTION 1: Admin Authentication
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 1] Admin Authentication...");
    const adminContext = await browser.newContext();
    const adminPage = await adminContext.newPage();

    // Keep provider pages deterministic: this acceptance verifies our URLs,
    // authorization, persistence, and iframe wiring, not third-party playback.
    await adminPage.route("https://www.youtube-nocookie.com/**", (route) =>
      route.fulfill({
        status: 200,
        contentType: "text/html",
        body: "<!doctype html><title>Mock YouTube player</title>",
      })
    );
    await adminPage.route("https://drive.google.com/**", (route) =>
      route.fulfill({
        status: 200,
        contentType: "text/html",
        body: "<!doctype html><title>Mock Drive preview</title>",
      })
    );

    adminPage.on("console", (msg) => {
      if (msg.type() === "error") consoleErrors.push(`[Admin Browser Error] ${msg.text()}`);
    });
    adminPage.on("pageerror", (err) => {
      consoleErrors.push(`[Admin Page Error] ${err.message}`);
    });
    adminPage.on("response", (resp) => trackPageResponse("admin", resp));
    adminPage.on("dialog", async (dialog) => {
      console.log(`[Admin Dialog] Auto-accepting dialog: "${dialog.message()}"`);
      await dialog.accept();
    });

    await adminPage.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });

    const csrfProbe = await adminPage.evaluate(async () => {
      const response = await fetch("/api/auth/csrf-cookie", {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      const xsrfCookie = document.cookie
        .split("; ")
        .find((cookie) => cookie.startsWith("XSRF-TOKEN="));
      return { status: response.status, xsrfCookie: Boolean(xsrfCookie) };
    });
    assert.ok([200, 204].includes(csrfProbe.status), "Same-origin CSRF endpoint responds successfully through the Next.js proxy.");
    assert.equal(csrfProbe.xsrfCookie, true, "The proxied CSRF response stores the readable XSRF cookie.");

    await adminPage.route("https://accounts.google.com/**", (route) =>
      route.fulfill({ status: 200, contentType: "text/html", body: "<!doctype html><title>Mock Google sign-in</title>" })
    );
    const googleRedirectPromise = adminPage.waitForResponse((response) =>
      new URL(response.url()).pathname === "/api/auth/google/redirect" && response.request().method() === "GET",
      { timeout: 15000 }
    );
    await adminPage.getByRole("button", { name: "Sign in with Google" }).click();
    const googleRedirectResponse = await googleRedirectPromise;
    assert.ok([301, 302, 303, 307, 308].includes(googleRedirectResponse.status()), "Google auth endpoint returns a redirect.");
    const googleLocation = googleRedirectResponse.headers().location;
    assert.ok(googleLocation && new URL(googleLocation).hostname === "accounts.google.com", "Google auth redirect targets Google's OAuth host.");
    await adminPage.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });

    await adminPage.fill('input[name="email"]', fixture.adminEmail);
    await adminPage.fill('input[name="password"]', fixture.adminPassword);

    const loginResponsePromise = adminPage.waitForResponse(
      (resp) => {
        const url = new URL(resp.url());

        return (
          url.pathname === "/api/auth/login" &&
          resp.request().method() === "POST"
        );
      },
      { timeout: 15000 }
    );

    await adminPage.click('button[type="submit"]');

    const loginResponse = await loginResponsePromise;

    const loginBody = await loginResponse.text();

    assert.equal(
      loginResponse.status(),
      200,
      `Login failed: HTTP ${loginResponse.status()}\n${loginBody}`
    );
    assert.ok(loginResponse.request().headers()["x-xsrf-token"], "Login sends the stored CSRF token through the same-origin proxy.");

    const authenticatedMe = await adminPage.evaluate(async () => {
      const response = await fetch("/api/auth/me", { credentials: "include", headers: { Accept: "application/json" } });
      return { status: response.status, body: await response.json() };
    });
    assert.equal(authenticatedMe.status, 200, "Authenticated /api/auth/me succeeds through the proxy.");
    assert.equal((authenticatedMe.body.user ?? authenticatedMe.body).email, fixture.adminEmail, "Authenticated /me returns the logged-in admin.");

    const expectedAdminDashboardPath = `/admin/centers/${encodeURIComponent(fixture.centerSlug)}/dashboard`;
    await adminPage.waitForURL(
      (url) => url.pathname === expectedAdminDashboardPath,
      { waitUntil: "domcontentloaded", timeout: 10000 }
    );
    console.log("✓ Center admin authenticated successfully. Landed at:", adminPage.url());

    // -----------------------------------------------------------------------
    // ASSERTION 2: Placement assessment admin workspaces (desktop + mobile)
    // -----------------------------------------------------------------------
    console.log("\\n[Assertion 2] Placement assessment admin workspaces...");
    const placementBankUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-item-bank`;
    const bankResponse = await adminPage.goto(placementBankUrl, { waitUntil: "networkidle" });
    assert.equal(bankResponse.status(), 200, "Placement item bank route returns HTTP 200.");
    await adminPage.getByRole("heading", { name: "Placement item bank", level: 1 }).waitFor({ state: "visible" });
    await adminPage.getByRole("heading", { name: "Search and filters", level: 2 }).waitFor({ state: "visible" });
    await adminPage.getByRole("heading", { name: "Bank items", level: 2 }).waitFor({ state: "visible" });
    await adminPage.getByRole("heading", { name: "Author a bank item", level: 2 }).waitFor({ state: "visible" });
    await adminPage.screenshot({ path: "playwright-placement-item-bank-desktop.png", fullPage: true });

    const bankDesktopLayout = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(bankDesktopLayout.horizontalOverflow, false, "Placement item bank has no desktop horizontal overflow.");

    await adminPage.setViewportSize({ width: 390, height: 844 });
    await adminPage.reload({ waitUntil: "networkidle" });
    await adminPage.getByRole("heading", { name: "Placement item bank", level: 1 }).waitFor({ state: "visible" });
    await adminPage.getByRole("heading", { name: "Search and filters", level: 2 }).waitFor({ state: "visible" });
    await adminPage.screenshot({ path: "playwright-placement-item-bank-mobile.png", fullPage: true });
    const bankMobileLayout = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(bankMobileLayout.horizontalOverflow, false, "Placement item bank has no mobile horizontal overflow.");

    await adminPage.setViewportSize({ width: 1440, height: 1000 });
    const placementTestsUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-tests`;
    const placementTestsResponse = await adminPage.goto(placementTestsUrl, { waitUntil: "networkidle" });
    assert.equal(placementTestsResponse.status(), 200, "Placement test directory route returns HTTP 200.");
    await adminPage.getByRole("heading", { name: "Placement tests", level: 1 }).waitFor({ state: "visible" });
    assert.equal(await adminPage.getByRole("heading", { name: "New placement test", level: 2 }).count(), 0,
      "Opening the route shows the directory without implicitly opening an empty builder.");
    await adminPage.getByRole("button", { name: "Create test", exact: true }).waitFor({ state: "visible" });
    const placementDirectoryDesktop = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.ok(placementDirectoryDesktop.viewportWidth >= 1200, "Placement directory desktop evidence uses a desktop viewport.");
    assert.equal(placementDirectoryDesktop.horizontalOverflow, false, "Placement test directory has no desktop horizontal overflow.");
    await adminPage.screenshot({ path: "playwright-placement-test-directory-desktop.png", fullPage: true });

    await adminPage.getByRole("button", { name: "Create test", exact: true }).click();
    await adminPage.getByRole("heading", { name: "New placement test", level: 2 }).waitFor({ state: "visible" });
    const placementBuilderDesktop = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(placementBuilderDesktop.horizontalOverflow, false, "Placement builder has no desktop horizontal overflow.");
    await adminPage.screenshot({ path: "playwright-placement-test-builder-desktop.png", fullPage: true });

    await adminPage.setViewportSize({ width: 390, height: 844 });
    await adminPage.reload({ waitUntil: "networkidle" });
    await adminPage.getByRole("heading", { name: "Placement tests", level: 1 }).waitFor({ state: "visible" });
    assert.equal(await adminPage.getByRole("heading", { name: "New placement test", level: 2 }).count(), 0,
      "Reloading the mobile directory returns to the directory state.");
    const placementDirectoryMobile = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(placementDirectoryMobile.viewportWidth, 390, "Placement directory mobile evidence uses a 390px viewport.");
    assert.equal(placementDirectoryMobile.horizontalOverflow, false, "Placement test directory has no mobile horizontal overflow.");
    await adminPage.screenshot({ path: "playwright-placement-test-directory-mobile.png", fullPage: true });

    await adminPage.getByRole("button", { name: "Create test", exact: true }).click();
    await adminPage.getByRole("heading", { name: "New placement test", level: 2 }).waitFor({ state: "visible" });
    const placementBuilderMobile = await adminPage.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }));
    assert.equal(placementBuilderMobile.horizontalOverflow, false, "Placement builder has no mobile horizontal overflow.");
    await adminPage.screenshot({ path: "playwright-placement-test-builder-mobile.png", fullPage: true });
    await adminPage.setViewportSize({ width: 1440, height: 1000 });


    // -----------------------------------------------------------------------
    // ASSERTION 2: Opening Lesson Editor
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 2] Opening Lesson Editor for Isolated Lesson...");
    const lessonEditorUrl = `${BASE_URL}/admin/learning/centers/${fixture.centerSlug}/courses/${fixture.courseSlug}/lessons/${fixture.lessonId}`;

    const lessonPageRes = await adminPage.goto(lessonEditorUrl, { waitUntil: "networkidle" });
    assert.equal(lessonPageRes.status(), 200, "Lesson editor page returned HTTP 200");
    await adminPage.waitForSelector("h1", { state: "visible" });
    await adminPage.waitForSelector('h2:has-text("Content Composer")', { state: "visible" });

    // Check H1 and H2 hierarchy
    const h1Heading = await adminPage.locator("h1").first().innerText();
    assert.ok(h1Heading.includes("E2E Lesson"), `H1 contains lesson title: ${h1Heading}`);

    const h2Elements = await adminPage.locator("h2").allInnerTexts();
    assert.ok(h2Elements.some((h) => /Content Composer/i.test(h)), "H2 'Content Composer' is present");
    assert.ok(h2Elements.some((h) => /Curriculum Timeline/i.test(h)), "H2 'Curriculum Timeline' is present");
    assert.ok(h2Elements.some((h) => /Revision History/i.test(h)), "H2 'Revision History' is present");
    console.log("✓ Lesson editor loaded with proper semantic heading hierarchy.");

    // -----------------------------------------------------------------------
    // ASSERTION 3: Creating a Draft Revision
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 3] Ensuring Draft Revision exists...");
    const createDraftBtn = adminPage.locator('button:has-text("Create New Draft"), button:has-text("Create draft")');
    if ((await createDraftBtn.count()) > 0 && (await createDraftBtn.first().isVisible())) {
      const draftApiPromise = adminPage.waitForResponse(
        (resp) => resp.url().includes("/revisions") && (resp.status() === 201 || resp.status() === 200)
      );
      await createDraftBtn.first().click();
      await draftApiPromise;
    }
    await adminPage.waitForSelector('text=Draft', { timeout: 5000 });
    console.log("✓ Draft revision is active for editing.");

    // -----------------------------------------------------------------------
    // ASSERTIONS 4 & 5: Editing Rich Text with Formatting (Bold, Italic, Headings, Lists)
    // -----------------------------------------------------------------------
    console.log("\n[Assertions 4 & 5] Editing Rich Text with TipTap formatting...");
    const addTextBtn = adminPage.locator('button:has-text("+ Add Text")');
    await addTextBtn.click();

    await adminPage.waitForSelector(".ProseMirror", { state: "visible" });
    const editor = adminPage.locator(".ProseMirror");
    await editor.click();
    await editor.fill("G5.2.1 Rigorous Production Acceptance: Verifying persisted TipTap formatting.");

    // Select text and apply Bold formatting
    await adminPage.keyboard.press("Control+A");
    const boldBtn = adminPage.locator('button[aria-label="Bold"]');
    assert.ok((await boldBtn.count()) > 0, "Bold formatting control present");
    await boldBtn.click();

    // Verify the current block-style selector and apply a real H1 heading.
    const blockStyleTrigger = adminPage.locator('button[aria-haspopup="listbox"]');
    assert.equal(await blockStyleTrigger.count(), 1, "Block style selector is present");
    await blockStyleTrigger.click();

    const documentTitleOption = adminPage
      .locator('[role="listbox"] [role="option"]')
      .filter({ hasText: "Document Title" });
    assert.equal(await documentTitleOption.count(), 1, "Block style menu includes the H1 Document Title option");
    await documentTitleOption.click();

    const editorH1 = editor.locator("h1");
    await editorH1.waitFor({ state: "visible" });
    assert.equal(
      (await editorH1.innerText()).trim(),
      "G5.2.1 Rigorous Production Acceptance: Verifying persisted TipTap formatting.",
      "Selecting Document Title applies an H1 node to the selected text"
    );

    // Verify formatting mark buttons
    const italicBtn = adminPage.locator('button[aria-label="Italic"]');
    const listBtn = adminPage.locator('button[aria-label="Bulleted list"]');
    assert.ok((await italicBtn.count()) > 0, "Italic formatting control present");
    assert.ok((await listBtn.count()) > 0, "List formatting control present");
    console.log("✓ Rich text editor formatting controls verified and formatting applied.");

    // -----------------------------------------------------------------------
    // ASSERTIONS 6 & 7: Saving Text Block and Verifying Persistence Across Reload
    // -----------------------------------------------------------------------
    console.log("\n[Assertions 6 & 7] Saving text block and testing reload persistence...");
    const saveTextBlockPromise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/blocks/text") && (resp.status() === 201 || resp.status() === 200)
    );
    await adminPage.click('button:has-text("Insert Text Block")');
    const textSaveRes = await saveTextBlockPromise;
    assert.ok(textSaveRes.status() === 201 || textSaveRes.status() === 200, "Text block API saved successfully");

    // Reload page
    await adminPage.reload({ waitUntil: "networkidle" });
    await adminPage.waitForSelector("main", { state: "visible" });
    const timelineAfterReload = await adminPage.locator("main").innerText();
    assert.ok(
      timelineAfterReload.includes("G5.2.1 Rigorous Production Acceptance"),
      "Persisted text block formatting survived reload!"
    );
    const persistedH1 = adminPage.locator("main h1").filter({
      hasText: "G5.2.1 Rigorous Production Acceptance",
    });
    assert.equal(await persistedH1.count(), 1, "H1 block style persisted after reload");

    // Verify formatting tag in rendered DOM
    const strongElement = adminPage.locator("strong");
    assert.ok((await strongElement.count()) > 0, "Strong tag persisted in rendered DOM across reload!");
    console.log("✓ Text block formatting verified persistent across reload in DOM.");

    // -----------------------------------------------------------------------
    // ASSERTION 8: Adding a Media Block
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 8] Adding Media Block from pre-created asset...");
    const addMediaBtn = adminPage.locator('button:has-text("+ Add Media")');
    await addMediaBtn.click();
    await adminPage.waitForSelector('h3:has-text("Add Media Block")', { timeout: 5000 });

    const assetSelect = adminPage.locator('select').filter({ hasText: 'Choose an uploaded asset' });
    await assetSelect.waitFor({ state: "visible" });
    await assetSelect.selectOption(String(fixture.imageAssetId || fixture.assetId));

    const attachMediaBtn = adminPage.locator('button:has-text("Insert Selected Media")');
    await attachMediaBtn.waitFor({ state: "visible" });
    const saveMediaPromise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/blocks/media") && (resp.status() === 201 || resp.status() === 200)
    );
    await attachMediaBtn.click();
    const mediaRes = await saveMediaPromise;
    assert.ok(mediaRes.status() === 201 || mediaRes.status() === 200, "Media block API returned success");
    console.log("✓ Media block attached via API.");

    await adminPage.locator('button:has-text("+ Add Media")').click();
    await adminPage.waitForSelector('h3:has-text("Add Media Block")', { timeout: 5000 });
    const pdfAssetSelect = adminPage.locator('select').filter({
      hasText: "Choose an uploaded asset",
    });
    await pdfAssetSelect.selectOption(String(fixture.pdfAssetId));
    const attachPdfPromise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/blocks/media") && (resp.status() === 201 || resp.status() === 200)
    );
    await adminPage.locator('button:has-text("Insert Selected Media")').click();
    const attachPdfResponse = await attachPdfPromise;
    assert.ok(
      attachPdfResponse.status() === 201 || attachPdfResponse.status() === 200,
      "Downloadable PDF is attached to the lesson revision."
    );

    const youtubeTitle = "Acceptance YouTube Video";
    const driveTitle = "Acceptance Google Drive Video";
    const externalVideoTitles = new Set([youtubeTitle, driveTitle]);

    async function addExternalVideo({ provider, url, title, caption }) {
      await adminPage.locator('button:has-text("+ Add Media")').click();
      await adminPage.waitForSelector('h3:has-text("Add Media Block")', { timeout: 5000 });

      const typeSelect = adminPage.locator("select").filter({
        has: adminPage.locator(`option[value="${provider}"]`),
      }).first();
      await typeSelect.selectOption(provider);
      await adminPage.locator('input[type="url"]').fill(url);
      await adminPage.locator('input[placeholder="e.g. Vocabulary Worksheet"]').fill(title);
      await adminPage.locator("textarea").last().fill(caption);

      if (provider === "youtube") {
        await adminPage.locator('input[type="url"]').fill(
          "https://youtube.com.evil.test/watch?v=M7lc1UVf-VE"
        );
        const rejectedRequest = adminPage.waitForResponse(
          (response) => {
            const requestUrl = new URL(response.url());
            return requestUrl.pathname.endsWith("/assets/external-video")
              && response.request().method() === "POST";
          },
          { timeout: 15000 }
        );
        await adminPage.locator('button:has-text("Add External Video")').click();
        const rejectedResponse = await rejectedRequest;
        const rejectedBody = await rejectedResponse.text();
        assert.equal(
          rejectedResponse.status(),
          422,
          `Deceptive YouTube host should be rejected: HTTP ${rejectedResponse.status()}\n${rejectedBody}`
        );
        await adminPage.locator('[role="alert"]').filter({ hasText: /YouTube/i }).waitFor({ state: "visible" });
        await adminPage.locator('input[type="url"]').fill(url);
      }

      const createRequest = adminPage.waitForResponse(
        (response) => {
          const requestUrl = new URL(response.url());
          return requestUrl.pathname.endsWith("/assets/external-video")
            && response.request().method() === "POST";
        },
        { timeout: 15000 }
      );
      await adminPage.locator('button:has-text("Add External Video")').click();
      const createResponse = await createRequest;
      const createBody = await createResponse.text();
      assert.equal(
        createResponse.status(),
        201,
        `Adding ${provider} asset failed: HTTP ${createResponse.status()}\n${createBody}`
      );
      const asset = (JSON.parse(createBody).data ?? JSON.parse(createBody));

      const previewSection = adminPage.getByText("Preview selected video", { exact: true }).locator("xpath=..");
      const previewButton = previewSection.getByRole("button", { name: "Load video" });
      await previewButton.waitFor({ state: "visible", timeout: 10000 });
      const accessRequest = adminPage.waitForResponse(
        (response) => {
          const requestUrl = new URL(response.url());
          return requestUrl.pathname.endsWith(`/assets/${asset.id}/access`)
            && response.request().method() === "GET";
        },
        { timeout: 15000 }
      );
      await previewButton.click();
      const accessResponse = await accessRequest;
      const accessBody = await accessResponse.text();
      assert.equal(
        accessResponse.status(),
        200,
        `Preview access failed: HTTP ${accessResponse.status()}\n${accessBody}`
      );
      const access = (JSON.parse(accessBody).data ?? JSON.parse(accessBody));
      assert.equal(access.type, "external_video");
      assert.equal(access.provider, provider);
      assert.ok(access.embed_url.startsWith("https://"));
      await adminPage.locator(`iframe[title="${title}"]`).waitFor({ state: "visible" });

      const mediaRequest = adminPage.waitForResponse(
        (response) => response.url().includes("/blocks/media")
          && response.request().method() === "POST",
        { timeout: 15000 }
      );
      await adminPage.locator('button:has-text("Insert Selected Media")').click();
      const mediaResponse = await mediaRequest;
      const mediaBody = await mediaResponse.text();
      assert.equal(
        mediaResponse.status(),
        201,
        `Inserting ${provider} video failed: HTTP ${mediaResponse.status()}\n${mediaBody}`
      );
      await adminPage.waitForSelector('h3:has-text("Add Media Block")', { state: "hidden" });

      return { assetId: asset.id, access };
    }

    console.log("\n[Assertion 8a] Adding, previewing, and inserting YouTube video...");
    await addExternalVideo({
      provider: "youtube",
      url: "https://www.youtube.com/watch?v=M7lc1UVf-VE",
      title: youtubeTitle,
      caption: "YouTube video acceptance caption.",
    });
    console.log("✓ YouTube asset created, safely previewed, and inserted into the draft.");

    console.log("\n[Assertion 8b] Adding, previewing, and inserting Google Drive video...");
    const driveFileId = "1AbCdEfGhIjKlMnOpQrStUvWxYz123456";
    await addExternalVideo({
      provider: "google_drive",
      url: `https://drive.google.com/file/d/${driveFileId}/view?usp=sharing`,
      title: driveTitle,
      caption: "Google Drive video acceptance caption.",
    });
    console.log("✓ Google Drive asset created, safely previewed, and inserted into the draft.");

    // -----------------------------------------------------------------------
    // ASSERTION 9: Open the dedicated Exercise Draft Builder
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 9] Opening the dedicated Exercise Draft Builder...");
    await adminPage.getByRole("button", { name: "Exercise Drafts", exact: true }).waitFor({ state: "visible", timeout: 10000 });

    
    // -----------------------------------------------------------------------
    // ASSERTION 10: Reordering Blocks via UI and Verifying Persisted Order
    // -----------------------------------------------------------------------
    
    console.log(
      "\n[Assertion 10] Testing Block Reordering in Timeline via Accessible UI..."
    );
    
    console.log("\n[Assertion 9a] Admin exercise draft lifecycle and all five question types...");
    authoredExercise = await verifyAdminExerciseDraftBuilder(
      adminPage,
      fixture,
      intentionalAcceptanceFailures
    );
    console.log("âœ“ Draft saved/reopened/edited; IDs, validation, failed-save recovery, preview, publication, and lesson insertion verified.");

    const dragHandles = adminPage.locator(
      'button[aria-label^="Reorder"]'
    );

    const dragCount = await dragHandles.count();
    
    assert.ok(
      dragCount >= 2,
      `Timeline has ${dragCount} blocks ready for reordering`
    );
    
    // Read canonical order before interaction.
    const draftBeforeReorder = await adminPage.evaluate(
      async ({ apiUrl, centerSlug, courseSlug, lessonId }) => {
        const response = await fetch(
          `${apiUrl}/api/centers/${centerSlug}/admin/courses/${courseSlug}/lessons/${lessonId}/content`,
          {
            credentials: "include",
            headers: {
              Accept: "application/json",
            },
          }
        );
    
        if (!response.ok) {
          throw new Error(
            `Cannot retrieve draft before reorder: HTTP ${response.status}`
          );
        }
    
        const json = await response.json();
        const payload = json.data ?? json;
    
        return payload.draft_revision;
      },
      {
        apiUrl: BASE_URL,
        centerSlug: fixture.centerSlug,
        courseSlug: fixture.courseSlug,
        lessonId: fixture.lessonId,
      }
    );
    
    assert.ok(
      draftBeforeReorder &&
      draftBeforeReorder.blocks.length >= 2,
      "Draft must contain multiple blocks."
    );
    
    const originalBlockIds = draftBeforeReorder.blocks.map(
      (block) => Number(block.id)
    );
    
    // Move the first block down by one position.
    const expectedOrderedIds = [...originalBlockIds];
    
    const [movedId] = expectedOrderedIds.splice(0, 1);
    
    expectedOrderedIds.splice(1, 0, movedId);
    
    assert.notDeepEqual(
      expectedOrderedIds,
      originalBlockIds,
      "Expected order must differ from the original order."
    );
    
    // Locate the first accessible drag handle.
    const firstHandle = dragHandles.first();
    
    await firstHandle.waitFor({
      state: "visible",
      timeout: 10000,
    });
    
    // Detect disabled controls before attempting keyboard interaction.
    assert.equal(
      await firstHandle.isEnabled(),
      true,
      "Reorder handle is disabled. Check isSubmitting and hasUnsavedChanges."
    );
    
    await firstHandle.focus();
    
    const focused = await firstHandle.evaluate(
      (element) => document.activeElement === element
    );
    
    assert.equal(
      focused,
      true,
      "Reorder handle did not receive keyboard focus."
    );
    
    // IMPORTANT:
    // Match the endpoint and method only.
    // Do not filter by HTTP 200 here, otherwise a 422 or 500
    // is hidden and becomes a misleading timeout.
    const reorderResponsePromise = adminPage.waitForResponse(
      (response) => {
        const url = new URL(response.url());
    
        return (
          url.pathname.endsWith("/blocks/order") &&
          response.request().method() === "PUT"
        );
      },
      {
        timeout: 15000,
      }
    );
    
    // Move the keyboard drag pointer until the adjacent block is the active
    // drop target. A fixed number of arrow presses is layout-dependent.
    const secondBlockArticle = dragHandles
      .nth(1)
      .locator("xpath=ancestor::article[1]");
    await adminPage.keyboard.press("Space");
    let adjacentBlockIsDropTarget = false;
    for (let step = 0; step < 40; step += 1) {
      await adminPage.keyboard.press("ArrowDown");
      adjacentBlockIsDropTarget = await secondBlockArticle.evaluate(
        (element) => element.className.includes("before:bg-[#0e8988]")
      );
      if (adjacentBlockIsDropTarget) break;
    }

    if (!adjacentBlockIsDropTarget) {
      await adminPage.keyboard.press("Escape");
    }
    assert.ok(
      adjacentBlockIsDropTarget,
      "Keyboard drag did not reach the immediately following block."
    );
    await adminPage.keyboard.press("Space");
    
    const capturedReorder = await reorderResponsePromise;
    
    // Read the response body before asserting its status,
    // so backend validation errors remain visible.
    const reorderResponseText = await capturedReorder.text();
    
    assert.equal(
      capturedReorder.status(),
      200,
      `Block reorder failed: HTTP ${capturedReorder.status()}\n${reorderResponseText}`
    );
    
    // Verify the exact request payload expected by Laravel.
    const reorderRequestBody =
      capturedReorder.request().postDataJSON();
    
    assert.ok(
      Array.isArray(reorderRequestBody.ordered_block_ids),
      "Request must contain ordered_block_ids."
    );
    
    assert.deepEqual(
      reorderRequestBody.ordered_block_ids.map(Number),
      expectedOrderedIds,
      "UI must submit the exact expected ordered_block_ids."
    );
    
    // Verify the canonical response returned by Laravel.
    const reorderResponseJson = JSON.parse(
      reorderResponseText
    );
    
    const returnedBlocks =
      reorderResponseJson.data ?? reorderResponseJson;
    
    assert.deepEqual(
      returnedBlocks.map((block) => Number(block.id)),
      expectedOrderedIds,
      "Backend must return the canonical reordered blocks."
    );
    
    console.log(
      "✓ UI keyboard interaction persisted the exact block order."
    );
    
    // -----------------------------------------------------------------------
    // Verify persistence after a real browser reload.
    // -----------------------------------------------------------------------
    
    await adminPage.reload({
      waitUntil: "networkidle",
    });
    
    const draftAfterReorder = await adminPage.evaluate(
      async ({ apiUrl, centerSlug, courseSlug, lessonId }) => {
        const response = await fetch(
          `${apiUrl}/api/centers/${centerSlug}/admin/courses/${courseSlug}/lessons/${lessonId}/content`,
          {
            credentials: "include",
            headers: {
              Accept: "application/json",
            },
          }
        );
    
        if (!response.ok) {
          throw new Error(
            `Cannot retrieve draft after reorder: HTTP ${response.status}`
          );
        }
    
        const json = await response.json();
        const payload = json.data ?? json;
    
        return payload.draft_revision;
      },
      {
        apiUrl: BASE_URL,
        centerSlug: fixture.centerSlug,
        courseSlug: fixture.courseSlug,
        lessonId: fixture.lessonId,
      }
    );
    
    assert.ok(
      draftAfterReorder,
      "Draft revision must remain available after reload."
    );
    
    const persistedBlockIds = draftAfterReorder.blocks.map(
      (block) => Number(block.id)
    );
    
    assert.notDeepEqual(
      persistedBlockIds,
      originalBlockIds,
      "Persisted order must differ from original order."
    );
    
    assert.deepEqual(
      persistedBlockIds,
      expectedOrderedIds,
      "Persisted order must exactly match the order submitted by the UI."
    );

    const expectedVideoTitleOrder = draftAfterReorder.blocks
      .filter((block) => block.block_type === "media" && externalVideoTitles.has(block.asset?.title))
      .map((block) => block.asset.title);
    assert.deepEqual(
      [...expectedVideoTitleOrder].sort(),
      [youtubeTitle, driveTitle].sort(),
      "Both external videos must persist in the ordered draft."
    );
    const editorAfterReload = await adminPage.locator("main").innerText();
    for (const title of externalVideoTitles) {
      assert.ok(
        editorAfterReload.includes(title),
        `Reloaded editor displays saved video ${title}.`
      );
    }
    
    console.log(
      "✓ Block ordering persisted across reload and matches the canonical API order."
    );
    












    // -----------------------------------------------------------------------
    // ASSERTION 11: Opening Student Preview
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 11] Opening Live Student Preview...");
    const previewTab = adminPage.locator('button:has-text("Live Student Preview")');
    await previewTab.click();
    await adminPage.waitForSelector('h1', { state: "visible", timeout: 10000 });

    const previewH1 = await adminPage.locator("h1").first().innerText();
    assert.ok(previewH1.length > 0, `Preview has proper semantic H1: ${previewH1}`);

    const previewBody = await adminPage.locator("main").innerText();
    assert.ok(
      previewBody.includes("G5.2.1 Rigorous Production Acceptance"),
      "Draft content rendered accurately in Live Student Preview"
    );
    console.log("✓ Live Student Preview verified.");

    // Switch back to editor
    await adminPage.locator('button:has-text("Content Editor")').click();
    await adminPage.waitForSelector('h2:has-text("Content Composer")', { timeout: 5000 });

    // -----------------------------------------------------------------------
    // ASSERTION 12: Viewing Revision History
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 12] Inspecting Revision History...");
    const historySection = adminPage.locator('h2:has-text("Revision History")');
    assert.ok(await historySection.isVisible(), "Revision History section is present");

    // -----------------------------------------------------------------------
    // ASSERTION 14: Publishing Lesson Revision
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 14] Publishing Draft Revision...");
    const publishBtn = adminPage.locator('button:has-text("Publish Version"), button:has-text("Publish revision")').first();
    assert.ok(await publishBtn.isVisible(), "Publish button is visible");

    const publishPromise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/publish") && resp.status() === 200
    );
    await publishBtn.click();
    const publishRes = await publishPromise;
    assert.equal(publishRes.status(), 200, "Publish API returned HTTP 200");
    await adminPage.waitForSelector('text=Published', { timeout: 5000 });
    console.log("✓ Revision published. Status displays 'Published'.");

    // -----------------------------------------------------------------------
    // ASSERTION 13: Restoring a Previous Revision as a New Draft
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 13] Restoring Published Revision as a New Draft...");
    const restoreBtn = adminPage.locator('button:has-text("Restore as new draft")').first();
    await restoreBtn.waitFor({ state: "visible" });
    assert.ok(!(await restoreBtn.isDisabled()), "Restore button is enabled now that draft is published");

    const restorePromise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/revisions") && (resp.status() === 201 || resp.status() === 200)
    );
    await restoreBtn.click();
    const restoreRes = await restorePromise;
    assert.ok(restoreRes.status() === 201 || restoreRes.status() === 200, "Restore API returned HTTP 200/201");
    await adminPage.waitForSelector('text=Draft', { timeout: 5000 });
    console.log("✓ Older revision restored as a new draft revision.");

    // Publish this revision as well so students have the final active lesson
    const publishV2Btn = adminPage.locator('button:has-text("Publish Version"), button:has-text("Publish revision")').first();
    await publishV2Btn.waitFor({ state: "visible" });
    const publishV2Promise = adminPage.waitForResponse(
      (resp) => resp.url().includes("/publish") && resp.status() === 200
    );
    await publishV2Btn.click();
    await publishV2Promise;
    console.log("✓ Final revision published for student access.");

    const logoutResult = await adminPage.evaluate(async () => {
      const xsrfCookie = document.cookie.split("; ").find((cookie) => cookie.startsWith("XSRF-TOKEN="));
      const xsrfToken = xsrfCookie ? decodeURIComponent(xsrfCookie.slice("XSRF-TOKEN=".length)) : "";
      const response = await fetch("/api/auth/logout", {
        method: "POST",
        credentials: "include",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          "X-XSRF-TOKEN": xsrfToken,
        },
        body: "{}",
      });
      const meResponse = await fetch("/api/auth/me", {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      return { logoutStatus: response.status, meStatus: meResponse.status };
    });
    assert.ok([200, 204].includes(logoutResult.logoutStatus), "Logout succeeds through the same-origin proxy.");
    assert.ok([401, 403].includes(logoutResult.meStatus), "Authenticated /me rejects the session after logout.");
    intentionalAcceptanceFailures.add(`${logoutResult.meStatus}:/api/auth/me`);
    console.log("Logout and post-logout authentication rejection verified through the proxy.");

    await adminContext.close();

    // -----------------------------------------------------------------------
    // ASSERTION 15: Student Authentication
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 15] Authenticating as Enrolled Student...");
    const studentContext = await browser.newContext();
    const studentPage = await studentContext.newPage();

    await studentPage.route("https://www.youtube-nocookie.com/**", (route) =>
      route.fulfill({
        status: 200,
        contentType: "text/html",
        body: "<!doctype html><title>Mock YouTube player</title>",
      })
    );
    await studentPage.route("https://drive.google.com/**", (route) =>
      route.fulfill({
        status: 200,
        contentType: "text/html",
        body: "<!doctype html><title>Mock Drive preview</title>",
      })
    );

    await studentPage.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });
    await studentPage.fill('input[name="email"]', fixture.studentEmail);
    await studentPage.fill('input[name="password"]', fixture.studentPassword);

    const studentLoginPromise = studentPage.waitForResponse(
      (resp) => resp.url().includes("/api/auth/login") && resp.status() === 200
    );
    await studentPage.click('button[type="submit"]');
    const studentLoginRes = await studentLoginPromise;
    assert.equal(studentLoginRes.status(), 200, "Student authentication returned HTTP 200");

    await studentPage.waitForURL((url) => !url.pathname.includes("/login"), { timeout: 10000 });
    console.log("✓ Enrolled student authenticated. Current URL:", studentPage.url());

    // -----------------------------------------------------------------------
    // ASSERTION 16: Mandatory Student Assessment Lifecycle & Media Retrieval
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 16] Student Lesson View, Media Retrieval, and Assessment Lifecycle Verification...");
    const studentLessonUrl = `${BASE_URL}/courses/${fixture.courseSlug}/learn/lessons/${fixture.lessonId}?center=${fixture.centerSlug}`;
    // Student images use autoPreviewImages by default, so the protected asset request
    // starts as soon as the lesson components mount. Register the waiter before navigation.
    const imageAccessPromise = studentPage.waitForResponse(
      (response) => {
        const url = new URL(response.url());
        return url.pathname.endsWith(`/assets/${fixture.imageAssetId}/access`)
          && response.request().method() === "GET";
      },
      { timeout: 15000 }
    );
    // Register the private-file waiter before navigation too: the browser may start
    // loading the lazy image as soon as its signed temporary URL is rendered.
    const imageFileResponsePromise = studentPage.waitForResponse(
      (response) => new URL(response.url()).pathname.includes("/private-storage/"),
      { timeout: 15000 }
    );
    const studentRes = await studentPage.goto(studentLessonUrl, { waitUntil: "networkidle" });
    assert.equal(studentRes.status(), 200, "Student lesson page returned HTTP 200");
    studentPage.on("console", (msg) => {
      if (msg.type() === "error") consoleErrors.push(`[Student Browser Error] ${msg.text()}`);
    });
    studentPage.on("pageerror", (err) => {
      consoleErrors.push(`[Student Page Error] ${err.message}`);
    });
    studentPage.on("response", (resp) => trackPageResponse("student", resp));

    const studentMain = await studentPage.locator("main").innerText();
    assert.ok(
      studentMain.includes("G5.2.1 Rigorous Production Acceptance"),
      "Student sees the published revision text content!"
    );

    const renderedVideoTitles = (await studentPage.locator("article h3").allInnerTexts())
      .filter((title) => externalVideoTitles.has(title));
    assert.deepEqual(
      renderedVideoTitles,
      expectedVideoTitleOrder,
      "The student sees both external videos in the exact published order."
    );

    for (const title of expectedVideoTitleOrder) {
      const videoHeading = studentPage.locator("article h3").filter({ hasText: title });
      const videoCard = videoHeading.locator("xpath=ancestor::article[1]");
      const expectedProvider = title === youtubeTitle ? "youtube" : "google_drive";
      const accessRequest = studentPage.waitForResponse(
        (response) => {
          const requestUrl = new URL(response.url());
          return requestUrl.pathname.endsWith("/access")
            && response.request().method() === "GET";
        },
        { timeout: 15000 }
      );
      // Student video previews load automatically when the card approaches the viewport.
      // Scrolling the card into view exercises the real IntersectionObserver-driven flow.
      await videoCard.scrollIntoViewIfNeeded();
      const accessResponse = await accessRequest;
      const accessBody = await accessResponse.text();
      assert.equal(
        accessResponse.status(),
        200,
        `Student video access failed: HTTP ${accessResponse.status()}\n${accessBody}`
      );
      const access = (JSON.parse(accessBody).data ?? JSON.parse(accessBody));
      assert.equal(access.provider, expectedProvider);
      await videoCard.locator(`iframe[title="${title}"]`).waitFor({ state: "visible" });
    }
    console.log("✓ Student sees and can request playback for external videos in published order (provider pages mocked).");

    // 16a. Verify Media Retrieval (Image Asset)
    // The student lesson uses the compact automatic image preview; there is no
    // manual "View image" button. The access request was observed before navigation.
    const imageAccessResponse = await imageAccessPromise;
    const imageAccessBody = await imageAccessResponse.text();
    assert.equal(
      imageAccessResponse.status(),
      200,
      `Student image access failed: HTTP ${imageAccessResponse.status()}\n${imageAccessBody}`
    );
    const imgElement = studentPage.locator('img[alt="E2E Diagram Asset"]');
    await imgElement.waitFor({ state: "visible", timeout: 10000 });
    // The compact image uses loading="lazy"; move it into view if the browser
    // has not already requested the private file during initial page rendering.
    await imgElement.scrollIntoViewIfNeeded();
    const imageFileResponse = await imageFileResponsePromise;
    assert.equal(
      imageFileResponse.status(),
      200,
      `Student image file failed: HTTP ${imageFileResponse.status()}`
    );
    assert.match(imageFileResponse.headers()["content-type"] ?? "", /^image\/png/);
    await imgElement.evaluate((img) => img.decode());
    const imgLoaded = await imgElement.evaluate((img) => img.complete && img.naturalWidth > 0);
    assert.ok(imgLoaded, "Image 'E2E Diagram Asset' is fully loaded in DOM with naturalWidth > 0");
    const imgSrc = await imgElement.getAttribute("src");
    assert.ok(imgSrc && imgSrc.length > 0, "Image asset has valid src attribute in student view");
    console.log("✓ Student media image rendered and verified loaded (naturalWidth > 0).");

    // 16b. Authorized Student PDF Download Verification
    const authorizedPdfDownload = await studentPage.evaluate(async ({ apiUrl, centerSlug, courseSlug, lessonId, pdfAssetId }) => {
      const res = await fetch(
        `${apiUrl}/api/centers/${centerSlug}/courses/${courseSlug}/learn/lessons/${lessonId}/assets/${pdfAssetId}/download`,
        { credentials: "include" }
      );
      const buffer = await res.arrayBuffer();
      const bytes = new Uint8Array(buffer);
      const header = String.fromCharCode(...bytes.slice(0, 5));
      let binary = "";
      for (let i = 0; i < bytes.byteLength; i++) {
        binary += String.fromCharCode(bytes[i]);
      }
      return {
        status: res.status,
        length: bytes.length,
        header: header,
        base64: btoa(binary),
      };
    }, {
      apiUrl: BASE_URL,
      centerSlug: fixture.centerSlug,
      courseSlug: fixture.courseSlug,
      lessonId: fixture.lessonId,
      pdfAssetId: fixture.pdfAssetId,
    });
    assert.equal(authorizedPdfDownload.status, 200, "Authorized student PDF download returns HTTP 200");
    assert.equal(authorizedPdfDownload.header, "%PDF-", "Authorized student PDF starts with binary %PDF- header");
    assert.ok(authorizedPdfDownload.length > 100, `Authorized student PDF byte size must be > 100 bytes (got ${authorizedPdfDownload.length})`);

    const pdfDocument = await PDFDocument.load(Buffer.from(authorizedPdfDownload.base64, "base64"));
    assert.ok(pdfDocument.getPageCount() >= 1, "Downloaded PDF must contain at least one valid page");
    console.log(`✓ Authorized student PDF parsed successfully (${pdfDocument.getPageCount()} pages, ${authorizedPdfDownload.length} bytes).`);

    // 16c. Unenrolled User PDF Access Rejection
    const anonContext = await browser.newContext();
    const anonPage = await anonContext.newPage();
    await anonPage.goto(`${BASE_URL}/login`, { waitUntil: "networkidle" });
    const anonPdfDownload = await anonPage.evaluate(async ({ apiUrl, centerSlug, courseSlug, lessonId, pdfAssetId }) => {
      const res = await fetch(
        `${apiUrl}/api/centers/${centerSlug}/courses/${courseSlug}/learn/lessons/${lessonId}/assets/${pdfAssetId}/download`
      );
      return { status: res.status };
    }, {
      apiUrl: BASE_URL,
      centerSlug: fixture.centerSlug,
      courseSlug: fixture.courseSlug,
      lessonId: fixture.lessonId,
      pdfAssetId: fixture.pdfAssetId,
    });
    await anonContext.close();
    assert.ok(
      anonPdfDownload.status === 401 || anonPdfDownload.status === 403 || anonPdfDownload.status === 404,
      `Unenrolled/unauthenticated PDF download must be rejected (got ${anonPdfDownload.status})`
    );
    console.log("✓ Unenrolled/unauthenticated PDF access securely rejected.");

    // 16d. Mandatory Assessment Lifecycle Flow (No optional visibility branches)
    assert.ok(authoredExercise?.id > 0, "Authored exercise must be present from Assertion 9a.");
    console.log(`Executing mandatory assessment lifecycle for authored exercise ${authoredExercise.id} ("${authoredExercise.title}")...`);

    const authoredBlock = studentPage.locator("article").filter({ hasText: authoredExercise.title });
    await authoredBlock.waitFor({ state: "visible", timeout: 15000 });

    const startAssessmentBtn = authoredBlock.locator('button:has-text("Start Assessment")');
    await startAssessmentBtn.waitFor({ state: "visible", timeout: 10000 });

    const startAttemptPromise = studentPage.waitForResponse(
      (resp) => {
        const url = new URL(resp.url());
        return (
          resp.request().method() === "POST" &&
          url.pathname.endsWith(`/exercises/${authoredExercise.id}/attempts`) &&
          (resp.status() === 201 || resp.status() === 200)
        );
      },
      { timeout: 15000 }
    );
    await startAssessmentBtn.click();
    const startAttemptRes = await startAttemptPromise;
    assert.ok(
      startAttemptRes.status() === 200 || startAttemptRes.status() === 201,
      "Start attempt API returned success"
    );
    const startJson = await startAttemptRes.json();
    const startPayload = startJson.data ?? startJson;
    const attemptId = Number(startPayload.id);
    assert.ok(attemptId > 0, "Created attempt has valid ID.");
    console.log(`✓ Assessment attempt #${startPayload.attempt_number} (ID: ${attemptId}) started.`);

    // Phase E2.2-C: Student response payload privacy verification
    assert.equal(startPayload.show_correct_answers, false, "Pre-submission payload must not show correct answers.");
    for (const q of startPayload.questions) {
      assert.equal(q.is_correct, undefined, `Pre-submission question ${q.id} must not leak is_correct.`);
      assert.equal(q.points_awarded, undefined, `Pre-submission question ${q.id} must not leak points_awarded.`);
      assert.equal(q.correct_option_id, undefined, `Pre-submission question ${q.id} must not leak correct_option_id.`);
      assert.equal(q.correct_option_ids, undefined, `Pre-submission question ${q.id} must not leak correct_option_ids.`);
      assert.equal(q.accepted_answers, undefined, `Pre-submission question ${q.id} must not leak accepted_answers.`);
      assert.equal(q.answer_config_snapshot, undefined, `Pre-submission question ${q.id} must not leak answer_config_snapshot.`);
      assert.equal(q.explanation, undefined, `Pre-submission question ${q.id} must not leak explanation.`);
      if (Array.isArray(q.options)) {
        for (const opt of q.options) {
          assert.equal(opt.is_correct, undefined, `Pre-submission option ${opt.id} must not leak is_correct.`);
        }
      }
    }
    console.log("✓ Pre-submission answer privacy verified across all questions and options.");

    // Extract questions and correct options from authoredExercise
    const q1 = authoredExercise.questions.find((q) => q.question_type === "single_choice");
    const salutOption = q1.options.find((opt) => opt.option_text === "Salut");
    const goodbyeOption = q1.options.find((opt) => opt.option_text === "Goodbye");
    assert.ok(salutOption?.id, "Salut option found.");
    assert.ok(goodbyeOption?.id, "Goodbye option found.");

    const q2 = authoredExercise.questions.find((q) => q.question_type === "true_false");
    const trueOption = q2.options.find((opt) => opt.option_text === "True");
    assert.ok(trueOption?.id, "True option found.");

    const q3 = authoredExercise.questions.find((q) => q.question_type === "multiple_select");
    const greenOption = q3.options.find((opt) => opt.option_text === "Green");
    const orangeOption = q3.options.find((opt) => opt.option_text === "Orange");
    const whiteOption = q3.options.find((opt) => opt.option_text === "White");
    assert.ok(greenOption?.id, "Green option found.");
    assert.ok(orangeOption?.id, "Orange option found.");
    assert.ok(whiteOption?.id, "White option found.");

    const q4 = authoredExercise.questions.find((q) => q.question_type === "short_answer");
    assert.ok(q4?.id, "Short answer question found.");

    const q5 = authoredExercise.questions.find((q) => q.question_type === "fill_in_the_blanks");
    assert.ok(q5?.id, "Fill in the Blanks question found.");

    // Select answers across all five question types while testing navigation:
    // Question 1: Single Choice ("Salut")
    const salutInput = authoredBlock.locator(`input[data-option-id="${salutOption.id}"]`);
    await salutInput.waitFor({ state: "visible", timeout: 10000 });
    await salutInput.check();
    assert.equal(await salutInput.isChecked(), true, "Question 1 Salut selected.");

    // Navigate to Question 2
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    const trueInput = authoredBlock.locator(`input[data-option-id="${trueOption.id}"]`);
    await trueInput.waitFor({ state: "visible", timeout: 10000 });
    await trueInput.check();
    assert.equal(await trueInput.isChecked(), true, "Question 2 True selected.");

    // Navigate to Question 3
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    const greenInput = authoredBlock.locator(`input[data-option-id="${greenOption.id}"]`);
    const orangeInput = authoredBlock.locator(`input[data-option-id="${orangeOption.id}"]`);
    const whiteInput = authoredBlock.locator(`input[data-option-id="${whiteOption.id}"]`);
    await greenInput.waitFor({ state: "visible", timeout: 10000 });
    await greenInput.check();
    await orangeInput.check();
    assert.equal(await greenInput.isChecked(), true, "Question 3 Green selected.");
    assert.equal(await orangeInput.isChecked(), true, "Question 3 Orange selected.");
    assert.equal(await whiteInput.isChecked(), false, "Question 3 White remains unselected.");

    // Navigate to Question 4
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    const shortAnswerInput = authoredBlock.locator(`#attempt-question-${q4.id}`).locator('input[type="text"]');
    await shortAnswerInput.waitFor({ state: "visible", timeout: 10000 });
    await shortAnswerInput.fill("BONJOUR");
    assert.equal(await shortAnswerInput.inputValue(), "BONJOUR", "Question 4 filled with uppercase BONJOUR.");

    // Backward navigation state preservation test
    await authoredBlock.getByRole("button", { name: "Previous question" }).click();
    assert.equal(await greenInput.isChecked(), true, "Navigation backward preserves Q3 Green.");
    assert.equal(await orangeInput.isChecked(), true, "Navigation backward preserves Q3 Orange.");
    await authoredBlock.getByRole("button", { name: "Previous question" }).click();
    assert.equal(await trueInput.isChecked(), true, "Navigation backward preserves Q2 True.");
    await authoredBlock.getByRole("button", { name: "Previous question" }).click();
    assert.equal(await salutInput.isChecked(), true, "Navigation backward preserves Q1 Salut.");

    // Navigate back to Q4
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    assert.equal(await shortAnswerInput.inputValue(), "BONJOUR", "Navigation forward preserves Q4 text.");

    // Navigate to Question 5 (Fill in the Blanks)
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    const q5Card = authoredBlock.locator(`#attempt-question-${q5.id}`);
    const q5CardText = await q5Card.innerText();
    assert.equal(
      q5CardText.split("learning English because it").length - 1,
      1,
      "FITB prompt renders exactly once without duplicate question text."
    );
    assert.ok(!q5CardText.includes("[blank_1]"), "FITB prompt replaces [blank_1] placeholder with inline input.");

    const q5Blank1 = q5Card.locator('input[data-blank-id="blank_1"]');
    const q5Blank2 = q5Card.locator('input[data-blank-id="blank_2"]');
    await q5Blank1.waitFor({ state: "visible", timeout: 10000 });
    await q5Blank1.fill("am");

    const q5Nav = authoredBlock.getByRole("navigation", { name: "Question navigation" }).locator("button").nth(4);
    // The navigation button communicates status through its accessible name and
    // status icon; the visible status word belongs to the active question card.
    await q5Card.getByText("Incomplete", { exact: true }).waitFor({ state: "visible", timeout: 5000 });
    assert.match(
      (await q5Nav.getAttribute("aria-label")) ?? "",
      /incomplete/i,
      "Q5 navigation announces Incomplete when only 1 of 2 blanks is filled."
    );

    // Register the autosave waiter before the final answer change. The student UI
    // saves answers automatically; this PATCH must contain both completed FITB blanks.
    const autosavePromise = studentPage.waitForResponse(
      (response) => {
        const requestUrl = new URL(response.url());
        if (
          response.request().method() !== "PATCH"
          || !requestUrl.pathname.endsWith("/exercises/" + authoredExercise.id + "/attempts/current")
        ) return false;
        try {
          const body = response.request().postDataJSON();
          const savedQ5 = body.answers?.find(
            (answer) => Number(answer.question_id) === Number(q5.id)
          );
          return savedQ5?.blank_answers?.blank_1 === "am"
            && savedQ5?.blank_answers?.blank_2 === "is";
        } catch {
          return false;
        }
      },
      { timeout: 15000 }
    );

    await q5Blank2.fill("is");
    await q5Card.getByText("Answered", { exact: true }).waitFor({ state: "visible", timeout: 5000 });
    assert.match(
      (await q5Nav.getAttribute("aria-label")) ?? "",
      /answered/i,
      "Q5 navigation announces Answered when both blanks are filled."
    );

    await authoredBlock.getByRole("button", { name: "Previous question" }).click();
    await authoredBlock.getByRole("button", { name: "Next question" }).click();
    assert.equal(await q5Blank1.inputValue(), "am", "Navigation preserves Q5 blank_1.");
    assert.equal(await q5Blank2.inputValue(), "is", "Navigation preserves Q5 blank_2.");
    console.log("✓ Question navigation state preservation verified.");

    // Answers autosave; wait for the PATCH carrying both completed FITB blanks.
    const saveResponse = await autosavePromise;
    assert.equal(saveResponse.status(), 200, "Automatic progress save returns HTTP 200.");
    const saveJson = await saveResponse.json();
    const savePayload = saveJson.data ?? saveJson;

    // Privacy check on saved response
    for (const question of savePayload.questions) {
      assert.equal(question.is_correct, undefined, "Save progress response must not leak is_correct.");
      assert.equal(question.correct_option_ids, undefined, "Save progress response must not leak correct_option_ids.");
      assert.equal(question.accepted_answers, undefined, "Save progress response must not leak accepted_answers.");
    }

    const savedQ1 = savePayload.questions.find((q) => Number(q.id) === Number(q1.id));
    assert.equal(Number(savedQ1.selected_option_id), Number(salutOption.id), "Saved Q1 option matches.");
    const savedQ2 = savePayload.questions.find((q) => Number(q.id) === Number(q2.id));
    assert.equal(Number(savedQ2.selected_option_id), Number(trueOption.id), "Saved Q2 option matches.");
    const savedQ3 = savePayload.questions.find((q) => Number(q.id) === Number(q3.id));
    assert.deepEqual(
      (savedQ3.selected_option_ids || []).map(Number).sort(),
      [Number(greenOption.id), Number(orangeOption.id)].sort(),
      "Saved Q3 multi-select options match."
    );
    const savedQ4 = savePayload.questions.find((q) => Number(q.id) === Number(q4.id));
    assert.equal(savedQ4.text_answer, "BONJOUR", "Saved Q4 text answer matches.");
    const savedQ5 = savePayload.questions.find((q) => Number(q.id) === Number(q5.id));
    assert.deepEqual(savedQ5.blank_answers, { blank_1: "am", blank_2: "is" }, "Saved Q5 blank answers match.");
    console.log("✓ Progress saved to backend and response privacy validated.");

    // Reload page to prove persistence from database across browser refresh
    await studentPage.reload({ waitUntil: "networkidle" });
    const reloadedBlock = studentPage.locator("article").filter({ hasText: authoredExercise.title });
    await reloadedBlock.waitFor({ state: "visible", timeout: 15000 });

    const restoredQ1Input = reloadedBlock.locator(`input[data-option-id="${salutOption.id}"]`);
    await restoredQ1Input.waitFor({ state: "visible", timeout: 10000 });
    assert.equal(await restoredQ1Input.isChecked(), true, "Single-choice answer restores after reload.");
    await reloadedBlock.getByRole("button", { name: "Next question" }).click();
    const restoredQ2Input = reloadedBlock.locator(`input[data-option-id="${trueOption.id}"]`);
    assert.equal(await restoredQ2Input.isChecked(), true, "True/False answer restores after reload.");
    await reloadedBlock.getByRole("button", { name: "Next question" }).click();
    const restoredQ3Green = reloadedBlock.locator(`input[data-option-id="${greenOption.id}"]`);
    const restoredQ3Orange = reloadedBlock.locator(`input[data-option-id="${orangeOption.id}"]`);
    assert.equal(await restoredQ3Green.isChecked(), true, "Multiple-select answer 1 restores after reload.");
    assert.equal(await restoredQ3Orange.isChecked(), true, "Multiple-select answer 2 restores after reload.");
    await reloadedBlock.getByRole("button", { name: "Next question" }).click();
    const reloadedTextInput = reloadedBlock.locator(`#attempt-question-${q4.id}`).locator('input[type="text"]');
    assert.equal(await reloadedTextInput.inputValue(), "BONJOUR", "Text answer BONJOUR restored from server after reload.");
    await reloadedBlock.getByRole("button", { name: "Next question" }).click();
    const reloadedQ5Card = reloadedBlock.locator(`#attempt-question-${q5.id}`);
    assert.equal(await reloadedQ5Card.locator('input[data-blank-id="blank_1"]').inputValue(), "am", "FITB blank_1 restored after reload.");
    assert.equal(await reloadedQ5Card.locator('input[data-blank-id="blank_2"]').inputValue(), "is", "FITB blank_2 restored after reload.");
    console.log("✓ All 5 answers restored accurately from database after page reload.");

    // Submit attempt
    const submitButton = reloadedBlock.locator('button:has-text("Submit Assessment")');
    await submitButton.waitFor({ state: "visible", timeout: 10000 });

    const submitPromise = studentPage.waitForResponse(
      (response) => {
        const pathname = new URL(response.url()).pathname;
        return (
          response.request().method() === "POST" &&
          pathname.endsWith(`/exercises/${authoredExercise.id}/attempts/${attemptId}/submit`) &&
          response.status() === 200
        );
      },
      { timeout: 15000 }
    );

    await submitButton.click();
    const submitResponse = await submitPromise;
    assert.equal(submitResponse.status(), 200, "Assessment submission must return HTTP 200.");
    const submittedJson = await submitResponse.json();
    const submittedAttempt = submittedJson.data ?? submittedJson;
    assert.equal(submittedAttempt.passed, true, "All five correct answers must pass the assessment.");
    assert.equal(Number(submittedAttempt.percentage), 100, "All five question types must score 100%.");
    console.log("✓ Attempt submitted and graded at 100% (Passed).");

    // Idempotent duplicate submission verification
    const originalSubmissionBody = submitResponse.request().postDataJSON();
    assert.ok(Array.isArray(originalSubmissionBody?.answers), "Capture the exact answer payload for a safe retry.");
    const duplicateSubmitProbe = await studentPage.evaluate(
      async ({ apiUrl, centerSlug, courseSlug, lessonId, exerciseId, attemptId, requestBody }) => {
        const csrfMatch = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
        const csrfToken = csrfMatch ? decodeURIComponent(csrfMatch[1]) : "";
        const res = await fetch(
          `${apiUrl}/api/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/learn/lessons/${lessonId}/exercises/${exerciseId}/attempts/${attemptId}/submit`,
          {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json", "X-XSRF-TOKEN": csrfToken },
            credentials: "include",
            body: JSON.stringify(requestBody),
          }
        );
        const data = await res.json();
        return { status: res.status, data, url: res.url };
      },
      {
        apiUrl: BASE_URL,
        centerSlug: fixture.centerSlug,
        courseSlug: fixture.courseSlug,
        lessonId: fixture.lessonId,
        exerciseId: authoredExercise.id,
        attemptId,
        requestBody: originalSubmissionBody,
      }
    );
    assert.equal(duplicateSubmitProbe.status, 200, `Duplicate submission of graded attempt returns HTTP 200 (idempotent): ${JSON.stringify(duplicateSubmitProbe)}`);
    assert.equal((duplicateSubmitProbe.data.data ?? duplicateSubmitProbe.data).passed, true);
    console.log("✓ Duplicate submission is idempotent (HTTP 200).");

    // Altered submission payload verification (HTTP 409 Conflict)
    // This conflict is the expected security response for changing a graded attempt.
    const conflictingSubmitPath =
      `/api/centers/${encodeURIComponent(fixture.centerSlug)}/courses/${encodeURIComponent(fixture.courseSlug)}/learn/lessons/${fixture.lessonId}/exercises/${authoredExercise.id}/attempts/${attemptId}/submit`;
    intentionalAcceptanceFailures.add(`409:${conflictingSubmitPath}`);
    const conflictingSubmitProbe = await studentPage.evaluate(
      async ({ apiUrl, centerSlug, courseSlug, lessonId, exerciseId, attemptId, wrongOptionId, q1Id }) => {
        const csrfMatch = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
        const csrfToken = csrfMatch ? decodeURIComponent(csrfMatch[1]) : "";
        const res = await fetch(
          `${apiUrl}/api/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/learn/lessons/${lessonId}/exercises/${exerciseId}/attempts/${attemptId}/submit`,
          {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json", "X-XSRF-TOKEN": csrfToken },
            credentials: "include",
            body: JSON.stringify({
              answers: [
                { question_id: q1Id, selected_option_id: wrongOptionId },
              ],
            }),
          }
        );
        return { status: res.status };
      },
      {
        apiUrl: BASE_URL,
        centerSlug: fixture.centerSlug,
        courseSlug: fixture.courseSlug,
        lessonId: fixture.lessonId,
        exerciseId: authoredExercise.id,
        attemptId,
        wrongOptionId: goodbyeOption.id,
        q1Id: q1.id,
      }
    );
    assert.equal(conflictingSubmitProbe.status, 409, "Submitting altered answers to already completed attempt returns HTTP 409 Conflict.");
    console.log("✓ Altered submission to graded attempt safely rejected with HTTP 409 Conflict.");

    // Verify result display after reload
    await studentPage.reload({ waitUntil: "networkidle" });
    const completedBlock = studentPage.locator("article").filter({ hasText: authoredExercise.title });
    await completedBlock.waitFor({ state: "visible", timeout: 15000 });
    await completedBlock.getByText("Passed", { exact: true }).first().waitFor({
      state: "visible",
      timeout: 15000,
    });

    const resultText = await completedBlock.innerText();
    assert.ok(
      resultText.includes("100%"),
      "Completed assessment display must include 100% score."
    );

    // History verification
    const historyButton = completedBlock.locator('button:has-text("View Attempt History")');
    await historyButton.waitFor({ state: "visible", timeout: 10000 });
    await historyButton.click();

    const historyEntry = completedBlock.getByText(/Attempt\s*#?\s*1/);
    await historyEntry.first().waitFor({ state: "visible", timeout: 10000 });
    assert.ok(await historyEntry.first().isVisible(), "Completed Attempt #1 must appear in history.");

    // Partial-credit FITB verification on a fresh attempt
    const retakeBtn = completedBlock.getByRole("button", { name: /Start New Attempt|Retake/i });
    await retakeBtn.waitFor({ state: "visible", timeout: 10000 });
    const retakeStartPromise = studentPage.waitForResponse(
      (response) =>
        new URL(response.url()).pathname.endsWith(`/exercises/${authoredExercise.id}/attempts`) &&
        response.request().method() === "POST" &&
        response.status() === 201,
      { timeout: 15000 }
    );
    await retakeBtn.click();
    const retakeStartRes = await retakeStartPromise;
    const retakeAttempt = (await retakeStartRes.json()).data ?? (await retakeStartRes.json());
    const retakeAttemptId = Number(retakeAttempt.id);

    const retakeBlock = studentPage.locator("article").filter({ hasText: authoredExercise.title });
    for (let questionIndex = 0; questionIndex < 4; questionIndex += 1) {
      await retakeBlock.getByRole("button", { name: "Next question" }).click();
    }

    const partialQ5Card = retakeBlock.locator(`#attempt-question-${q5.id}`);
    await partialQ5Card.locator('input[data-blank-id="blank_1"]').fill("am");
    await partialQ5Card.locator('input[data-blank-id="blank_2"]').fill("wrong");

    const partialSubmitPromise = studentPage.waitForResponse(
      (response) =>
        new URL(response.url()).pathname.endsWith(`/exercises/${authoredExercise.id}/attempts/${retakeAttemptId}/submit`) &&
        response.request().method() === "POST" &&
        response.status() === 200,
      { timeout: 15000 }
    );
    studentPage.once("dialog", (dialog) => dialog.accept());
    await studentPage.locator("article").filter({ hasText: authoredExercise.title }).locator('button:has-text("Submit Assessment")').click();
    const partialSubmitRes = await partialSubmitPromise;
    const partialSubmitData = (await partialSubmitRes.json()).data ?? (await partialSubmitRes.json());
    const partialQ5Result = partialSubmitData.questions.find((q) => Number(q.id) === Number(q5.id));
    assert.equal(Number(partialQ5Result.points_awarded), 1, "Partial-credit FITB awards 1 of 2 points (50%).");
    assert.equal(Number(partialQ5Result.points_possible), 2, "FITB question possible points is 2.");
    console.log("✓ Partial-credit FITB attempt verified (1 / 2 pts = 50% on FITB question).");

    console.log(
      "✓ Assessment lifecycle fully verified across all 5 question types: Start, Privacy, Navigate, Save, Reload, Submit, Idempotency, Conflict-rejection, Result, and History."
    );
    // -----------------------------------------------------------------------
    // ASSERTION 17: Administrative Controls are Inaccessible to Students
    // -----------------------------------------------------------------------
    console.log("\n[Assertion 17] Verifying Administrative Controls & API Boundary...");
    // 1. In DOM
    const adminControls = studentPage.locator(
      'button:has-text("+ Add Text"), button:has-text("+ Add Media"), button:has-text("Publish Version"), button:has-text("Edit Metadata")'
    );
    assert.equal(await adminControls.count(), 0, "No administrative controls present in student DOM");

    // 2. Direct API call from student session to admin endpoint must return 403 Forbidden
    const adminApiProbe = await studentPage.evaluate(async ({ apiUrl, centerSlug, courseSlug, lessonId }) => {
      const res = await fetch(
        `${apiUrl}/api/centers/${centerSlug}/admin/courses/${courseSlug}/lessons/${lessonId}/content`,
        {
          credentials: "include",
          headers: { Accept: "application/json" },
        }
      );
      return { status: res.status };
    }, { apiUrl: API_URL, centerSlug: fixture.centerSlug, courseSlug: fixture.courseSlug, lessonId: fixture.lessonId });

    assert.equal(adminApiProbe.status, 403, "Direct student request to Admin API returned 403 Forbidden");
    console.log("✓ Administrative controls and endpoints securely rejected student access with 403.");

    await studentContext.close();

    console.log("\n=================================================");
    console.log("ALL 17 PRODUCTION BROWSER ACCEPTANCE WORKFLOWS PASSED!");
    console.log("=================================================");
  } catch (err) {
    primaryError = err;
  } finally {
    const cleanupErrors = [];

    if (browser) {
      try {
        await browser.close();
      } catch (cleanupError) {
        cleanupErrors.push(cleanupError);
      }
    }

    if (fixture) {
      try {
        teardownFixture(fixture.centerId);
      } catch (cleanupError) {
        cleanupErrors.push(cleanupError);
      }
    }

    if (primaryError && cleanupErrors.length > 0) {
      throw new AggregateError(
        [primaryError, ...cleanupErrors],
        "Browser acceptance failed and cleanup also reported errors."
      );
    }

    if (primaryError) {
      throw primaryError;
    }

    if (cleanupErrors.length === 1) {
      throw cleanupErrors[0];
    }

    if (cleanupErrors.length > 1) {
      throw new AggregateError(
        cleanupErrors,
        "Browser acceptance cleanup reported multiple errors."
      );
    }
  }

  // Strictly assert no unexpected failed requests or critical errors occurred
  const recoveredAuthenticationRetries = failedRequests.filter((failure) =>
    failure.status === 401 &&
    failure.method === "GET" &&
    successfulGetResponses.some((success) =>
      success.page === failure.page &&
      success.url === failure.url
    )
  );

  const unexpectedFailedRequests = failedRequests.filter((r) => {
    const failureKey = `${r.status}:${new URL(r.url).pathname}`;
    if (intentionalAcceptanceFailures.has(failureKey)) return false;

    // authFetch retries a 401 after a successful cookie refresh. Count that
    // request as recovered only when the same page receives HTTP 200 for the
    // exact same GET URL later in the run.
    if (recoveredAuthenticationRetries.includes(r)) return false;

    // Exclude deliberate student admin probe which must return 403
    if (r.status === 403 && r.url.includes("/admin/courses/")) return false;
    // Exclude deliberate deceptive-host validation which must return 422.
    if (r.status === 422 && r.url.endsWith("/assets/external-video")) return false;
    // Exclude favicon
    if (r.url.includes("/favicon.ico")) return false;
    return true;
  });

  const intentionalFailureStatuses = new Set(
    [...intentionalAcceptanceFailures]
      .map((failureKey) => Number(failureKey.slice(0, failureKey.indexOf(":"))))
      .filter((status) => Number.isInteger(status))
  );

  const criticalConsoleErrors = consoleErrors.filter((e) => {
    if (e.includes("favicon")) return false;
    // HTTP failures are audited with their exact URL, method, and page above.
    // Chromium also duplicates those responses as generic console messages
    // without a resource URL. Suppress only statuses that have an explicitly
    // recorded intentional request; unexpected paths still fail the HTTP audit.
    if (e.includes("Failed to load resource") && e.includes("403")) return false;
    if (
      e.includes("Failed to load resource") &&
      [...intentionalFailureStatuses].some((status) => e.includes(`${status} (`))
    ) return false;
    return true;
  });

  assert.equal(
    unexpectedFailedRequests.length,
    0,
    `Unexpected failed HTTP requests: ${JSON.stringify(unexpectedFailedRequests)}. Recovered authentication retries: ${JSON.stringify(recoveredAuthenticationRetries)}`
  );
  assert.equal(
    criticalConsoleErrors.length,
    0,
    `Unexpected console/page errors: ${JSON.stringify(criticalConsoleErrors)}`
  );
}

main().catch((err) => {
  console.error("\n❌ Browser Acceptance Failed:", err);
  process.exit(1);
});
