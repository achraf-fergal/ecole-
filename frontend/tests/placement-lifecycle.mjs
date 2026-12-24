import { chromium } from "playwright";
import assert from "node:assert/strict";
import { execSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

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
  await page.getByLabel(/email/i).fill(email);
  await page.getByLabel(/password/i).fill(password);
  const responsePromise = page.waitForResponse(response => new URL(response.url()).pathname === "/api/auth/login" && response.request().method() === "POST");
  await page.getByRole("button", { name: /sign in/i }).click();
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

async function uploadWav(page, url, wavBase64) {
  return page.evaluate(async ({ url, wavBase64 }) => {
    const cookie = document.cookie.split("; ").find(item => item.startsWith("XSRF-TOKEN="));
    const bytes = Uint8Array.from(atob(wavBase64), char => char.charCodeAt(0));
    const form = new FormData();
    form.append("file", new Blob([bytes], { type: "audio/wav" }), "placement-e2e.wav");
    const response = await fetch(url, {
      method: "POST", credentials: "include",
      headers: { Accept: "application/json", ...(cookie ? { "X-XSRF-TOKEN": decodeURIComponent(cookie.slice("XSRF-TOKEN=".length)) } : {}) },
      body: form,
    });
    return { status: response.status, body: await response.json().catch(() => ({})) };
  }, { url, wavBase64 });
}

async function main() {
  let fixture;
  let browser;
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

    const skills = ["grammar", "vocabulary", "reading", "listening"];
    const taskTypes = ["selected_response", "word_in_context", "read_and_select", "listen_and_select"];
    const policies = ["none", "none", "reading_passage", "listening_audio"];
    const questions = skills.map((skill, index) => ({
      prompt: [
        "Choose the correct form of the verb.",
        "Choose the word closest in meaning to happy.",
        "Read the passage and choose the correct detail.",
        "Listen to the short recording and choose the correct detail.",
      ][index],
      question_type: "single_choice",
      assessment_skill: skill,
      placement_task_type: taskTypes[index],
      target_cefr_level_template_id: a1.id,
      placement_stimulus_id: null,
      points: 1,
      sort_order: index,
      options: [
        { option_text: "Correct answer", is_correct: true, sort_order: 0 },
        { option_text: "Distractor", is_correct: false, sort_order: 1 },
      ],
    }));
    const create = await api(admin, `${center}/admin/placement-tests`, "POST", {
      language_id: fixture.languageId,
      title: "E2E Four-Skill Placement Lifecycle",
      instructions: "Answer each question. This is a controlled test fixture.",
      max_attempts: 1,
      scoring_rules: { bands: [
        { min_score: 0, max_score: 49.99, level_template_id: a1.id },
        { min_score: 50, max_score: 100, level_template_id: b1.id },
      ] },
      blueprint: {
        version: 2,
        skills: Object.fromEntries(skills.map(skill => [skill, { required: true, min_questions: 1 }])),
        cells: skills.map((skill, index) => ({
          skill, cefr_code: "A1", task_type: taskTypes[index],
          question_type: "single_choice", stimulus_policy: policies[index], target_count: 1,
        })),
      },
      questions,
    });
    assert.equal(create.status, 201, `Admin creates a placement test: ${JSON.stringify(create.body)}`);
    const testId = Number((create.body.data ?? create.body).id);
    assert.ok(testId > 0, "Created placement test has a persistent ID.");

    const reading = await api(admin, `${center}/admin/placement-tests/${testId}/stimuli`, "POST", {
      kind: "reading_passage", title: "E2E Reading Passage",
      reading_content: { blocks: [{ type: "paragraph", text: "Mina visits the library every Saturday to borrow books." }] },
      attribution: "Synthetic E2E content", content_license: "Created for isolated automated testing",
    });
    assert.equal(reading.status, 201, `Reading stimulus created: ${JSON.stringify(reading.body)}`);
    const listening = await api(admin, `${center}/admin/placement-tests/${testId}/stimuli`, "POST", {
      kind: "listening_audio", title: "E2E Listening Audio",
      transcript: "The library opens at nine in the morning.",
      attribution: "Synthetic E2E audio", content_license: "Created for isolated automated testing",
    });
    assert.equal(listening.status, 201, `Listening stimulus created: ${JSON.stringify(listening.body)}`);
    const listeningId = Number((listening.body.data ?? listening.body).id);
    const audio = await uploadWav(admin, `${center}/admin/placement-tests/${testId}/stimuli/${listeningId}/audio`, wavFixture().toString("base64"));
    assert.equal(audio.status, 201, `Listening audio uploaded: ${JSON.stringify(audio.body)}`);

    const detail = await api(admin, `${center}/admin/placement-tests/${testId}`);
    assert.equal(detail.status, 200, "Admin can reload the newly created test.");
    const full = detail.body.data ?? detail.body;
    const revisedQuestions = full.questions.map((question, index) => ({
      id: question.id, prompt: question.prompt, question_type: question.question_type,
      assessment_skill: question.assessment_skill, placement_task_type: question.placement_task_type,
      target_cefr_level_template_id: question.target_cefr_level_template_id,
      placement_stimulus_id: index === 2 ? Number((reading.body.data ?? reading.body).id) : index === 3 ? listeningId : null,
      answer_config: question.answer_config ?? null, explanation: question.explanation ?? null,
      points: Number(question.points), sort_order: question.sort_order,
      options: question.options.map(option => ({ id: option.id, option_text: option.option_text, is_correct: option.is_correct, sort_order: option.sort_order })),
    }));
    const update = await api(admin, `${center}/admin/placement-tests/${testId}`, "PUT", { questions: revisedQuestions });
    assert.equal(update.status, 200, `Questions linked to shared stimuli: ${JSON.stringify(update.body)}`);
    const refreshed = await api(admin, `${center}/admin/placement-tests/${testId}`);
    const revisionId = Number((refreshed.body.data ?? refreshed.body).draft_revision.id);
    assert.ok(revisionId > 0, "Latest draft revision is available for approval.");

    const directoryUrl = `${BASE_URL}/admin/centers/${encodeURIComponent(fixture.centerSlug)}/placement-tests`;
    const directoryResponse = await admin.goto(directoryUrl, { waitUntil: "networkidle" });
    assert.equal(directoryResponse.status(), 200, "Admin placement test directory loads.");
    await admin.getByRole("heading", { name: "Placement tests", level: 1 }).waitFor();
    await admin.getByText("E2E Four-Skill Placement Lifecycle", { exact: true }).waitFor();
    await admin.screenshot({ path: "playwright-placement-lifecycle-admin-desktop.png", fullPage: true });

    const reviewerContext = await browser.newContext();
    const reviewer = await reviewerContext.newPage();
    await login(reviewer, fixture.reviewerEmail, fixture.reviewerPassword);
    const approve = await api(reviewer, `${center}/admin/placement-tests/${testId}/revisions/${revisionId}/approve`, "POST", {});
    assert.equal(approve.status, 200, `Independent assessment reviewer approves exact revision: ${JSON.stringify(approve.body)}`);

    const publish = await api(admin, `${center}/admin/placement-tests/${testId}/publish`, "POST", {});
    assert.equal(publish.status, 200, `Center admin publishes approved test: ${JSON.stringify(publish.body)}`);
    assert.equal((publish.body.data ?? publish.body).status, "published", "Published test is persisted as published.");

    const assignment = await api(admin, `${center}/admin/placement-tests/${testId}/assignments`, "POST", { student_profile_id: fixture.studentProfileId });
    assert.equal(assignment.status, 201, `Admin assigns test to isolated student: ${JSON.stringify(assignment.body)}`);
    const assignmentId = Number((assignment.body.data ?? assignment.body).id);
    assert.ok(assignmentId > 0, "Assignment is persisted.");

    const studentContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const student = await studentContext.newPage();
    await login(student, fixture.studentEmail, fixture.studentPassword);
    const playerUrl = `${BASE_URL}/my-learning/placement-tests/${assignmentId}?center=${encodeURIComponent(fixture.centerSlug)}`;
    const playerResponse = await student.goto(playerUrl, { waitUntil: "networkidle" });
    assert.equal(playerResponse.status(), 200, "Student placement player route loads.");
    await student.getByRole("heading", { name: "E2E Four-Skill Placement Lifecycle", level: 1 }).waitFor();
    await student.screenshot({ path: "playwright-placement-lifecycle-student-intro.png", fullPage: true });
    const overflow = await student.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(overflow, false, "Student placement intro has no horizontal overflow.");

    await student.getByRole("button", { name: "Start or resume attempt" }).click();
    await student.locator('input[type="radio"][data-option-id]').first().check();
    const attemptId = await student.evaluate(() => Number(document.querySelector("[data-placement-attempt-id]")?.getAttribute("data-placement-attempt-id") ?? 0));
    await student.getByRole("button", { name: "Next" }).click();
    await student.reload({ waitUntil: "networkidle" });
    await student.getByRole("button", { name: "Start or resume attempt" }).click();
    assert.equal(await student.locator('input[type="radio"][data-option-id]').first().isChecked(), true, "Saved response is restored when the student resumes after reload.");

    for (let index = 0; index < 4; index += 1) {
      const firstOption = student.locator('input[type="radio"][data-option-id]').first();
      await firstOption.check();
      if (index < 3) await student.getByRole("button", { name: "Next" }).click();
    }
    await student.screenshot({ path: "playwright-placement-lifecycle-student-last-question.png", fullPage: true });
    await student.getByRole("button", { name: "Review submission" }).click();
    await student.getByRole("dialog").getByRole("button", { name: "Submit for review" }).click();
    await student.getByRole("heading", { name: "Your result is awaiting review." }).waitFor({ timeout: 15000 });
    await student.getByText("Your answers are recorded.", { exact: false }).waitFor();
    assert.equal(await student.getByText(/100%/).count(), 0, "Student does not see internal score bands or provisional score.");

    const results = await api(reviewer, `${center}/admin/placement-tests/${testId}/results`);
    assert.equal(results.status, 200, "Reviewer can inspect submitted placement results.");
    const result = (results.body.data ?? results.body)[0];
    assert.ok(result?.id, "Submitted result is available to the reviewer.");
    assert.equal(Number(result.overall_percentage), 100, "Four correct responses produce the expected 100% overall score.");
    assert.equal(result.review_status, "pending_review", "Result awaits human confirmation before student sees a confirmed level.");

    const review = await api(reviewer, `${center}/admin/placement-tests/${testId}/results/${result.id}/review`, "POST", {
      confirmed_cefr_level_template_id: a1.id,
      review_note: "E2E reviewer confirms the controlled fixture result.",
    });
    assert.equal(review.status, 200, `Reviewer confirms placement result: ${JSON.stringify(review.body)}`);
    await student.reload({ waitUntil: "networkidle" });
    await student.getByRole("heading", { name: "Confirmed placement", level: 2 }).waitFor();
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

    await studentContext.close();
    await reviewerContext.close();
    await adminContext.close();
    console.log("PASS: placement lifecycle browser workflow (admin create → independent approval → publish → assign → student start/save/resume/submit → reviewer result confirmation).");
  } finally {
    if (browser) await browser.close();
    if (fixture?.centerId) fixtureCommand("teardown", fixture.centerId);
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
