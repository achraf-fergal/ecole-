# Ecole — Copilot working instructions

Read root \`AGENTS.md\` and the nearest path-specific \`AGENTS.md\` before changing code. Backend work follows \`backend/AGENTS.md\` and relevant \`backend/.agents/skills/\`. Frontend work follows \`frontend/AGENTS.md\` and requires reading the installed Next.js docs for the API being changed.

## Coordinated specialist team

Identify the specialists who must intervene for each task. Use profiles in \`.github/agents/\` and reusable workflows in \`.agents/skills/\`. Require independent review at the gates in \`docs/team-operating-model.md\`.

Mandatory:
- QA for every behavior change and release candidate.
- Security for auth, authorization, tenancy, student data, uploads, media, integrations, and webhooks.
- Learning Experience for learner-facing courses, lessons, exercises, exams, results, progress, and feedback.
- Product Domain for scope and acceptance criteria of new user-facing capabilities.

Conditional:
- Architecture for cross-layer, schema, API, queue, or integration decisions.
- Growth Marketing for acquisition, onboarding, SEO, content, and retention.
- DevOps Release for CI, environments, migrations, deployments, backups, and operational readiness.
- Behavioral Delivery for oversized work, WIP, and recurring execution blockers.

Never claim a separate agent was dispatched or consulted unless the runtime confirms it. If delegation is unavailable, mark that profile as not independently executed.

## Engineering requirements

Inspect current branch and nearby implementation. Preserve current data, authorization, and architecture conventions. Do not introduce dependencies, paid services, analytics trackers, deployments, or production data changes without approval. Prefer test-first changes. Protect tenant boundaries server-side. Treat URLs, filenames, rich text, media references, and uploads as untrusted. Include loading, empty, validation, denied, failure, and recovery states. Keep learner UX accessible and avoid coercive engagement mechanics. Never invent testimonials, results, rankings, market statistics, or product behavior. Do not merge or deploy without explicit authorization.

## Completion report

State changed paths, observed behavior, specialists actually involved, exact tests/commands and results, remaining risks, and what is blocked or not verified. Writing code alone is not completion.
