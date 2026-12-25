import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import {
  expectedTasksBySkill,
  expectedResponseTypesByTask,
} from "./placement-taxonomy-matrix.mjs";

const phpTaxonomy = fs.readFileSync(
  new URL("../../backend/app/Services/Learning/PlacementAssessmentTaxonomy.php", import.meta.url),
  "utf8",
);
const frontendTaxonomy = fs.readFileSync(
  new URL("../lib/placement-assessment-taxonomy.ts", import.meta.url),
  "utf8",
);

function valuesFromPhpArray(value) {
  return [...value.matchAll(/'([^']+)'/g)].map(match => match[1]);
}

function parsePhpMap(source, constantName) {
  const marker = \`private const \${constantName} = [\`;
  const declarationStart = source.indexOf(marker);
  assert.notEqual(declarationStart, -1, \`PHP taxonomy must declare \${constantName}\`);
  const bodyStart = declarationStart + marker.length;
  const bodyEnd = source.indexOf("\n    ];", bodyStart);
  assert.notEqual(bodyEnd, -1, \`PHP taxonomy \${constantName} must close its array\`);

  const rows = [...source.slice(bodyStart, bodyEnd).matchAll(/'([a-z_]+)'\s*=>\s*\[([^\]]*)\]/g)];
  assert.ok(rows.length > 0, \`PHP taxonomy \${constantName} must contain mapping rows\`);
  return Object.fromEntries(rows.map(row => [row[1], valuesFromPhpArray(row[2])]));
}

function parseTypeScriptMap(source, constantName) {
  const marker = \`export const \${constantName}:\`;
  const declarationStart = source.indexOf(marker);
  assert.notEqual(declarationStart, -1, \`TypeScript taxonomy must declare \${constantName}\`);
  const assignmentStart = source.indexOf("=", declarationStart);
  const bodyStart = source.indexOf("{", assignmentStart);
  const bodyEnd = source.indexOf("\n};", bodyStart);
  assert.ok(assignmentStart > declarationStart && bodyStart > assignmentStart && bodyEnd > bodyStart,
    \`TypeScript taxonomy \${constantName} must use a closed object literal\`);

  const rows = [...source.slice(bodyStart + 1, bodyEnd).matchAll(/^\s{2}([a-z_]+):\s*\[([^\]]*)\],?\s*$/gm)];
  assert.ok(rows.length > 0, \`TypeScript taxonomy \${constantName} must contain mapping rows\`);
  return Object.fromEntries(rows.map(row => [row[1], [...row[2].matchAll(/"([^"]+)"/g)].map(match => match[1])]));
}

function parseTypeScriptKeys(source, constantName, rowPattern) {
  const marker = \`export const \${constantName}:\`;
  const declarationStart = source.indexOf(marker);
  assert.notEqual(declarationStart, -1, \`TypeScript taxonomy must declare \${constantName}\`);
  const assignmentStart = source.indexOf("=", declarationStart);
  const bodyStart = source.indexOf("{", assignmentStart);
  const bodyEnd = source.indexOf("\n};", bodyStart);
  assert.ok(bodyEnd > bodyStart, \`TypeScript taxonomy \${constantName} must use a closed object literal\`);
  return [...source.slice(bodyStart + 1, bodyEnd).matchAll(rowPattern)].map(row => row[1]);
}

test("Placement skill, task and response contracts stay aligned across PHP and TypeScript", () => {
  const phpTasksBySkill = parsePhpMap(phpTaxonomy, "SKILL_TASKS");
  const phpResponsesByTask = parsePhpMap(phpTaxonomy, "TASK_RESPONSES");
  const tsTasksBySkill = parseTypeScriptMap(frontendTaxonomy, "placementTasksBySkill");
  const tsResponsesByTask = parseTypeScriptMap(frontendTaxonomy, "placementResponsesByTask");
  const metadataTasks = parseTypeScriptKeys(
    frontendTaxonomy,
    "placementTaskMetadata",
    /^\s{2}([a-z_]+):\s*\{\s*label:/gm,
  );

  assert.deepEqual(Object.keys(phpTasksBySkill), ["grammar", "vocabulary", "reading", "listening"],
    "The four required assessment skills must remain available in the backend.");
  assert.deepEqual(phpTasksBySkill, expectedTasksBySkill,
    "The backend skill-to-task mapping must match the reviewed taxonomy matrix.");
  assert.deepEqual(tsTasksBySkill, expectedTasksBySkill,
    "The frontend skill-to-task mapping must match the reviewed taxonomy matrix.");
  assert.deepEqual(phpResponsesByTask, expectedResponseTypesByTask,
    "The backend task-to-response mapping must match the reviewed taxonomy matrix.");
  assert.deepEqual(tsResponsesByTask, expectedResponseTypesByTask,
    "The frontend task-to-response mapping must match the reviewed taxonomy matrix.");
  assert.deepEqual(metadataTasks.sort(), Object.keys(expectedResponseTypesByTask).sort(),
    "Every task exposed by the taxonomy must have a frontend authoring label and description.");

  const tasksUsedBySkills = new Set(Object.values(phpTasksBySkill).flat());
  assert.deepEqual(
    [...tasksUsedBySkills].sort(),
    Object.keys(phpResponsesByTask).sort(),
    "Every task must belong to at least one skill and expose a response contract.",
  );

  for (const [skill, tasks] of Object.entries(phpTasksBySkill)) {
    assert.equal(new Set(tasks).size, tasks.length, \`\${skill} must not list a task twice.\`);
  }
  for (const [task, responses] of Object.entries(phpResponsesByTask)) {
    assert.ok(responses.length > 0, \`\${task} must support at least one response format.\`);
    assert.equal(new Set(responses).size, responses.length, \`\${task} must not repeat a response format.\`);
  }
});
