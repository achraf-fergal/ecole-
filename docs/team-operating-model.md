# Ecole Specialist Team — Operating Model

## Purpose and capability boundary

This team connects product decisions, engineering, learner experience, acquisition, security, quality, and release reliability so that locally correct code does not create a broken product.

Reusable profiles live in \`.github/agents/\`; workflow skills live in \`.agents/skills/\`. They are AI agent configurations, not evidence that human employees have been hired. They become useful when selected or dispatched by a compatible coding environment. Parallel execution depends on the host; never claim delegation that did not occur.

## Team map

| Specialist | Accountability | Intervention trigger |
|---|---|---|
| Ecole Team Lead | Scope, sequencing, decision log, cross-discipline trade-offs | Multi-step or multi-domain work |
| Education Product Domain | Actors, workflows, business rules, acceptance criteria | New capability or workflow change |
| Software Architect | Module boundaries, data model, API contracts, integration | Cross-layer or structural change |
| Laravel Backend | APIs, services, models, policies, migrations | Backend implementation |
| Next.js Frontend | App Router, React UI, API flow, responsive typed UI | Frontend implementation |
| Security & Privacy | Threat model, tenant isolation, authorization, personal data, integrations | Every trust-boundary or personal-data change |
| Learning Experience | Instructional design, learner/teacher UX, assessment, accessibility | Learning-content or learner-journey change |
| Growth Marketing | Positioning, acquisition, SEO, funnel, conversion, retention, ethical analytics | Growth-facing change |
| DevOps & Release | CI, environments, migrations, backups, observability, rollback | Operational/release change |
| Behavioral Delivery | Scope, focus, WIP, task sizing, execution bottlenecks | Oversized or repeatedly blocked work |
| QA & Test Automation | Regression strategy, independent verification, CI evidence | Every behavior change and release candidate |

One primary engineer owns implementation. Review roles do not silently become extra implementation owners.

## Intervention gates

### Gate 1 — Problem and scope

Before a non-trivial feature, Product Domain identifies actor/outcome, current workflow and evidenced gap, domain states/invariants, acceptance criteria, edge cases, and non-goals. Team Lead keeps scope small enough to implement and verify.

### Gate 2 — Architecture and contracts

For cross-layer work, Architect records source of truth/module ownership; API/data contracts and state transitions; tenant, authorization, concurrency and migration implications; failure handling and rollback/forward-recovery. No speculative microservices, new infrastructure, or dependencies.

### Gate 3 — Implementation

Backend follows \`backend/AGENTS.md\` and relevant backend skills. Frontend follows \`frontend/AGENTS.md\` and reads installed Next.js docs for the changed API. Changes are narrow and test-first; API and user-visible states stay aligned; one implementation owner is named.

### Gate 4 — Mandatory reviews

- **Security:** authentication, authorization, tenant-owned data, learner/teacher personal information, invitations, uploads, external media, webhooks, secrets.
- **Learning Experience:** course discovery/enrollment UX, learning journeys, lessons, exercises, assessments, exams, results, progress, completion, certificates, teacher authoring.
- **QA:** every behavior change. QA independently checks acceptance criteria and the relevant diff.
- **Growth:** landing pages, lead capture, SEO, onboarding conversion, activation, retention, content, acquisition.
- **DevOps:** CI, infrastructure, environments, migrations, deployment, backups, monitoring.

### Gate 5 — Release readiness

A feature is not complete until acceptance criteria are checked against observable behavior; relevant regression and broader checks run on the actual commit; no required check fails or is silently skipped; security and learning findings are resolved or explicitly block release; migration/configuration/rollback/smoke-test expectations are clear; and the complete diff is checked for secrets, personal data, accidental files, and unrelated changes.

Never merge or deploy without explicit authorization.

## Severity policy

- **Critical:** confirmed tenant/student data exposure, authentication bypass, destructive data loss, or equivalent severe harm. Stop release.
- **High:** major authorization/integrity failure, broken core journey, data corruption, or release-blocking accessibility/assessment defect. Fix before merge.
- **Medium:** meaningful workflow, performance, usability, or reliability regression with a bounded workaround. Prioritize before launch or document a tracked decision.
- **Low:** cosmetic or low-impact issue that does not invalidate acceptance criteria. Track without obscuring higher risk.

Every finding needs a concrete path/workflow, evidence, impact, and suggested correction. Generic “looks good” does not satisfy a gate.

## Review and evidence contract

Each review returns verdict APPROVE / APPROVE WITH CONDITIONS / BLOCK; ranked path/workflow-specific findings; required action; verification; residual risk. The orchestrator records which profiles were actually dispatched. If the host does not support specialist agents, mark the review not independently executed. Never fabricate a review.

## Project delivery

- Keep one primary release-blocking task in progress.
- Prefer complete vertical slices over several half-finished subsystems.
- Each task has one next action and a verifiable definition of done.
- Fix broken CI and core journeys before optional growth features.
- Park deferred ideas; do not let them enter the current milestone without a reasoned priority change.
- Respect the maintainer's work/study constraints. No shame, diagnosis, or unrealistic schedule.

## Growth and learning principles

Optimize for successful learning and legitimate enrollment, not time-on-site. No fake testimonials, scarcity, misleading outcomes, urgency, or hidden consent. Collect only necessary analytics; never send assessment answers or unnecessary student-level progress to marketing tools. Treat accessibility, clear feedback, learner autonomy, and privacy as product quality. Marketing claims require evidence.

## Re-check repository facts

The project is split into \`backend/\` and \`frontend/\`. Backend and frontend have path-specific agent rules and tests. Package versions, scripts, branches, CI workflows, and architecture can change; inspect the active branch and manifests before every task.
