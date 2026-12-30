# Public Assistant RAG Implementation Audit

Audit baseline: current branch `feat/public-assistant-e2e-acceptance`, commit `7460905`.

## Existing architecture

- `PublicAssistantController` owns website conversation persistence, cookie-bound conversation access, locale resolution, handoff state, and response persistence.
- `ProcessInboundWhatsAppMessage` owns inbound message processing and calls the same `AssistantEngine`; outbound delivery remains a separate queued job.
- `AssistantEngine` handles small talk, calls `AssistantKnowledgeResolver`, optionally calls `AssistantModel`, and falls back to deterministic answers.
- `AssistantKnowledgeResolver` performs lexical scoring over published, center-scoped FAQs and published courses. Course facts use `PublicCoursePricingResolver` and `PublicCourseAvailabilityService`.
- `GeminiAssistantModel` uses a direct Google HTTP request and parses a constrained JSON text response. It does not implement Gemini function calling or tool rounds.
- Assistant tables currently cover FAQs, WhatsApp channel credentials, conversations, and messages. There are no knowledge-source/chunk, vector-index, quota-usage, or rolling-summary tables.
- Laravel is 13.17+, PHP requirement is 8.3+, and the existing API tests use in-memory SQLite. `laravel/ai` is not currently installed.
- The frontend and Laravel API contracts are already used by both assistant channels; preserve those contracts.

## Verified gaps

1. If FAQ/course retrieval returns no rows, `AssistantEngine` returns a fallback before invoking Gemini. General educational questions therefore cannot reach a model.
2. Retrieval is lexical and has no dense/sparse vector index, fusion, reranking, or retrieval benchmark.
3. No app-owned, validated domain tool registry or bounded Gemini tool loop exists.
4. Gemini configuration currently exposes provider, model, and base URL only. There is no centralized quota pacing, token budget, usage ledger, retry classifier, or shared daily budget.
5. No knowledge ingestion lifecycle, indexing jobs, source version/hash metadata, or Qdrant deployment configuration exists.
6. Existing conversation history is bounded to six messages, but no structured state or rolling summary exists.
7. Existing tests cover assistant persistence, recovery, retention, WhatsApp flows, and locale/handoff behavior; no complete tool, retrieval, quota, or cross-center agent security suite exists.

## Compatibility and external evidence

- Laravel's current Laravel 13 AI SDK documentation describes agents, tools, structured output, and Gemini support. The package is not installed, so its concrete installed-version behavior must be verified before migration. Keep a small application adapter boundary to preserve the existing `AssistantModel` contract.
- Google documents Gemini function calling as a model-returned function name and arguments which the application executes; application-side execution and bounded looping are required.
- Google documents project-scoped RPM/TPM/RPD limits and a midnight Pacific RPD reset. Actual limits vary by model and project, so do not encode a claimed universal Free Tier quota.
- Google currently documents `gemini-embedding-2` as its newest multimodal embedding model and `gemini-embedding-001` as available for text-only use. The chosen model and dimensionality must be configurable and recorded per index; verify Free Tier access for the actual project before production indexing.
- Qdrant supports dense plus BM25 hybrid retrieval and RRF. Tenant and publication filters must be part of every query, with MySQL revalidation before constructing model context.

## Risks

- Existing course services have rich lifecycle/capacity rules; new tools must delegate to them rather than query simplified tables independently.
- A public Gemini request must contain only public content. Do not include student records or unrestricted conversation metadata.
- Qdrant and Gemini credentials/infrastructure are not confirmed in this workspace. Implementations need fakes and graceful unavailable-provider behavior; live operation remains gated on external setup.
- Bulk indexing, quota coordination, and tool execution can multiply latency. Bound concurrency, output size, context, tool rounds, and retries.
- Never claim retrieval quality targets without a labeled benchmark and measured results.

## Implementation sequence

1. Add validated, center-scoped domain tools that wrap existing public course services and FAQ retrieval.
2. Introduce a provider adapter with explicit, bounded Gemini function-call execution while retaining deterministic fallbacks.
3. Add quota coordination/usage/error tracking with configurable limits and no billing activation behavior.
4. Add versioned public knowledge sources/chunks and an idempotent queue-backed indexing lifecycle.
5. Add Qdrant dense + lexical retrieval, RRF, strict tenant/publication filters, and MySQL source validation.
6. Add routing, public-only memory, Website/WhatsApp integration, observability, security tests, and a labeled benchmark.
7. Run relevant test suites and report live infrastructure blockers separately from verified code behavior.

## Initial test plan

- Unit tests for tool schema validation, routing, quota windows, retry classification, RRF, and memory selection.
- Feature tests for each domain tool, center isolation, published-only knowledge, website/WhatsApp parity, handoff, and provider failure/quota fallback.
- Deterministic Gemini/Qdrant fakes in CI; optional manual live integration checks behind explicit credentials.
- Retrieval benchmark with at least 250 labeled examples before reporting Recall@5, Precision@5, or MRR.

## Implementation status (core implementation present; some acceptance items remain)

- Implemented: trusted-center domain toolbox, published-course reads through existing pricing/availability services, FAQ search, public contact, handoff signal, strict rejection of extra model arguments, and bounded Gemini function-call rounds/call count.
- Implemented: exact Gemini `countTokens` preflight for generation requests, shared cache-lock RPM/TPM safety counters, a project-wide internal daily call budget, Pacific-reset default, and usage rows storing only provider-reported token metadata. Structured logs record tool/retrieval counts and latency without user text.
- Implemented: Gemini text embedding adapter, Qdrant dense FAQ index, center/publication filters, SQL BM25 fallback/fusion via RRF, MySQL source revalidation, queue-driven idempotent FAQ indexing/deletion, status columns, reindex command, and center-admin reindex/delete endpoints.
- Implemented: general language-learning questions may reach the configured model when deterministic center retrieval is empty. Website and WhatsApp consume the same engine, including its handoff status. Retrieval logs omit query and message text.
- Implemented: rolling memory of up to five verified public source labels plus a current public course hint; no raw message text is added to memory.
- Implemented: center-scoped admin metrics for conversations, handoffs, replies, fallback responses, Gemini token/latency/error counts, tool usage/latency, and FAQ indexing state.
- Verified locally: 105 backend unit and assistant/channel/admin feature tests pass (1,160 assertions); Pint passes on changed PHP files; targeted frontend ESLint and `tsc --noEmit` pass; benchmark fixture validation passes; `git diff --check` passes.
- Not yet complete: optional second-stage reranker, corpus-labeled retrieval benchmark execution, browser E2E, and live Gemini/Qdrant verification.
- Benchmark fixture: `tests/fixtures/public_assistant_benchmark.jsonl` contains 250 synthetic, tool-labeled cases in the requested language/intent categories. It does not yet contain center-specific relevant source IDs, so Recall@5, Precision@5, and MRR cannot yet be computed honestly.
- External setup still required: a Google AI Studio project with the selected model and embedding access, Qdrant endpoint/key, shared cache and queue workers. Free-tier eligibility and limits cannot be established from source code. The complete unfiltered backend test suite was attempted earlier but stalled in this environment; targeted unit and feature suites listed above completed.
