import test from "node:test";
import assert from "node:assert/strict";
import {
  applyBillingMutation,
  calculateMonthlyPaymentAmount,
  calculateCoveragePeriod,
  chooseBillingHistoryOwners,
  localDateInTimezone,
} from "../components/admin/students/student-billing-helpers.mjs";

test("monthly payment amounts use decimal cents for whole covered months", () => {
  assert.equal(calculateMonthlyPaymentAmount("125.35", 3), "376.05");
  assert.equal(calculateMonthlyPaymentAmount("0.10", 12), "1.20");
  assert.equal(calculateMonthlyPaymentAmount("1.009", 1), null);
  assert.equal(calculateMonthlyPaymentAmount("9999999999.99", 2), null);
  assert.equal(calculateMonthlyPaymentAmount("125.35", 0), null);
});

test("coverage preview mirrors backend no-overflow month boundaries", () => {
  assert.deepEqual(calculateCoveragePeriod("2027-01-31", 0, 1), { from: "2027-01-31", until: "2027-02-28" });
  assert.deepEqual(calculateCoveragePeriod("2027-01-31", 1, 2), { from: "2027-02-28", until: "2027-04-30" });
  assert.equal(calculateCoveragePeriod("invalid", 0, 1), null);
});

test("successful billing mutations immediately update summary, timeline and voidable payment", () => {
  const current = {
    enrollment_id: 11,
    billing_lineage_id: 10,
    center_timezone: "Africa/Casablanca",
    voidable_payment_id: null,
    summary: { billing_anchor_date: "2027-01-31", months_paid: 0, coverage_until: "2027-01-31", status: "upcoming" },
    payments: [],
  };
  const payment = {
    id: 51,
    coverage_from: "2027-01-31",
    coverage_until: "2027-02-28",
    voided_at: null,
  };
  const recorded = applyBillingMutation(current, {
    summary: { ...current.summary, months_paid: 1, coverage_until: "2027-02-28", status: "upcoming" },
    payment,
    voidable_payment_id: 51,
  });

  assert.equal(recorded.summary.months_paid, 1);
  assert.equal(recorded.voidable_payment_id, 51);
  assert.equal(recorded.payments[0].id, 51);
  assert.deepEqual(calculateCoveragePeriod(recorded.summary.billing_anchor_date, recorded.summary.months_paid, 1), {
    from: "2027-02-28",
    until: "2027-03-31",
  });

  const voided = applyBillingMutation(recorded, {
    summary: { ...recorded.summary, months_paid: 0, coverage_until: "2027-01-31" },
    payment: { ...payment, voided_at: "2027-01-20T12:00:00Z", void_reason: "Duplicate" },
    voidable_payment_id: null,
  });
  assert.equal(voided.payments[0].voided_at, "2027-01-20T12:00:00Z");
  assert.equal(voided.voidable_payment_id, null);
});

test("billing history gives a cancelled Cohort source and active target one owner while preserving independent Courses", () => {
  const owners = chooseBillingHistoryOwners([
    { id: 10, billing_lineage_id: 10, status: "cancelled", start_at: "2026-01-01T00:00:00Z" },
    { id: 11, billing_lineage_id: 10, status: "active", start_at: "2026-02-01T00:00:00Z" },
    { id: 12, billing_lineage_id: 12, status: "active", start_at: "2026-02-01T00:00:00Z" },
  ]);

  assert.deepEqual([...owners.entries()], [[12, 12], [10, 11]]);
  assert.equal(owners.get(10), 11);
  assert.equal(owners.get(12), 12);
  assert.equal(owners.size, 2);
});

test("local billing dates are resolved in the supplied Center timezone", () => {
  assert.equal(localDateInTimezone("Africa/Casablanca", new Date("2026-12-18T23:30:00.000Z")), "2026-12-18");
  assert.throws(() => localDateInTimezone("Not/A_Zone", new Date("2026-12-18T23:30:00.000Z")), RangeError);
});
