# PR-4C.4 temporal conflict policy

Schedule publication checks recurring slot conflicts over the complete shared UTC interval formed by the target and competing cohort versions, cohort lifetimes, and teacher assignment effective intervals. All intervals are half-open: an occurrence ending at the interval boundary does not overlap an occurrence beginning there.

Finite shared intervals are checked in full, regardless of duration. The publisher does not impose a maximum cohort lifetime and does not truncate checks after a fixed number of weeks or years.

An open-ended shared teacher interval cannot be proven conflict-free across future timezone database changes. If a pair of slots shares a teacher over an interval with no upper boundary, publication fails with `unbounded_teacher_conflict_window`. To publish, an operator must provide a finite cohort end and finite assignment/version boundary so the actual shared interval is bounded. This policy can require an end date on otherwise open-ended cohorts when their recurring schedules share a teacher. Product owners should account for that lifecycle requirement when cohorts and assignments are created or extended.

For local occurrences, a nonexistent spring-forward wall time is skipped. An ambiguous fall-back wall time resolves to its earliest UTC instant. Both slot boundaries use the same resolver; if either boundary does not exist, that occurrence is skipped.

Published versions retain their timezone snapshot. A missing or invalid snapshot is treated as corrupted version data and fails publication validation; the current center timezone is never substituted.
