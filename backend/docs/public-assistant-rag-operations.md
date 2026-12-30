# Public Assistant RAG Operations

## Configuration

Keep credentials in the backend runtime environment only. `GEMINI_API_KEY` and `QDRANT_API_KEY` must not be sent to the Next.js client or written to logs. Configure:

```env
ASSISTANT_PROVIDER=gemini
GEMINI_API_KEY=...
GEMINI_MODEL=gemini-3.5-flash-lite
GEMINI_EMBEDDING_MODEL=gemini-embedding-2
GEMINI_MAX_TOOL_ROUNDS=4
GEMINI_MAX_TOOL_CALLS=8
GEMINI_QUOTA_ENABLED=true
GEMINI_RPM_SAFETY_LIMIT=10
GEMINI_TPM_SAFETY_LIMIT=30000
GEMINI_DAILY_INTERNAL_BUDGET=500
GEMINI_QUOTA_TIMEZONE=America/Los_Angeles
QDRANT_URL=https://your-qdrant-host
QDRANT_API_KEY=...
QDRANT_COLLECTION=ecole_public_assistant_knowledge_v1
QDRANT_VECTOR_SIZE=3072
```

Use a shared atomic `CACHE_STORE` for multiple Laravel instances. The quota manager uses a cache lock, per-model minute request/token counters, and one internal daily generation budget. The configured RPM/TPM values are safety thresholds; actual Gemini limits are project/model-specific and must be checked in AI Studio. The daily window uses configurable timezone and defaults to Pacific time.

The vector collection is created on the first indexing job. The deployment must use a Qdrant release that supports the Query API (`/points/query`). The application currently fuses Qdrant dense results with a center-scoped SQL BM25 leg using RRF, then re-reads published FAQ rows from MySQL before returning context. MySQL remains authoritative.

## Queue and reindexing

Run a worker that consumes the assistant indexing queue:

```bash
php artisan queue:work --queue=assistant-index,default
```

Published FAQ create/update/publish changes queue idempotent indexing. Unpublishing and deleting queue Qdrant removal. Failed jobs use bounded queue retries and expose `index_status=failed` on FAQ records.

Queue all published FAQs again after configuring or changing the embedding index:

```bash
php artisan assistant:reindex-faqs
```

Target one center by database ID or retry failed rows only:

```bash
php artisan assistant:reindex-faqs --center=1
php artisan assistant:reindex-faqs --failed-only
```

The center admin API also provides a reindex action and returns per-FAQ indexing status.

Apply pending database changes with `php artisan migrate`. The center admin assistant page shows 30-day counts for conversations, handoffs, replies, fallback responses, Gemini usage, tool calls, latency, and FAQ index state. Tool telemetry stores tool names and timing only; it does not store model arguments or visitor text.

A queue log entry marked `DONE` means the job handler completed. When Gemini/Qdrant are not configured, it intentionally records the FAQ as `pending` without writing a vector; check each FAQ's index badge or the dashboard index counts to confirm actual indexing.

## Gemini Free Tier

Select a model that the actual Google AI Studio project currently permits. Model IDs are environment-configurable; this repository does not enable billing. Google applies rate limits per project, varies limits by model, and documents daily request reset at midnight Pacific. A model/API key alone cannot establish that a project has usable Free Tier quota. Check the project's AI Studio usage and rate-limit dashboard before enabling the provider.

Gemini tool calls are executed by Laravel. The bounded loop is configured with maximum rounds and total calls. Domain tools receive the server-resolved center and reject unexpected arguments; the model cannot supply a tenant ID or SQL.

## Current operational limitations

- The live Google project and Qdrant endpoint are not configured in this workspace, so embedding and dense retrieval have not been live-tested.
- The current hybrid implementation covers published FAQs. Course facts continue to use authoritative MySQL domain services and are not copied into Qdrant.
- A 250-case synthetic tool-routing benchmark fixture exists at `tests/fixtures/public_assistant_benchmark.jsonl`. Because source relevance labels require the actual center FAQ/catalogue corpus, Recall@5/Precision@5/MRR have not been computed and no retrieval quality target is claimed.
- Structured memory stores locale, the active public course hint, and up to five labels from verified public sources. It does not summarize or retain raw visitor messages.
- General educational answers require a functioning Gemini model. When unavailable or quota-blocked, the existing safe deterministic fallback remains active.
