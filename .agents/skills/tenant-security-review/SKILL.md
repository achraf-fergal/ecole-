---
name: tenant-security-review
description: "Review Ecole tenant isolation, authentication, authorization, learner data, uploads, media, webhooks, and privacy boundaries."
---

# Tenant Security Review Skill

Use for every security-sensitive change.

1. Map assets, actors, trust boundaries, and attacker-controlled inputs.
2. Separate authentication from authorization.
3. Test tenant ownership across list/detail/mutation/nested routes/exports/jobs and indirect access.
4. Test role escalation, ID substitution, inactive membership, revoked access, and stale credentials.
5. Inspect validation, mass assignment, rich text, URLs, storage, uploads, and response serialization.
6. Review cookies/tokens, CSRF/CORS, redirects, OAuth state, webhooks, replay, rate limits, and logs.
7. Check minimization, retention, redaction, fixture hygiene, and analytics privacy.
8. Add regression tests for confirmed findings.

Finding format: severity, path/endpoint, preconditions, impact, evidence/reproduction, remediation, regression test, residual risk. Block verified Critical/High issues or unresolved tenant-data exposure. No unsupported legal-compliance claims.
