## Outcome

<!-- What user problem does this change solve? Link the issue or decision. -->

## Scope

- [ ] Acceptance criteria are explicit and observable.
- [ ] Unrelated refactors and speculative features are excluded.
- [ ] Existing domain behavior and API contracts are preserved or intentionally versioned.

## Risk review

- [ ] Tenant ownership and server-side authorization reviewed (or N/A with reason).
- [ ] Student/teacher personal data, uploads, media, and external inputs reviewed (or N/A with reason).
- [ ] Learning experience, educational psychology, assessment feedback, and motivation reviewed (or N/A with reason).
- [ ] UX/UI, responsive behavior, keyboard access, and accessibility reviewed (or N/A with reason).
- [ ] Fees, payment records, currency, coverage, reconciliation, and audit trail reviewed (or N/A with reason).
- [ ] Customer/user assumptions validated or explicitly marked unvalidated.
- [ ] SEO, local search, content claims, acquisition, conversion, and measurement reviewed (or N/A with reason).
- [ ] Migrations, concurrency, rollback, and operational impact reviewed (or N/A with reason).

## Verification evidence

| Check | Command / evidence | Result |
|---|---|---|
| Focused regression test |  | PASS / FAIL / BLOCKED / NOT RUN |
| Backend suite |  | PASS / FAIL / BLOCKED / NOT RUN |
| Frontend lint and type checks |  | PASS / FAIL / BLOCKED / NOT RUN |
| Frontend tests and build |  | PASS / FAIL / BLOCKED / NOT RUN |
| Browser acceptance / manual checks |  | PASS / FAIL / BLOCKED / NOT RUN |
| Mobile and accessibility checks |  | PASS / FAIL / BLOCKED / NOT RUN |
| Financial integrity checks |  | PASS / FAIL / BLOCKED / NOT RUN |

## Specialist intervention

<!-- Name only profiles that actually reviewed this change; summarize findings and resolutions. -->
- Product / domain:
- Customer research:
- Architecture:
- Backend / frontend:
- UX/UI & accessibility:
- Security / privacy:
- Learning experience / educational psychology:
- Billing / financial domain:
- Growth / SEO / content:
- QA:
- DevOps / release:
- Behavioral delivery:

## Release notes

- Migration / data backfill:
- Environment or secret changes:
- Rollback or forward-recovery:
- Known limitations / follow-up issue:

## Final reviewer checklist

- [ ] Diff reviewed for secrets, personal data, and unrelated edits.
- [ ] Required CI checks are green on this commit.
- [ ] Skipped or unavailable checks are explained.
- [ ] No production deploy or merge occurred without authorization.
