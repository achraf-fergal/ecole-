# Public Assistant

The public assistant shares one knowledge engine between the Ecole website and WhatsApp.

## Scope

- Public, center-scoped FAQs that have been explicitly published.
- Published courses, active language/level records, validated pricing, and currently public group schedules.
- Website chat and WhatsApp Cloud API text messages.
- No access to student accounts, attendance, assessments, payments, teacher records, or other private tenant data.
- Unknown or unsupported questions must be handed back to the center rather than guessed.

The assistant is not an enrolment or payment agent. Existing course lead endpoints remain the source of truth for registration requests.

## Configuration

Frontend environment:

- LARAVEL_API_URL: the Laravel API origin. Production deployments must use HTTPS.
- CENTER_SLUG: the center slug selected by the public website. The homepage uses dynamic rendering to read this value from the Next.js server process at request time; setting it only during `next build` is insufficient. Restart the Next.js process after changing it.

Backend environment:

- ASSISTANT_PROVIDER=disabled by default; set to gemini only for approved internal tests
- ASSISTANT_GENERAL_ANSWERS=true (default). When the provider is Gemini, purely general questions that no verified center information covers (translations, grammar, study tips, everyday knowledge) may be answered from the model's general knowledge (status `answered_general`). A keyword classifier (`AssistantQuestionClassifier`) keeps center-specific questions (this center's courses, prices, schedules, registration, contacts) out of that path: they still abstain instead of inventing center facts. Set to `false` to disable general answers entirely.
- GEMINI_API_KEY
- GEMINI_MODEL
- GEMINI_BASE_URL
- ASSISTANT_RETENTION_DAYS (defaults to 30)
- TRUSTED_PROXIES: proxies whose `X-Forwarded-For` is trusted (IPs/CIDRs, comma-separated). The Next.js server proxies `/api/*` rewrites to Laravel, so Laravel must trust that proxy or every visitor shares the proxy IP for rate limiting. The default `*` trusts the proxy chain; restrict it to your proxy addresses/networks when Laravel is reachable other than through Next.js. Public assistant routes use named per-visitor limiters (`public-assistant`: 10/min for new messages, `public-assistant-read`: 60/min for staff-reply polling) keyed by center, resolved client IP and conversation-cookie fingerprint.
- WHATSAPP_APP_ID
- WHATSAPP_APP_SECRET
- WHATSAPP_WEBHOOK_VERIFY_TOKEN
- WHATSAPP_GRAPH_VERSION

Gemini is a replaceable provider adapter. Do not enable it for a public service that may be accessed by minors unless the provider's applicable terms explicitly permit that audience. Use public or synthetic data for internal testing.

## FAQ content workflow

The shared assistant engine handles a small set of deterministic conversational intents before knowledge retrieval. Greetings (such as مرحبا, السلام عليكم, Bonjour and Hello) and identity/capability questions (such as من أنت؟, Qui êtes-vous ? and Who are you?) receive localized replies without requiring an FAQ entry or an external AI provider. These replies do not make claims about center-specific policies, prices or schedules.

1. A center administrator creates or edits an FAQ.
2. Editing any content returns it to draft.
3. An administrator reviews and publishes it.
4. Only published FAQs with a publication timestamp at or before the current time are returned by the public FAQ endpoint and used by the knowledge resolver. When the AI provider is disabled, the assistant serves a single high-confidence FAQ answer verbatim and formats published course catalogue, current pricing and public open-group schedule facts directly from Ecole data. Ambiguous or unsupported questions are declined rather than guessed. The live public website therefore does not require an LLM for these supported enquiries.

Routes:

- GET /api/public/centers/{center}/faqs?locale=en
- GET /api/centers/{center}/admin/assistant/faqs
- POST /api/centers/{center}/admin/assistant/faqs
- PATCH /api/centers/{center}/admin/assistant/faqs/{faq}
- POST /api/centers/{center}/admin/assistant/faqs/{faq}/publish
- POST /api/centers/{center}/admin/assistant/faqs/{faq}/unpublish

## Website assistant

CENTER_SLUG must be configured in the Next.js server process environment. The homepage uses dynamic rendering to read this value at request time; setting it only during `next build` is insufficient. Restart the Next.js process after changing it. The homepage uses the selected center for the public assistant and published FAQ loading. Without a configured slug, the assistant widget is hidden and the existing static FAQ copy remains available.

Endpoint:

- POST /api/public/centers/{center}/assistant/messages

Request:

    {
      "message": "What courses are available?",
      "locale": "en",
      "conversation_id": null
    }

The response includes conversation_id, answer, status, and sources.

