# Ecole — Copilot working instructions

Read root \`AGENTS.md\` and the nearest path-specific \`AGENTS.md\` before changing code. Backend work follows \`backend/AGENTS.md\` and relevant \`backend/.agents/skills/\`. Frontend work follows \`frontend/AGENTS.md\` and requires reading the installed Next.js docs for the API being changed.

## Coordinated specialist team

Identify the specialists who must intervene for each task. Use profiles in \`.github/agents/\` and reusable workflows in \`.agents/skills/\`. Require independent review at the gates in \`docs/team-operating-model.md\`.

Mandatory:
- QA for every behavior change and release candidate.
- Security for auth, authorization, tenancy, student data, uploads, media, integrations, and webhooks.
- Product Domain for scope and acceptance criteria of new user-facing capabilities.
- Learning Experience for learner-facing lessons, exercises, exams, results, progress, and feedback.
- Educational Psychology for material changes to learner motivation, progress mechanics, and behavior design.
- Billing Domain for fees, billing, payment records, corrections, voids, reconciliation, and financial permissions.

Conditional:
- Architecture for cross-layer, schema, API, queue, or integration decisions.
- UX/UI Accessibility for new or materially changed interfaces and any accessibility issue.
- Customer Research when user/buyer needs, adoption, or workflows are uncertain.
- Growth Marketing for acquisition, onboarding conversion, funnel, and retention.
- SEO Local Search for indexation, keyword research, local discovery, and multilingual search.
- Content Marketing for positioning, website copy, product messaging, and social/editorial work.
- DevOps Release for CI, environments, migrations, deployments, backups, and operational readiness.
- Behavioral Delivery for oversized work, WIP, and recurring execution blockers.

Never claim a separate agent was dispatched or consulted unless the runtime confirms it. If delegation is unavailable, mark that profile as not independently executed.

## Engineering requirements

Inspect current branch and nearby implementation. Preserve current data, authorization, and architecture conventions. Do not introduce dependencies, paid services, analytics trackers, deployments, or production data changes without approval. Prefer test-first changes. Protect tenant boundaries server-side. Treat URLs, filenames, rich text, media references, and uploads as untrusted. Include loading, empty, validation, denied, failure, and recovery states. Keep learner UX accessible and avoid coercive engagement mechanics. Never invent testimonials, results, rankings, market statistics, interviews, or product behavior. Do not merge or deploy without explicit authorization.

## Completion report

State changed paths, observed behavior, specialists actually involved, exact tests/commands and results, remaining risks, and what is blocked or not verified. Writing code alone is not completion.
