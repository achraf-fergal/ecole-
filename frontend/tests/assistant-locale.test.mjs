import assert from "node:assert/strict";
import test from "node:test";

import { detectAssistantLocale } from "../lib/assistant-locale.mjs";

test("detects Arabic script regardless of the page language", () => {
  assert.equal(detectAssistantLocale("شحال كيدير ثمن الدورة؟", "fr"), "ar");
});

test("detects Latin-script Moroccan Darija", () => {
  assert.equal(detectAssistantLocale("Ch7al kaydir cours dyal anglais?", "fr"), "ar");
});

test("detects French on an English page", () => {
  assert.equal(detectAssistantLocale("Bonjour, je cherche les horaires.", "en"), "fr");
});

test("detects English on a French page", () => {
  assert.equal(detectAssistantLocale("What is the price of this course?", "fr"), "en");
});

test("keeps the previous locale for an ambiguous short follow-up", () => {
  assert.equal(detectAssistantLocale("B1?", "fr"), "fr");
});

test("detects English identity questions on a French page", () => {
  assert.equal(detectAssistantLocale("Who are you?", "fr"), "en");
});

test("detects French identity questions on an English page", () => {
  assert.equal(detectAssistantLocale("Qui êtes-vous ?", "en"), "fr");
});

test("detects Latin-script Moroccan greetings", () => {
  assert.equal(detectAssistantLocale("Salam", "fr"), "ar");
});
