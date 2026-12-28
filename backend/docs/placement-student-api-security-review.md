# Placement API — Student Data Exposure and Tenant Boundary Review

**Review type:** targeted static code review with existing automated-test inspection  
**Candidate branch:** `feat/placement-assessment-integrated`  
**Decision:** no confirmed answer-key disclosure in the reviewed student API paths; operational security approval remains **BLOCKED** pending the live controls listed below.

## 1. Scope and method

This review follows the student-facing Placement assignment, attempt, stimulus, and result response paths. It checks whether the response construction and route/service ownership checks expose answer keys, provisional placement recommendations, internal scoring, or another learner's assignment.

This is not a penetration test, a full application security audit, or a review of the deployed environment. No staging credentials, live tenant data, DAST scanner, dependency scanner, or production logs were available.

## 2. Findings

| Control | Source-level observation | Existing regression evidence | Assessment |
|---|---|---|---|
| Student route role | Student assignment and attempt endpoints are grouped under the student role middleware. | `PlacementTestTest::test_cross_center_assignments_non_students_and_attempt_ownership_are_rejected` | PASS in covered API tests |
| Active learner context | `studentContext()` checks active user, active center, center-scoped student role, and active center-scoped StudentProfile. | The same ownership/authorization test exercises non-student and cross-center rejection. | PASS in covered API tests |
| Assignment ownership | `studentAssignmentRecord()` scopes the assignment by current center and the authenticated user's StudentProfile. | The same test rejects a different student reading or updating the assignment. | PASS in covered API tests |
| Immutable attempt content | `studentAttemptPayload()` resolves the attempt's pinned PlacementTestRevision and only returns the stimuli referenced by that revision's questions. | Placement lifecycle tests exercise pinned revisions and student attempt responses. | PASS in covered path |
| Answer-option disclosure | Placement attempt option snapshots are created from option ID, text, and sort order; correctness is stored separately in the answer-key snapshot. Student serialization suppresses per-question correctness and correct-option fields for Placement candidates. | Tests assert the absence of `attempt.questions.0.correct_option_id`, `is_correct`, and answer-key paths before reviewer confirmation. | PASS in covered API tests |
| Provisional result disclosure | Candidate result summary withholds recommended level, skill scores, total score, and performance summary until an authorized review confirms the placement. | Tests assert these fields are absent while pending/manual-review, and only expose a limited performance summary after confirmation. | PASS in covered API tests |
| Cross-center isolation | Assignment lookup and student-profile lookup are center-scoped; admin test lookup is also center-scoped. | Cross-center admin/student access attempts are asserted as forbidden/not found. | PASS in covered API tests |
| Listening media capability | The student must own the center-scoped assignment and attempt; the stimulus must be referenced by a Listening question in the pinned revision; the current media asset must match the immutable media snapshot. Local streaming uses a short-lived signed URL and throttled signed route. | Tests cover byte-range streaming, no storage-key disclosure, foreign learner/center denial, unused-stimulus denial, revision-pinned audio changes, and signed URL access to unused stimuli returning not found. | PASS in covered API tests; live S3/production storage remains unverified |

## 3. Evidence locations

- `backend/routes/api.php`
  - Student Placement endpoints are grouped under `role:student`.
  - Center-admin Placement management endpoints are grouped under the center-admin route group.
  - Revision approval, result review, item review, and pilot analytics routes require `assessment_reviewer` where defined.
- `backend/app/Http/Controllers/Api/CenterAdminPlacementTestController.php`
  - `studentContext()`, `studentAssignmentRecord()`, `studentAssignment()`, `studentAttempt()`, `submitAttempt()`, `studentResultSummary()`, and `studentAttemptPayload()`.
- `backend/app/Services/Learning/ExerciseAttemptService.php`
  - Placement option snapshots exclude correctness flags; student serialization suppresses correctness and correct-answer details for Placement candidates.
- `backend/app/Http/Controllers/Api/PlacementStimulusController.php` and `backend/app/Services/Learning/PrivateStoredMediaAccessService.php`\n  - Student audio access validates the assignment, attempt, revision, referenced Listening stimulus, and exact media snapshot before returning a short-lived URL. Local private storage is streamed through a signed, throttled route with byte-range support.\n- `backend/app/Services/Learning/PlacementTestService.php`
  - Immutable revision question snapshots retain the answer key for grading, separate from the candidate-facing option snapshot.
- `backend/tests/Feature/Learning/PlacementTestTest.php`
  - Student result redaction assertions around the first lifecycle scenario.
  - Cross-center, non-student, and attempt-ownership rejection scenario.
  - Manual-review response redaction assertions.

## 4. Residual risks and required external evidence

These controls are **not** established by the static review or current CI:

1. Run authenticated DAST/API authorization tests against a production-like staging deployment, including IDOR/BOLA probes across two real test centers and two learner accounts.
2. Verify the configured S3/object-storage implementation issues correctly scoped, short-lived private media URLs and that access logs do not capture signed query strings. Current automated media evidence uses private local fake storage, not a live S3 bucket.\n3. Verify signed audio/media URLs are absent from analytics payloads and are not leaked to unauthorized learners.
4. Review actual application, reverse-proxy, CDN, and object-storage logs for answer keys, transcripts, bearer tokens, session handles, and unnecessary learner identifiers.
5. Run dependency and secret scanning on the exact candidate SHA; triage Critical/High findings.
6. Verify CSRF, CORS, CSP/frame policy, secure cookies, TLS, throttling, and trusted-proxy settings in staging.
7. Perform concurrency tests for simultaneous reviewer decisions, publication, assignment, and attempt submission against the target database engine.
8. Obtain the centre's privacy/data-retention approval and confirm consent/notice wording for pilot participants.

## 5. Release conclusion

**Targeted source review:** no confirmed answer-key or provisional-placement disclosure was found in the reviewed candidate-facing Placement response paths, and existing regression tests cover the principal redaction and ownership invariants.

**Release status:** still **NO-GO** for operational placement and production. The checks above do not establish deployed configuration, live authorization behavior, privacy compliance, media-access security, or independent security assurance. Keep PR #7 Draft until the full release gates are evidenced.
