export function calculateMonthlyPaymentAmount(monthlyFeeAmount, monthsCovered) {
  const value = String(monthlyFeeAmount ?? "").trim();
  const months = Number(monthsCovered);
  const match = /^(0|[1-9]\d{0,9})(?:\.(\d{1,2}))?$/.exec(value);
  if (!match || !Number.isInteger(months) || months < 1 || months > 1200) return null;

  const cents = Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0"));
  const totalCents = cents * months;
  if (!Number.isSafeInteger(totalCents) || totalCents <= 0 || totalCents > 999999999999) return null;

  return `${Math.floor(totalCents / 100)}.${String(totalCents % 100).padStart(2, "0")}`;
}

export function chooseBillingHistoryOwners(enrollments) {
  const sorted = [...(enrollments ?? [])].sort((left, right) => {
    const activeDifference = Number(right.status === "active") - Number(left.status === "active");
    if (activeDifference !== 0) return activeDifference;
    return String(right.start_at ?? "").localeCompare(String(left.start_at ?? "")) || right.id - left.id;
  });
  const owners = new Map();

  for (const enrollment of sorted) {
    const lineageId = enrollment.billing_lineage_id ?? enrollment.id;
    if (!owners.has(lineageId)) owners.set(lineageId, enrollment.id);
  }

  return owners;
}

export function localDateInTimezone(timezone, instant = new Date()) {
  const parts = new Intl.DateTimeFormat("en", {
    timeZone: timezone,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(instant);
  const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
  return `${values.year}-${values.month}-${values.day}`;
}

export function calculateCoveragePeriod(anchorDate, monthsPaid, monthsCovered) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(String(anchorDate ?? ""))) return null;
  const paid = Number(monthsPaid);
  const covered = Number(monthsCovered);
  if (!Number.isInteger(paid) || paid < 0 || !Number.isInteger(covered) || covered < 1 || covered > 1200) return null;

  const addMonthsNoOverflow = (dateText, months) => {
    const [year, month, day] = dateText.split("-").map(Number);
    const monthIndex = year * 12 + month - 1 + months;
    const targetYear = Math.floor(monthIndex / 12);
    const targetMonth = monthIndex % 12;
    const finalDay = new Date(Date.UTC(targetYear, targetMonth + 1, 0)).getUTCDate();
    const targetDay = Math.min(day, finalDay);
    return `${targetYear}-${String(targetMonth + 1).padStart(2, "0")}-${String(targetDay).padStart(2, "0")}`;
  };

  return {
    from: addMonthsNoOverflow(anchorDate, paid),
    until: addMonthsNoOverflow(anchorDate, paid + covered),
  };
}

export function applyBillingMutation(current, mutation) {
  if (!current) return current;

  let payments = current.payments;
  if (mutation?.payment) {
    const nextPayments = [...current.payments];
    const index = nextPayments.findIndex((payment) => payment.id === mutation.payment.id);
    if (index >= 0) nextPayments[index] = mutation.payment;
    else nextPayments.push(mutation.payment);
    payments = nextPayments.sort((left, right) => left.coverage_from.localeCompare(right.coverage_from) || left.id - right.id);
  }
  if (mutation?.voided_payment) {
    const nextPayments = [...payments];
    const index = nextPayments.findIndex((payment) => payment.id === mutation.voided_payment.id);
    if (index >= 0) nextPayments[index] = mutation.voided_payment;
    else nextPayments.push(mutation.voided_payment);
    payments = nextPayments;
  }

  const latestNonVoided = [...payments]
    .filter((payment) => payment.voided_at === null)
    .sort((left, right) => right.coverage_until.localeCompare(left.coverage_until) || right.id - left.id)[0];
  const voidablePaymentId = Object.hasOwn(mutation ?? {}, "voidable_payment_id")
    ? mutation.voidable_payment_id
    : latestNonVoided?.id ?? null;

  return {
    ...current,
    summary: mutation?.summary ?? current.summary,
    payments,
    voidable_payment_id: voidablePaymentId,
  };
}