Answer statuses: `answered_greeting` / `answered_identity` / `answered_how_are_you` / `answered_thanks` / `answered_farewell` (deterministic small talk in EN/FR/AR-Darija, no AI provider needed), `answered_from_faq` (exact published FAQ copy), `answered_from_catalogue` (published course facts), `answered_general` (Gemini general knowledge, only for non-center questions and only when `ASSISTANT_PROVIDER=gemini` and `ASSISTANT_GENERAL_ANSWERS` is on), `no_verified_match` / `no_verified_answer` (deliberate abstention). Retrieval also applies synonym collapsing (tuition/fee/enrol/التسجيل...) and one-typo fuzzy token matching so common phrasings and small typos still find the published FAQ/course.

## WhatsApp Cloud API setup

1. Create a Meta Business Portfolio, WABA, and Meta app. Add the WhatsApp product to the app.
2. Add a dedicated business phone number to the WABA and copy its Phone Number ID from WhatsApp Manager. Meta's current WABA `phone_numbers` collection is not a read edge; the app therefore cannot independently enumerate this list from the WABA endpoint.
3. Create a System User access token with the required WhatsApp permissions. Keep the token on the backend; never paste it into a frontend environment variable.
4. In the Meta App Dashboard, configure the HTTPS webhook callback as `https://<backend-host>/api/webhooks/whatsapp`, set the verify token, complete Meta's GET challenge, and subscribe the WhatsApp webhook `messages` field.
5. Set backend `WHATSAPP_APP_ID`, `WHATSAPP_APP_SECRET`, and `WHATSAPP_WEBHOOK_VERIFY_TOKEN`. The System User token must have the `whatsapp_business_management` and `whatsapp_business_messaging` permissions.
6. Save `waba_id`, `phone_number_id`, display phone number, and access token through the center-admin channel settings.
7. Register the phone number with Meta using its existing six-digit two-step verification PIN.
8. Verify the phone number. The API reads the configured phone-number node and requires the returned `id` to match the saved `phone_number_id`.
9. Click **Subscribe and verify this app on the WABA**. The backend sends `POST /{WABA_ID}/subscribed_apps` using the stored System User token, accepts Meta's documented `success: "true"` response (and boolean `true`), then performs `GET /{WABA_ID}/subscribed_apps` and requires the returned app list to contain the configured `WHATSAPP_APP_ID`. The read-after-write check ensures the correct app is linked to this WABA.
10. After the Meta GET challenge succeeds and the App Dashboard `messages` webhook field is subscribed, click **Confirm Meta App Dashboard webhook setup**. This stores a timestamped administrator attestation; it is not a Graph API check of the callback URL or webhook field.
11. The channel becomes active only after phone registration, phone-node verification, WABA app-subscription verification, and the administrator's webhook-setup confirmation.

The WABA-level check verifies that the app is attached to the WABA. The final operator confirmation does not technically inspect the callback URL or `messages` field; the center administrator must verify those in the Meta App Dashboard before confirming.

Webhook verification uses GET /api/webhooks/whatsapp. Webhook events use POST /api/webhooks/whatsapp and are authenticated using X-Hub-Signature-256 with the raw request body and Meta App Secret.

Admin routes:

- GET /api/centers/{center}/admin/assistant/whatsapp-channel
- PUT /api/centers/{center}/admin/assistant/whatsapp-channel
- POST /api/centers/{center}/admin/assistant/whatsapp-channel/register
- POST /api/centers/{center}/admin/assistant/whatsapp-channel/verify
- POST /api/centers/{center}/admin/assistant/whatsapp-channel/verify-subscription
- POST /api/centers/{center}/admin/assistant/whatsapp-channel/confirm-webhook-setup

Never expose the encrypted access token in an API response or frontend bundle.

## Queue worker

WhatsApp webhook requests only verify, persist, deduplicate, and enqueue work. The worker performs AI generation and message sending.

Run a dedicated worker that includes the whatsapp queue, for example:

    php artisan queue:work database --queue=whatsapp --tries=3 --timeout=30

The host must keep this worker running and restart it after deployments. Keep general jobs on a separate default-queue worker. Start with one dedicated WhatsApp worker to preserve per-conversation message ordering; add WhatsApp workers only after introducing per-conversation serialization. The application dispatches inbound processing and outbound sending after the database transaction commits.

A send is attempted once. A connection timeout, HTTP 408/5xx response, or successful response without a message ID is recorded as `unknown`, because Meta may have accepted the request without the application being able to confirm it; an explicit 4xx rejection is recorded as `failed`. Neither outcome is retried automatically, because an uncertain send can otherwise deliver the same WhatsApp message twice. Unknown sends require operational review.

## WhatsApp service window

