# Ecole Placement — Release Readiness Runbook

**Current decision: NO-GO for production or operational placement use.**  
**Scope:** this document defines the release procedure and evidence gates. It does not claim that staging, backups, restoration, external-provider playback, expert review, learner try-outs, or statistical validation have already happened.

## 1. Verified engineering baseline

Verified executable-code baseline: `d21e4bcac6ef3024e3ecbc90a826baa74c326df6`

- [Frontend CI](https://github.com/achraf-fergal/ecole-/actions/runs/51792285255): PASS — ESLint, Next.js route types, TypeScript, Node tests, and production build.
- [Backend CI](https://github.com/achraf-fergal/ecole-/actions/runs/51792285255): PASS — PHP 8.4 PHPUnit suite with SQLite and MySQL 8 acceptance.
- Timetable Management Playwright: PASS — run 51792285255.
- [Full-stack Browser Acceptance](https://github.com/achraf-fergal/ecole-/actions/runs/51792285050): PASS — all 17 general workflows, Placement lifecycle, and Placement Item Bank lifecycle on isolated MySQL + Laravel + Next.js + Chromium.
- Placement evidence includes Reading and Listening shared stimuli, browser navigation and signed audio access, learner submission/retake, manual-review result confirmation, reviewer inbox, author preview, and two-person Item Bank approval/publication/import.
- Item Bank evidence includes private audio upload/checksum and author-only/reviewer preview access; the authoring/list refresh race is fixed and covered by the passing lifecycle test.
- Provenance metadata now starts empty rather than asserting ownership; both Item Bank and shared-stimulus source URLs are HTTPS-only at the API boundary and browser form.
- FITB format switching restores only the generated placeholder and keeps additional author text; unit and browser checks pass.
- Desktop/mobile smoke screenshots and no-horizontal-overflow checks are attached to the Browser Acceptance artifact.

### Visual administration review

- Desktop: the Item Bank list and authoring form are visible together; Placement Builder separates identity, skill/question authoring, and Blueprint; reviewer results are grouped by candidate.
- Mobile: layouts stack without horizontal overflow and student Arabic/RTL result rendering is readable. Item Bank authoring and the reviewer inbox are long single-column workflows with substantial vertical scrolling. They are usable for trained staff, but desktop remains the more efficient administrative workspace; a future mobile-specific staged/summary navigation would improve efficiency without hiding required rights/review fields.
- PR #7 remains Draft / open / unmerged. No staging or production deployment was performed.

These passing checks prove the covered automated software workflows only. They do not prove production capacity, external-provider playback in production, production recovery readiness, content ownership/rights approval, human accessibility/usability, or psychometric validity and CEFR cut-score validity.

## 2. Staging promotion procedure

Use distinct Local/CI, Staging, and Production environments. Staging must be production-like but use non-production learner data.

### Staging entry checklist

- [ ] Record staging URL, API URL, deployment owner, and rollback contact.
- [ ] Store secrets in the deployment secret manager; never commit or attach them to test artifacts.
- [ ] Document database engine/version, cache, queue, private object-storage, mail, and scheduler configuration.
- [ ] Confirm TLS, APP_DEBUG=false, secure cookies, CORS, session domains, trusted proxies, and frame/embed policy.
- [ ] Provision a staging database with the production major engine version and relevant constraints/indexes.
- [ ] Provision private media storage with least-privilege read/write policies.
- [ ] Run the Laravel scheduler every minute (or the platform equivalent), so scheduled pruning executes.
- [ ] Configure health checks, error monitoring, logs, and deployment notifications.

**Current state:** no staging URL or deployment credentials were available in this work. These checks remain open.

### Deployment sequence

1. Freeze and record the exact candidate commit SHA.
2. Require CI and full Playwright acceptance to pass on that SHA.
3. Take pre-deployment database and private-object-storage checkpoints.
4. Deploy code to staging.
5. Apply forward migrations once under a deployment lock.
6. Verify the new video playback session table and item-bank listing index exist.
7. Verify the scheduler can execute the model-prune command.
8. Run admin, reviewer, student, cross-center, and provider smoke tests.
9. Capture screenshots, console errors, API failures, Laravel logs, and migration state.
10. Keep the release in staging until the human/content/measurement gates are approved.

Do not treat destructive migration rollback as the normal production rollback. The governed item-bank migration intentionally fails closed when data exists. Prefer a forward fix or an application rollback compatible with the current schema, with a migration-specific recovery plan prepared before deployment.

## 3. Database backup and restore

A migration test is not a backup/restore test. Recovery must restore relational data and private media together.

The service owner must approve:
- RPO (maximum acceptable data loss): TBD by the business owner.
- RTO (maximum acceptable recovery time): TBD by the business owner.
- Full backup and point-in-time recovery frequency/window.
- Object-storage versioning/snapshot frequency and retention.
- Encryption key ownership, rotation, and disaster-recovery custody.
- Retention/deletion policy for learner data.
- Geographic separation or immutable/offline copies where required.

Required backup contents:
- Database full backup plus transaction-log/binlog/PITR material where supported.
- Private object-storage assets, including lesson media, listening recordings, and documents.
- Deployment/migration metadata and a manifest with timestamps, commit SHA, database version, object-store snapshot IDs, and checksums.
- No live credentials embedded in the backup bundle.

### Restore drill required before production

- [ ] Restore a database backup into an isolated recovery environment.
- [ ] Restore the matching private-object-storage snapshot.
- [ ] Verify migration state, tenant-scoped row counts, and integrity constraints.
- [ ] Verify selected media objects and checksums.
- [ ] Open a lesson containing Reading and Listening material as an authorized student.
- [ ] Verify Placement revisions, source item-bank revisions, review history, and result audit records.
- [ ] Verify center isolation after restoration.
- [ ] Record achieved recovery time and data-loss window against the approved RPO/RTO.
- [ ] Record operator, timestamp, evidence, exceptions, and corrective actions.

**Current state:** no staging/production backup or restore was executed here. This gate remains open.

## 4. Video playback integrity and privacy

Video sessions are server-persisted and bound to center, student, lesson, published revision, step, asset, and provider. Heartbeats are bounded; unique watched ranges prevent replaying the same segment from inflating coverage; completion is transactional and idempotent; sessions expire and are pruned after a retention window.

Important limitation: browser-reported telemetry is not cryptographic proof that a human paid attention. YouTube and Cloudflare Stream telemetry reduce trivial elapsed-time bypasses but do not prove a human watched. Google Drive remains a separately labelled self-attestation path where automatic playback telemetry is unavailable.

### Staging provider tests

- [ ] Test a real embeddable YouTube video and a real Cloudflare Stream asset.
- [ ] Verify play, pause, buffering/waiting, seek forward/backward, replay, ended, network interruption, expired URL, provider error, and retry.
- [ ] Confirm progress does not increase during pause or long background gaps.
- [ ] Confirm replayed content ranges are not counted twice.
- [ ] Confirm elapsed time after session issuance alone never completes a step.
- [ ] Confirm another student or another center cannot reuse a session.
- [ ] Confirm expired, revoked-enrollment, unavailable-asset, and superseded-revision sessions cannot complete.
- [ ] Confirm duplicate completion requests are idempotent.
- [ ] Confirm raw session handles and student PII are not written to logs or browser artifacts.

**Current state:** mocked-provider E2E and browser lifecycle tests pass. No live account-backed YouTube/Cloudflare test was performed.

## 5. Security, tenant isolation, and observability

### Security gates

- [x] Targeted static review of student-facing Placement assignment, attempt, stimulus, and result serialization; no answer-key or provisional-result disclosure was found in the reviewed paths. See [placement-student-api-security-review.md](placement-student-api-security-review.md). Existing regression tests assert answer-key redaction, pending-result redaction, and cross-center/student ownership rejection. This is not a full security audit or a deployed-environment test.
- [ ] Review all Placement and Item Bank routes for center scoping and role checks.
- [ ] Test cross-center reads, writes, approvals, imports, audio previews, signed URLs, and result access.
- [ ] Test same-center cross-student session reuse.
- [ ] Test author self-review rejection and two-distinct-reviewer quorum on one immutable revision.
- [ ] Test expired/revoked memberships and changed lesson revisions.
- [ ] Review upload MIME, extension, size, disk, checksum, and path ownership checks.
- [ ] Review CSRF, throttling, secure cookies, CSP/frame policy, embed origins, and token leakage.
- [ ] Run dependency/security scanning and resolve or formally accept Critical/High findings.

### Observability gates

- [ ] Configure centralized exception reporting for staging and production.
- [ ] Use structured logs with request IDs, route, center ID, actor category, operation, and outcome where appropriate.
- [ ] Never log passwords, bearer tokens, video session handles, answer keys, private transcripts, or unnecessary student PII.
- [ ] Monitor heartbeat validation failures, session expiry, provider errors, Item Bank latency, and pilot report latency.
- [ ] Configure alerts with a named operational owner.
- [ ] Verify daily model pruning and the seven-day post-expiry retention window.

**Current state:** automated tenant/session checks pass in CI. No live security scan, alert-delivery test, monitoring integration, or operations drill was completed.

## 6. Performance and data integrity

The Item Bank uses bounded server-side pagination; frontend text search is debounced. A new acceptance test inserts 1,000 entries, requests bounded pages, verifies page boundaries, and caps listing query count to detect N+1 behavior.

Before production, measure on representative staging resources:
- [ ] Item Bank list/search latency at 1k, 10k, and projected production volume.
- [ ] Pilot report latency and memory at projected attempt/question volume.
- [ ] Query plans and index use for center/status/order/search filters.
- [ ] Concurrent authoring, reviewer decisions, imports, and publication conflicts.
- [ ] Concurrent heartbeats and simultaneous completion on one session.
- [ ] Database connection pool and media storage throughput.
- [ ] Backup/restore throughput against approved RPO/RTO.

The 1,000-entry test is a regression guard, not a production capacity benchmark. No production-scale load test has been performed.

## 7. UX and accessibility

- [ ] Review administrator workflows at desktop and tablet widths.
- [ ] Review student instructions, progress, pause/reconnect, submission, and confirmed result on mobile.
- [ ] Verify keyboard-only use, focus, screen-reader names/announcements, contrast, reduced motion, and error recovery.
- [ ] Verify Arabic RTL, French, and English for all new states and errors.
- [ ] Review loading, empty, denied, expired-session, retry, and network-loss states.
- [ ] Confirm student results never disclose keys, CEFR targets, provisional scores, or internal notes before authorized confirmation.

Playwright desktop/mobile captures are automated evidence, not a substitute for manual accessibility review or usability sessions with representative administrators and learners.

## 8. Assessment content and measurement gates

English pack v0.2.0 contains 16 draft items (4 per skill; 2 A1 and 2 A2 per skill) and four stimuli. All eight Reading/Listening item-embedded stimulus objects match the shared-stimulus objects. An internal desk review is recorded in placement-english-a1-a2-internal-content-pre-review.md.

That desk review is not expert approval or validity evidence.

Mandatory gates:
- [ ] Centre academic lead signs intended population, age range, learning context, placement decision, and consequences of misclassification.
- [ ] Rights register confirms ownership/licensing for each text, prompt, and recording.
- [ ] Both Listening audios are recorded/commissioned, privately stored, checksum-verified, and checked against the exact transcript by an independent reviewer.
- [ ] Two authorized independent reviewers (not the author) approve every exact immutable item revision.
- [ ] Material revisions create new immutable versions and receive fresh reviews.
- [ ] Cognitive try-outs are run with the intended learner population, consent, anonymous session codes, neutral probes, and recorded observations.
- [ ] A qualified assessment specialist defines the quantitative pretest/pilot sample and analysis plan.
- [ ] Pilot report includes item facility/item-rest evidence with uncertainty, options/distractors, omissions, missingness, first attempts vs retakes, exposure, reliability/classification consistency where appropriate, and fairness/DIF where data support them.
- [ ] Qualified experts document standard setting, external validation, score boundaries, and limits of interpretation.
- [ ] Product claims remain limited to Grammar, Vocabulary, Reading, and Listening unless Speaking and productive Writing are separately built and validated.

**Current decision:** NO-GO for operational placement. The 16-item draft, synthetic E2E fixtures, and automated checks do not establish stable skill scores, CEFR cut scores, reliability, fairness, or certification validity.

## 9. Go / No-Go

### GO requires

1. CI and full Playwright acceptance pass on the exact candidate SHA.
2. Staging smoke and real provider tests pass.
3. Backup/restore drill meets owner-approved RPO/RTO.
4. Security, tenant isolation, privacy, and monitoring reviews are approved.
5. Accessibility/usability review has no release-blocking issue.
6. Content rights, independent item approvals, learner try-outs, pilot analysis, standard setting, and external validation support the intended claim.
7. Release owner and centre academic/measurement owner sign the decision.

### NO-GO triggers

- Any failing or skipped required test.
- Any unresolved Critical/High security or cross-tenant issue.
- Missing or unverified backup/restore path.
- Missing provider test for a required video workflow.
- Missing audio, rights, or reviewer evidence for any operational Listening item.
- Unsupported CEFR claim, unapproved score bands, or absent measurement evidence for the intended placement decision.
- Student data or assessment keys exposed outside the authorized contract.

### Current release decision

**NO-GO for production and operational placement use.** The current allowed use is continued CI/staging preparation and completion of the provider, content, learner, measurement, security, and recovery evidence gates. Keep PR #7 Draft; do not merge or deploy on CI/Playwright success alone.
