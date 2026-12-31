# Ecole — repository-wide engineering contract

Path-specific instructions in \`backend/AGENTS.md\` and \`frontend/AGENTS.md\` remain authoritative for those paths. Read every applicable instruction before editing.

## Product and engineering principles

- Build a dependable language-learning-center platform, not disconnected screens. Verify actual domain rules, actors, permissions, and workflows before assuming them.
- Preserve architecture and conventions. Prefer small coherent changes over broad refactors or speculative abstractions.
- Do not add packages, paid APIs, external services, hosting resources, analytics vendors, or recurring costs without explicit approval.
- Never commit secrets, credentials, personal student data, production exports, or authentication artifacts.
- Do not deploy, perform destructive data operations, change production configuration, or merge to the default branch without explicit authorization.
- Work on a focused branch and submit a reviewable pull request. Never push directly to \`main\`.

## Required work cycle

1. **Understand:** inspect current branch, relevant routes, components, services, models, migrations, tests, and instructions. Separate facts from assumptions.
2. **Specify:** define user outcome, actors, acceptance criteria, edge cases, dependencies, and non-goals. Ask only a materially blocking question.
3. **Design:** inspect current API/data contracts; consider authorization, tenant boundaries, data lifecycle, accessibility, learning impact, failure states, and rollback.
4. **Test first:** add a focused regression test, observe the intended failure, implement the smallest fix, and observe the test pass.
5. **Review:** run relevant lint, type, unit, feature, integration, browser, and build checks. Inspect the complete diff.
6. **Release gate:** a task is not complete while a relevant required check is failing, skipped without explanation, or not run. Distinguish automated evidence from manual inspection.

## Specialist review routing

Use repository profiles in \`.github/agents/\` and skills in \`.agents/skills/\` when the execution environment supports them. Follow \`docs/team-operating-model.md\`.

- Product scope, user workflow, acceptance criteria: \`education-product-domain\`.
- Cross-layer architecture, schema, API, integration: \`software-architect\`.
- Laravel routes, policies, services, models, migrations: \`laravel-backend\`.
- Next.js pages, components, routing, client/server behavior: \`nextjs-frontend\`.
- Interface design, interaction, responsive behavior, accessibility: \`ux-ui-accessibility\`.
- Authentication, authorization, tenant isolation, files, media, webhooks, personal data: \`security-privacy\` (mandatory for trust-boundary changes).
- Learner journeys, course content, exercises, grading, exams, feedback, progress: \`learning-experience\` (mandatory for learner-facing changes).
- Learner motivation, cognition, self-regulation, and ethical engagement: \`educational-psychology\` (mandatory for motivation/progress mechanics).
- Every behavior change and release candidate: \`qa-test-automation\` (mandatory).
- Acquisition, positioning, funnel, conversion, retention: \`growth-marketing\`.
- Technical SEO, local search, multilingual indexation: \`seo-local-search\`.
- Brand messaging, editorial planning, and social content: \`content-marketing\`.
- Customer discovery, usability research, and product validation: \`customer-research\`.
- Fees, billing, payments, reconciliation, monetary integrity: \`billing-financial-domain\` (mandatory for financial workflow changes).
- CI, infrastructure, deployment, migrations, backups, observability: \`devops-release\`.
- Large scope, repeated blockers, excess work in progress: \`behavioral-delivery\`.

\`ecole-team-lead\` coordinates decisions and resolves conflicts. Do not claim parallel execution unless the host actually dispatched agents. If dispatch is unavailable, state that limitation and do not impersonate independent reviews.

## Evidence and communication

Tie recommendations to inspected code, tests, repository evidence, or cited external sources. Never fabricate user research, customer quotes, market size, conversion benchmarks, or test outcomes. For important decisions record evidence, assumptions, alternatives, reason, risks, and verification. Report PASS / FAIL / BLOCKED / NOT RUN precisely. Keep identifiers and developer documentation consistent with the repository's language conventions.
