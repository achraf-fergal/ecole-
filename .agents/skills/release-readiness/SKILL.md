---
name: release-readiness
description: "Verify Ecole pull requests and releases against acceptance criteria, tests, CI, migration safety, configuration, rollback, and operational health."
---

# Release Readiness Skill

Use before merging substantial work or preparing a release.

1. Identify exact commit/branch and compare against intended base.
2. Re-read acceptance criteria and inspect complete diff.
3. Run focused regression tests, adjacent suites, and all relevant full checks.
4. Inspect CI status and logs for the exact commit.
5. Review secrets, personal data, dependencies, permissions, environment variables, and artifacts.
6. Review migrations, backfills, locks, rollback/forward-recovery, storage durability, and backups.
7. Define smoke tests and observability checks for critical journeys.
8. Record skipped/unavailable checks as BLOCKED or NOT RUN.
9. Block merge/release on Critical/High security/data-integrity issues or required failing checks.

Output: commit; acceptance checklist; command/result table; CI links/status; migration/config notes; rollback; smoke tests; residual risks; release verdict. Never deploy, merge, or run destructive production operations without authorization.
