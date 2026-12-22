---
name: billing-domain-review
description: "Review Ecole billing and payment record rules, monetary integrity, enrollment coverage, idempotency, corrections, voids, and audit controls."
---

# Billing and Financial Domain Review

Use for fees, billing, payment records, coverage periods, corrections, voids, reconciliation, and financial reports.

1. Define payer, payee, operator, agreement, and source of truth.
2. Distinguish software payment records from actual money movement or gateway collection.
3. Confirm currency, precision, rounding, fee snapshots, paid dates, billing anchors, coverage windows, and partial-payment rules.
4. Trace enrollment lineage and transaction lifecycle, including idempotency, retries, correction, void, audit attribution, and concurrency.
5. Reconcile summary balances with underlying non-voided transactions.
6. Test duplicate/replayed requests, mismatched idempotency payloads, unauthorized tenant/role access, and concurrent writes.
7. Record immutable history and avoid silent mutation/deletion of financial facts.
8. Escalate tax, accounting standards, legal, and payment provider rules to qualified specialists.

Output: confirmed rules, transaction lifecycle, source-of-truth fields, invariants, authorization/audit risks, edge cases, acceptance criteria, tests, unresolved assumptions. Never invent fee, tax, or legal policy.
