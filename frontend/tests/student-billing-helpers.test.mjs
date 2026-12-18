import test from "node:test";
import assert from "node:assert/strict";
import {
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

test("billing history chooses one active enrollment per transfer lineage and keeps independent enrollments", () => {
  const owners = chooseBillingHistoryOwners([
    { id: 10, billing_lineage_id: 10, status: "cancelled", start_at: "2026-01-01T00:00:00Z" },
    { id: 11, billing_lineage_id: 10, status: "active", start_at: "2026-02-01T00:00:00Z" },
    { id: 12, billing_lineage_id: 12, status: "active", start_at: "2026-02-01T00:00:00Z" },
  ]);

  assert.deepEqual([...owners.entries()], [[12, 12], [10, 11]]);
});

test("local billing dates are resolved in the supplied Center timezone", () => {
  assert.equal(localDateInTimezone("Africa/Casablanca", new Date("2026-12-18T23:30:00.000Z")), "2026-12-19");
  assert.throws(() => localDateInTimezone("Not/A_Zone", new Date("2026-12-18T23:30:00.000Z")), RangeError);
});
