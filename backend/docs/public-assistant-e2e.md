# Public Assistant End-to-End Acceptance

This acceptance layer exercises the visitor experience in Chromium against a real Next.js
server and a real Laravel API backed by an isolated MySQL database.

## Covered website journey

1. Open the public assistant widget and submit Arabic, French and English questions in the
   same cookie-protected conversation.
2. Exercise the real Gemini HTTP client against a local deterministic stub that returns
   HTTP 503. The engine must recover with the exact published FAQ answer.
3. Ask a question without verified context. The assistant must abstain, expose no sources,
   and avoid calling the AI provider.
4. Request human handoff in Arabic. The conversation must enter \`human_handoff\`, show
   configured contact details and remain outside AI control for follow-up messages.
5. Sign in as the center administrator, inspect the handoff conversation and its messages,
   then explicitly resume bot handling.
6. Send a new question from the visitor tab and verify that bot handling resumes.

## WhatsApp pipeline

\`WhatsAppWebhookTest::test_signed_webhook_runs_the_whatsapp_assistant_and_sends_its_grounded_reply\`
covers a signed inbound webhook, database persistence, the inbound-processing job, grounded
FAQ retrieval, outbound queueing and the WhatsApp Cloud API client. The Graph API boundary
is isolated with Laravel \`Http::fake\`; no real recipient or Meta account is contacted.

## Run locally

Use a disposable MySQL database and the fixture-specific center. The fixture manager prints
the center ID, slug and temporary administrator credentials as JSON.

- \`node frontend/tests/fixtures/gemini-failure-stub.mjs\`
- \`php backend/tests/fixtures/AssistantE2EFixtureManager.php setup\`
- Start Laravel at \`http://127.0.0.1:8000\`.
- Start Next.js with \`LARAVEL_API_URL=http://127.0.0.1:8000\`,
  \`ALLOW_LOCAL_HTTP_API=true\` and \`CENTER_SLUG=<fixture-slug>\`.
- Run \`npm run test:assistant-e2e\` from \`frontend\`, supplying
  \`E2E_ADMIN_EMAIL\` and \`E2E_ADMIN_PASSWORD\`.
- Run the fixture manager with \`teardown <center-id>\` after the test.

## Deliberate boundaries

- The Gemini stub proves application behavior on an HTTP provider failure; it does not
  validate live Gemini credentials, quotas, rate limits or provider availability.
- The WhatsApp test proves the application pipeline through a mocked Graph API response;
  it does not prove Meta webhook registration, real-number delivery or delivery receipts.
- The current staff inbox supports reviewing a conversation and resuming or closing it.
  It does not yet provide a staff-authored reply composer.