The application stores the 24-hour customer service window from the timestamp of the latest inbound user message. Ordinary text responses are suppressed after the window closes. Approved templates are not implemented in this first iteration; they require a separate template-management and consent workflow. Status callbacks are applied monotonically. If Meta reports a status before the send job commits its provider message id, the callback is queued on the dedicated `whatsapp` queue only when a recent pending outbound message exists for the same recipient (using Meta's current nested `message.recipient_id` field, with legacy top-level fallback), then retried briefly instead of being acknowledged and discarded. Unmatched statuses for unrelated WABA messages are ignored.

Only text messages are handled. Other inbound message types receive a request to send text. Human handoff marks the conversation as human_handoff and stops automatic replies.

## Retention

Assistant conversations and message text are retained for the configured number of days (30 by default). The daily scheduler prunes expired conversations and their messages. The --pretend option reports what would be deleted without changing data.

Run manually:

    php artisan assistant:prune-conversations --pretend
    php artisan assistant:prune-conversations

## Production release gates

- Review applicable Meta and AI provider terms for the actual audience. Gemini API age restrictions can prohibit a public service likely to be accessed by under-18s.
- Complete Moroccan personal-data/privacy review, including CNDP obligations and any cross-border processing.
- Provide and verify the actual Meta Business Account, phone number, token, App ID, webhook callback and messages-field subscription in Meta App Dashboard, TLS endpoint, and worker process.
- Confirm message pricing, payment method, approved templates if out-of-window messaging is needed, and user opt-in before future proactive messages.
- Configure logs and alerts for failed jobs and outbound message failures.


## Website conversation ownership

Website conversation UUIDs are references, not authorization. Every new website conversation also receives a cryptographically random 256-bit bearer secret. The backend stores only its SHA-256 hash and sets the secret in a per-conversation, path-scoped HttpOnly cookie. The cookie uses SameSite=Lax, Secure in production, and a 24-hour lifetime; the response is marked no-store. The API requires the cookie alongside the conversation UUID on every follow-up request and returns 404 for missing or invalid cookies, including cross-center attempts. The secret is never returned in JSON, exposed to JavaScript, or placed in a URL. The widget stores only the non-secret UUID in tab-scoped sessionStorage and displays a notice that messages may be retained for follow-up (30 days by default). Conversation retention removes the associated hash. Production traffic must use HTTPS.

## Human handoff inbox

Center Admins can review conversations waiting for human intervention from the Public Assistant page. Results and message history are scoped to the active center, with a status filter for waiting, bot-handled, closed and all conversations. Admins can return a conversation to bot handling (including reopening a closed conversation), close it, and reply as staff from the inbox. WhatsApp staff replies are queued through the existing send job inside the 24-hour service window; website staff replies are delivered to the open chat widget through the cookie-authenticated polling endpoint `GET /api/public/centers/{center}/assistant/messages?conversation_id=...&after=...`. Replying while a conversation is closed is rejected (409) until it is reopened. When a conversation first moves to `human_handoff`, active center administrators receive an e-mail notification (`AssistantHandoffNotification`); notification failures are logged and never block the visitor reply.


## Stale WhatsApp job recovery

Schedule the Laravel scheduler as usual. Every five minutes, `assistant:recover-stale-messages`:
- Re-queues inbound messages left in `processing` for at least the configured threshold (10 minutes by default).
- Re-dispatches inbound messages still `pending` past the threshold, covering jobs lost from the queue before any worker claimed them (the processing job is idempotent per inbound message).
- Re-dispatches outbound WhatsApp messages still `queued` past the threshold, covering lost send jobs; the send job re-checks conversation state and the service window before calling Meta.
- Marks outbound messages left in `sending` for at least that threshold as `unknown`, rather than retrying an ambiguous send that Meta may already have accepted.
- Keeps unknown outbound sends out of the send queue. A later Meta status webhook can reconcile an unknown send only if its provider message ID was persisted before the worker stopped; otherwise the unknown result requires manual review.

Run manually with `php artisan assistant:recover-stale-messages --minutes=10`. Run the `whatsapp` queue worker continuously so re-queued inbound messages can be processed.


## Website language and handoff behavior

Both public channels use the shared backend locale resolver. Arabic script and common Latin-script Moroccan Darija are detected as Arabic; French and English are detected from clear language markers. Ambiguous short follow-ups retain the existing conversation locale.

Website conversations use the same handoff states as WhatsApp. An explicit request for a person moves a bot conversation to `human_handoff`; later visitor messages remain in the center-scoped inbox and do not invoke the AI provider. A closed conversation remains closed and receives only the static center-contact response. The administrator can explicitly resume bot handling or close the conversation from the inbox.

Visitors are given the center's published phone/email details in the immediate handoff acknowledgement, and staff are notified by e-mail at the same time.
