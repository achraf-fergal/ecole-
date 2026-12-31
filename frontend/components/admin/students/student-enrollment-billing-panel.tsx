"use client";

import { useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import {
  apiActivateEnrollmentBilling,
  apiCorrectEnrollmentPayment,
  apiGetEnrollmentBilling,
  apiRecordEnrollmentPayment,
  apiVoidEnrollmentPayment,
  type EnrollmentBillingResponse,
  type EnrollmentPaymentRecord,
  type StudentEnrollmentRecord,
} from "@/lib/admin-students";
import {
  applyBillingMutation,
  calculateMonthlyPaymentAmount,
  calculateCoveragePeriod,
  localDateInTimezone,
} from "./student-billing-helpers.mjs";

type UiLocale = "en" | "fr" | "ar";

const COPY: Record<UiLocale, Record<string, string>> = {
  en: {},
  fr: {
    Payments: "Paiements", "Not Configured": "Non configuré", Upcoming: "À venir", Due: "À payer", Covered: "Couvert", Overdue: "En retard",
    "Monthly fee": "Frais mensuels", "Billing activated": "Activation de la facturation", "Billing anchor": "Date d'ancrage",
    "Months paid": "Mois payés", "Total paid": "Total payé", "Coverage boundary (exclusive)": "Fin de couverture (exclusive)",
    "Activate monthly billing": "Activer la facturation mensuelle", "Record payment": "Enregistrer un paiement", "Payment history": "Historique des paiements",
    "Add payment": "Ajouter un paiement", "Months covered": "Mois couverts", "Payment method": "Mode de paiement",
    "Reference (optional)": "Référence (facultatif)", "Note (optional)": "Note (facultatif)", "Monthly amount": "Montant mensuel",
    "Total payment": "Montant total", "Coverage starts": "Début de couverture", "Coverage boundary": "Fin de couverture",
    "Recorded by": "Enregistré par", "Voided": "Annulé", Recorded: "Enregistré", "Void reason": "Motif d'annulation", "Confirm void": "Confirmer l'annulation",
    "Payment date": "Date du paiement", Period: "Période couverte", "Months covered label": "Mois couverts",
    "Void latest payment": "Annuler le dernier paiement", Cancel: "Annuler", Close: "Fermer", "No payments recorded.": "Aucun paiement enregistré.",
    Cash: "Espèces", "Bank transfer": "Virement bancaire", Cheque: "Chèque", Card: "Carte", Other: "Autre",
    "Coverage is exclusive at the displayed boundary date.": "La couverture s'arrête au début de la date limite affichée.",
    exclusive: "exclusif",
    "Void this payment? Its history will remain visible and the payment cannot be edited.": "Annuler ce paiement ? Il restera dans l'historique et ne pourra pas être modifié.",
    "Payment preview": "Aperçu du paiement", "Recording…": "Enregistrement…",
    "Activate billing": "Activer la facturation", "Billing anchor date": "Date d'ancrage de facturation",
    "Activation uses the monthly fee configured for this course. Choose only the billing anchor; no past payments or debt will be created.": "L'activation utilise les frais mensuels configurés pour ce cours. Choisissez uniquement la date d'ancrage ; aucun paiement passé ni aucune dette ne seront créés.",
    "Enable monthly billing and set a monthly fee in course settings before activating billing.": "Activez la facturation mensuelle et définissez les frais du cours dans ses paramètres avant l'activation.",
    "The change was saved, but payment history could not be refreshed. The saved result is shown; retry opening this panel to refresh.": "La modification a été enregistrée, mais l'historique n'a pas pu être actualisé. Le résultat enregistré reste affiché ; rouvrez ce panneau pour actualiser.",
    "Retry refresh": "Réessayer l'actualisation",
  },
  ar: {
    Payments: "المدفوعات", "Not Configured": "غير مهيأ", Upcoming: "قادم", Due: "مستحق", Covered: "مغطى", Overdue: "متأخر",
    "Monthly fee": "الرسوم الشهرية", "Billing activated": "تاريخ تفعيل الفوترة", "Billing anchor": "تاريخ الارتكاز",
    "Months paid": "الأشهر المدفوعة", "Total paid": "إجمالي المدفوع", "Coverage boundary (exclusive)": "حد التغطية (غير شامل)",
    "Activate monthly billing": "تفعيل الفوترة الشهرية", "Record payment": "تسجيل دفعة", "Payment history": "سجل المدفوعات",
    "Add payment": "إضافة دفعة", "Months covered": "الأشهر المغطاة", "Payment method": "طريقة الدفع",
    "Reference (optional)": "المرجع (اختياري)", "Note (optional)": "ملاحظة (اختيارية)", "Monthly amount": "المبلغ الشهري",
    "Total payment": "إجمالي الدفعة", "Coverage starts": "بداية التغطية", "Coverage boundary": "حد التغطية",
    "Recorded by": "سجلها", "Voided": "ملغاة", Recorded: "مسجلة", "Void reason": "سبب الإلغاء", "Confirm void": "تأكيد الإلغاء",
    "Payment date": "تاريخ الدفع", Period: "الفترة المغطاة", "Months covered label": "الأشهر المغطاة",
    "Void latest payment": "إلغاء أحدث دفعة", Cancel: "إلغاء", Close: "إغلاق", "No payments recorded.": "لا توجد مدفوعات مسجلة.",
    Cash: "نقدًا", "Bank transfer": "تحويل بنكي", Cheque: "شيك", Card: "بطاقة", Other: "أخرى",
    "Coverage is exclusive at the displayed boundary date.": "تنتهي التغطية عند بداية التاريخ الموضح.",
    exclusive: "غير شامل",
    "Void this payment? Its history will remain visible and the payment cannot be edited.": "هل تريد إلغاء هذه الدفعة؟ ستبقى ظاهرة في السجل ولا يمكن تعديلها.",
    "Payment preview": "معاينة الدفعة", "Recording…": "جارٍ التسجيل…",
    "Activate billing": "تفعيل الفوترة", "Billing anchor date": "تاريخ ارتكاز الفوترة",
    "Activation uses the monthly fee configured for this course. Choose only the billing anchor; no past payments or debt will be created.": "يستخدم التفعيل الرسوم الشهرية المحددة لهذه الدورة. اختر تاريخ الارتكاز فقط؛ لن تُنشأ مدفوعات سابقة أو ديون.",
    "Enable monthly billing and set a monthly fee in course settings before activating billing.": "فعّل الفوترة الشهرية وحدد مبلغًا شهريًا في إعدادات الدورة قبل تفعيل الفوترة.",
    "The change was saved, but payment history could not be refreshed. The saved result is shown; retry opening this panel to refresh.": "تم حفظ التغيير، لكن تعذر تحديث سجل المدفوعات. تظهر النتيجة المحفوظة؛ أعد فتح اللوحة للتحديث.",
    "Retry refresh": "إعادة محاولة التحديث",
  },
};

function localize(text: string, locale: UiLocale): string {
  return COPY[locale][text] ?? text;
}

const STATUS_PRESENTATION = {
  not_configured: { label: "Not Configured", className: "border-slate-200 bg-slate-100 text-slate-700" },
  upcoming: { label: "Upcoming", className: "border-sky-200 bg-sky-50 text-sky-800" },
  due: { label: "Due", className: "border-amber-200 bg-amber-50 text-amber-800" },
  covered: { label: "Covered", className: "border-emerald-200 bg-emerald-50 text-emerald-800" },
  overdue: { label: "Overdue", className: "border-rose-200 bg-rose-50 text-rose-800" },
} as const;

function formatCenterDateTime(value: string | null, timezone: string, locale: UiLocale): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.valueOf())) return value;

  try {
    return new Intl.DateTimeFormat(locale === "fr" ? "fr-FR" : locale === "ar" ? "ar" : undefined, {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone: timezone,
    }).format(date);
  } catch {
    return value;
  }
}

export default function StudentEnrollmentBillingPanel({
  centerSlug,
  centerTimezone,
  enrollment,
  onBillingChange,
  locale = "en",
}: {
  centerSlug: string;
  centerTimezone: string;
  enrollment: Pick<StudentEnrollmentRecord, "id" | "start_at" | "course" | "cohort">;
  onBillingChange?: () => void;
  locale?: UiLocale;
}) {
  const [isOpen, setIsOpen] = useState(false);
  const [billing, setBilling] = useState<EnrollmentBillingResponse | null>(null);
  const [isLoading, setIsLoading] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState("");
  const [refreshWarning, setRefreshWarning] = useState("");
  const [monthsCovered, setMonthsCovered] = useState("1");
  const [paymentMethod, setPaymentMethod] = useState("cash");
  const [reference, setReference] = useState("");
  const [note, setNote] = useState("");
  const [activationAnchor, setActivationAnchor] = useState(() => centerTimezone
    ? localDateInTimezone(centerTimezone, enrollment.start_at ? new Date(enrollment.start_at) : new Date())
    : "");
  const [voidingPaymentId, setVoidingPaymentId] = useState<number | null>(null);
  const [voidReason, setVoidReason] = useState("");
  const [editingPayment, setEditingPayment] = useState<EnrollmentPaymentRecord | null>(null);
  const [correctionReason, setCorrectionReason] = useState("");
  const [paymentDialogOpen, setPaymentDialogOpen] = useState(false);
  const idempotencyKey = useRef<string | null>(null);

  const amount = useMemo(
    () => calculateMonthlyPaymentAmount(billing?.summary.monthly_fee_amount, monthsCovered),
    [billing?.summary.monthly_fee_amount, monthsCovered]
  );
  const coveragePreview = billing?.summary.billing_anchor_date
    ? calculateCoveragePeriod(
      billing.summary.billing_anchor_date,
      billing.summary.months_paid - (editingPayment?.months_covered ?? 0),
      Number(monthsCovered)
    )
    : null;
  const t = (text: string) => localize(text, locale);

  async function loadBilling(force = false): Promise<void> {
    if (isLoading || (!force && billing)) return;
    setIsLoading(true);
    setError("");
    try {
      setBilling(await apiGetEnrollmentBilling(centerSlug, enrollment.id));
      setRefreshWarning("");
    } catch (reason: unknown) {
      if (force) {
        setRefreshWarning(t("The change was saved, but payment history could not be refreshed. The saved result is shown; retry opening this panel to refresh."));
      } else {
        setError(reason instanceof Error ? reason.message : "Failed to load billing history.");
      }
    } finally {
      setIsLoading(false);
    }
  }

  async function refreshAfterMutation(): Promise<void> {
    try {
      setBilling(await apiGetEnrollmentBilling(centerSlug, enrollment.id));
      setRefreshWarning("");
    } catch {
      setRefreshWarning(t("The change was saved, but payment history could not be refreshed. The saved result is shown; retry opening this panel to refresh."));
    }
  }

  async function toggleOpen(): Promise<void> {
    const willOpen = !isOpen;
    setIsOpen(willOpen);
    if (willOpen && (!billing || refreshWarning)) await loadBilling(Boolean(billing));
  }

  async function submitActivation(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    if (isSaving || !activationAnchor) return;
    setIsSaving(true);
    setError("");
    try {
      const mutation = await apiActivateEnrollmentBilling(centerSlug, enrollment.id, {
        billing_anchor_date: activationAnchor,
      });
      setBilling((current) => applyBillingMutation(current, mutation));
      onBillingChange?.();
      await refreshAfterMutation();
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : "Failed to activate monthly billing.");
    } finally {
      setIsSaving(false);
    }
  }

  async function submitPayment(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    if (isSaving || !billing?.summary.monthly_billing_enabled || !amount) return;
    if (!idempotencyKey.current) idempotencyKey.current = crypto.randomUUID();

    setIsSaving(true);
    setError("");
    try {
      const paymentInput = {
        months_covered: Number(monthsCovered),
        amount,
        payment_method: paymentMethod,
        reference: reference.trim() || null,
        note: note.trim() || null,
      };
      const mutation = editingPayment
        ? await apiCorrectEnrollmentPayment(centerSlug, enrollment.id, editingPayment.id, {
          ...paymentInput,
          paid_at: editingPayment.paid_at,
          idempotency_key: idempotencyKey.current,
          reason: correctionReason.trim(),
        })
        : await apiRecordEnrollmentPayment(centerSlug, enrollment.id, {
          ...paymentInput,
          idempotency_key: idempotencyKey.current,
        });
      setBilling((current) => applyBillingMutation(current, mutation));
      onBillingChange?.();
      idempotencyKey.current = null;
      setEditingPayment(null);
      setCorrectionReason("");
      setReference("");
      setNote("");
      setMonthsCovered("1");
      setPaymentDialogOpen(false);
      await refreshAfterMutation();
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : "Failed to record payment. Retry to safely resubmit.");
    } finally {
      setIsSaving(false);
    }
  }

  async function submitVoid(paymentId: number): Promise<void> {
    const reason = voidReason.trim();
    if (!reason || isSaving) return;
    if (!window.confirm("Delete this payment? It will be marked void and kept in the audit history.")) return;

    setIsSaving(true);
    setError("");
    try {
      const mutation = await apiVoidEnrollmentPayment(centerSlug, enrollment.id, paymentId, reason);
      setBilling((current) => applyBillingMutation(current, mutation));
      onBillingChange?.();
      setVoidingPaymentId(null);
      setVoidReason("");
      await refreshAfterMutation();
    } catch (failure: unknown) {
      setError(failure instanceof Error ? failure.message : "Failed to void payment.");
    } finally {
      setIsSaving(false);
    }
  }

  const summary = billing?.summary;
  const status = summary ? STATUS_PRESENTATION[summary.status] : null;
  const canActivate = enrollment.course?.monthly_billing_enabled === true
    && Boolean(enrollment.course.monthly_fee_amount)
    && enrollment.course.study_format !== "online"
    && enrollment.course.pricing_mode !== "free";

  function openPaymentDialog(payment: EnrollmentPaymentRecord | null = null): void {
    setEditingPayment(payment);
    setMonthsCovered(String(payment?.months_covered ?? 1));
    setPaymentMethod(payment?.payment_method ?? "cash");
    setReference(payment?.reference ?? "");
    setNote(payment?.note ?? "");
    setCorrectionReason("");
    idempotencyKey.current = null;
    setError("");
    setPaymentDialogOpen(true);
  }

  useEffect(() => {
    if (!paymentDialogOpen) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape" && !isSaving) setPaymentDialogOpen(false);
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [isSaving, paymentDialogOpen]);

  return (
    <div className="mt-4 rounded-xl border border-slate-200 bg-white">
      <button
        type="button"
        aria-expanded={isOpen}
        onClick={() => void toggleOpen()}
        className="flex min-h-11 w-full items-center justify-between gap-3 px-4 text-left text-xs font-extrabold text-[#102b4c]"
      >
        <span>{t("Payments")}</span>
        <span aria-hidden="true">{isOpen ? "−" : "+"}</span>
      </button>
      {isOpen && (
        <div dir={locale === "ar" ? "rtl" : undefined} className="space-y-4 border-t border-slate-100 p-4">
          {isLoading && <p className="text-xs text-slate-500">Loading payment history…</p>}
          {error && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800">{error}</p>}
          {refreshWarning && (
            <div role="status" className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
              <span>{refreshWarning}</span>
              <button type="button" onClick={() => void loadBilling(true)} disabled={isLoading} className="font-bold underline disabled:opacity-50">{t("Retry refresh")}</button>
            </div>
          )}
          {billing && (
            <>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <p className="text-xs font-bold text-slate-800">
                    {enrollment.course?.title ?? "Course"}{enrollment.cohort ? ` · ${enrollment.cohort.name}` : ""}
                  </p>
                  <p className="mt-1 text-[11px] text-slate-500">Dates and paid-at times use {billing.center_timezone}.</p>
                </div>
                {status && <span className={`rounded-full border px-2.5 py-1 text-[11px] font-bold ${status.className}`}>{t(status.label)}</span>}
              </div>

              <dl className="grid gap-3 rounded-lg bg-slate-50 p-3 text-xs sm:grid-cols-2 lg:grid-cols-3">
                <div><dt className="text-slate-500">{t("Monthly fee")}</dt><dd className="mt-1 font-bold text-slate-900">{summary?.monthly_fee_amount ? `${summary.monthly_fee_amount} ${summary.currency ?? ""}` : "—"}</dd></div>
                <div><dt className="text-slate-500">{t("Billing activated")}</dt><dd className="mt-1 font-semibold">{formatCenterDateTime(summary?.monthly_billing_activated_at ?? null, billing.center_timezone, locale)}</dd></div>
                <div><dt className="text-slate-500">{t("Billing anchor")}</dt><dd className="mt-1 font-semibold">{summary?.billing_anchor_date ?? "—"}</dd></div>
                <div><dt className="text-slate-500">{t("Months paid")}</dt><dd className="mt-1 font-semibold">{summary?.months_paid ?? 0}</dd></div>
                <div><dt className="text-slate-500">{t("Total paid")}</dt><dd className="mt-1 font-semibold">{summary?.total_amount_paid ?? "0.00"} {summary?.currency ?? ""}</dd></div>
                <div><dt className="text-slate-500">{t("Coverage boundary (exclusive)")}</dt><dd className="mt-1 font-semibold">{summary?.coverage_until ?? "—"}</dd></div>
              </dl>

              {summary?.status === "not_configured" && (
                <form onSubmit={(event) => void submitActivation(event)} className="space-y-3 rounded-lg border border-amber-200 bg-amber-50/70 p-4">
                  <div>
                    <h3 className="text-xs font-extrabold text-amber-950">{t("Activate monthly billing")}</h3>
                    <p className="mt-1 text-[11px] leading-5 text-amber-900">{t("Activation uses the monthly fee configured for this course. Choose only the billing anchor; no past payments or debt will be created.")}</p>
                  </div>
                  {!canActivate ? (
                    <p className="text-xs font-semibold text-rose-800">{t("Enable monthly billing and set a monthly fee in course settings before activating billing.")}</p>
                  ) : (
                    <div className="grid gap-3 sm:grid-cols-2">
                      <div className="text-[11px] font-bold text-slate-700">{t("Monthly fee")} ({enrollment.course?.currency ?? ""})<p className="mt-2 min-h-10 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-900">{enrollment.course?.monthly_fee_amount}</p></div>
                      <label className="text-[11px] font-bold text-slate-700">{t("Billing anchor date")}
                        <input required type="date" value={activationAnchor} onChange={(event) => setActivationAnchor(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-xs" />
                      </label>
                      <button disabled={isSaving} className="min-h-10 rounded-lg bg-amber-800 px-4 text-xs font-bold text-white disabled:opacity-50 sm:col-span-2">{isSaving ? t("Activating…") : t("Activate billing")}</button>
                    </div>
                  )}
                </form>
              )}

              {summary?.monthly_billing_enabled && (
                <button type="button" onClick={() => openPaymentDialog()} className="min-h-10 rounded-lg bg-teal-800 px-4 text-xs font-bold text-white hover:bg-teal-900">
                  {t("Add payment")}
                </button>
              )}

              <section aria-labelledby={`payment-history-${enrollment.id}`}>
                <h3 id={`payment-history-${enrollment.id}`} className="text-xs font-extrabold text-slate-900">{t("Payment history")}</h3>
                {billing.payments.length === 0 ? (
                  <p className="mt-2 rounded-lg border border-dashed border-slate-200 p-4 text-xs text-slate-500">{t("No payments recorded.")}</p>
                ) : (
                  <ol className="mt-2 space-y-2">
                    {billing.payments.map((payment) => {
                      const isVoided = payment.voided_at !== null;
                      return (
                        <li key={payment.id} className="relative border-s border-slate-200 pb-2 ps-4 last:pb-0">
                          <span className={`absolute -start-1 top-1 h-2 w-2 rounded-full ${isVoided ? "bg-rose-500" : "bg-teal-600"}`} />
                          <article className="space-y-1.5 rounded-lg border border-slate-200 bg-white p-3 text-xs">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                              <strong className="text-slate-900">{payment.amount} {payment.currency} · {payment.months_covered} {payment.months_covered === 1 ? "month" : "months"}</strong>
                              <span className={`rounded-full px-2 py-1 text-[10px] font-bold ${isVoided ? "bg-rose-50 text-rose-800" : "bg-emerald-50 text-emerald-800"}`}>{t(isVoided ? "Voided" : "Recorded")}</span>
                            </div>
                            <p className="text-slate-600">{t("Payment date")}: {formatCenterDateTime(payment.paid_at, billing.center_timezone, locale)} · {t("Months covered label")}: {payment.months_covered}</p>
                            <p className="text-slate-600">{t("Period")}: {payment.coverage_from} – {payment.coverage_until} ({t("exclusive")}) · {t(payment.payment_method === "bank_transfer" ? "Bank transfer" : payment.payment_method === "cash" ? "Cash" : payment.payment_method === "cheque" ? "Cheque" : payment.payment_method === "card" ? "Card" : "Other")}</p>
                            <p className="text-slate-500">{t("Recorded by")}: {payment.recorded_by_name ?? `#${payment.recorded_by_user_id}`}</p>
                            {payment.reference && <p className="text-slate-600">{t("Reference (optional)")}: {payment.reference}</p>}
                            {payment.note && <p className="text-slate-600">{t("Note (optional)")}: {payment.note}</p>}
                            {isVoided && <p className="text-rose-800">{formatCenterDateTime(payment.voided_at, billing.center_timezone, locale)} · {t("Void reason")}: {payment.void_reason}</p>}
                          {!isVoided && billing.voidable_payment_id === payment.id && (
                            voidingPaymentId === payment.id ? (
                              <div className="flex flex-wrap items-end gap-2">
                                <label className="min-w-48 flex-1 text-[11px] font-bold text-slate-700">{t("Void reason")}
                                  <input required maxLength={1000} value={voidReason} onChange={(event) => setVoidReason(event.target.value)} className="mt-1 min-h-9 w-full rounded-lg border border-slate-200 px-3 text-xs" />
                                </label>
                                <button type="button" disabled={isSaving || !voidReason.trim()} onClick={() => void submitVoid(payment.id)} className="min-h-9 rounded-lg bg-rose-700 px-3 text-[11px] font-bold text-white disabled:opacity-50">{t("Confirm void")}</button>
                                <button type="button" onClick={() => { setVoidingPaymentId(null); setVoidReason(""); }} className="min-h-9 rounded-lg border border-slate-200 px-3 text-[11px] font-bold">{t("Cancel")}</button>
                              </div>
                            ) : (
                              <div className="flex flex-wrap gap-2">
                                <button type="button" onClick={() => openPaymentDialog(payment)} className="rounded-lg border border-slate-300 px-3 py-1.5 text-[11px] font-bold text-slate-700 hover:bg-slate-50">Edit payment</button>
                                <button type="button" onClick={() => setVoidingPaymentId(payment.id)} className="rounded-lg border border-rose-200 px-3 py-1.5 text-[11px] font-bold text-rose-800 hover:bg-rose-50">Delete payment</button>
                              </div>
                            )
                          )}
                          </article>
                        </li>
                      );
                    })}
                  </ol>
                )}
                <p className="mt-2 text-[11px] text-slate-500">Payments remain in the audit history. Only the latest active payment can be edited or deleted so coverage stays continuous.</p>
              </section>
            </>
          )}
        </div>
      )}
      {paymentDialogOpen && summary?.monthly_billing_enabled && (
        <div className="fixed inset-0 z-[70] flex items-end justify-center bg-slate-950/45 p-0 backdrop-blur-[2px] sm:items-center sm:p-4" role="presentation">
          <section
            role="dialog"
            aria-modal="true"
            aria-labelledby={`record-payment-title-${enrollment.id}`}
            dir={locale === "ar" ? "rtl" : undefined}
            className="max-h-[92dvh] w-full max-w-xl overflow-y-auto rounded-t-2xl border border-slate-200 bg-white p-5 shadow-2xl sm:rounded-2xl sm:p-6"
          >
            <div className="flex items-start justify-between gap-4">
              <div>
                <h3 id={`record-payment-title-${enrollment.id}`} className="text-base font-black text-[#102b4c]">{editingPayment ? "Correct payment" : t("Record payment")}</h3>
                <p className="mt-1 text-xs text-slate-500">{enrollment.course?.title ?? "Course"}{enrollment.cohort ? ` · ${enrollment.cohort.name}` : ""}</p>
              </div>
              <button type="button" aria-label={t("Close")} onClick={() => setPaymentDialogOpen(false)} className="grid h-9 w-9 shrink-0 place-items-center rounded-lg border border-slate-200 text-lg text-slate-600 hover:bg-slate-50">×</button>
            </div>
            <form onSubmit={(event) => void submitPayment(event)} className="mt-5 space-y-4">
              {error && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800">{error}</p>}
              <div className="grid gap-3 sm:grid-cols-2">
                <label className="text-xs font-bold text-slate-700">{t("Months covered")}
                  <select value={monthsCovered} onChange={(event) => { idempotencyKey.current = null; setMonthsCovered(event.target.value); }} className="mt-1 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm">
                    {Array.from({ length: 12 }, (_, index) => index + 1).map((months) => <option key={months} value={months}>{months} {months === 1 ? "month" : "months"}</option>)}
                  </select>
                </label>
                <label className="text-xs font-bold text-slate-700">{t("Payment method")}
                  <select value={paymentMethod} onChange={(event) => { idempotencyKey.current = null; setPaymentMethod(event.target.value); }} className="mt-1 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm">
                    <option value="cash">{t("Cash")}</option><option value="bank_transfer">{t("Bank transfer")}</option><option value="cheque">{t("Cheque")}</option><option value="card">{t("Card")}</option><option value="other">{t("Other")}</option>
                  </select>
                </label>
                <label className="text-xs font-bold text-slate-700">{t("Reference (optional)")}
                  <input maxLength={255} value={reference} onChange={(event) => { idempotencyKey.current = null; setReference(event.target.value); }} className="mt-1 min-h-11 w-full rounded-lg border border-slate-200 px-3 text-sm" />
                </label>
                <label className="text-xs font-bold text-slate-700">{t("Note (optional)")}
                  <input maxLength={10000} value={note} onChange={(event) => { idempotencyKey.current = null; setNote(event.target.value); }} className="mt-1 min-h-11 w-full rounded-lg border border-slate-200 px-3 text-sm" />
                </label>
              </div>
              {editingPayment && (
                <label className="block text-xs font-bold text-slate-700">Correction reason
                  <input required maxLength={1000} value={correctionReason} onChange={(event) => { idempotencyKey.current = null; setCorrectionReason(event.target.value); }} className="mt-1 min-h-11 w-full rounded-lg border border-slate-200 px-3 text-sm" />
                  <span className="mt-1 block text-[11px] font-normal text-slate-500">The original payment will remain in history as voided, and the corrected payment will be recorded separately.</span>
                </label>
              )}
              <div aria-live="polite" className="rounded-xl border border-teal-200 bg-teal-50/70 p-4">
                <h4 className="text-xs font-extrabold text-slate-800">{t("Payment preview")}</h4>
                <dl className="mt-3 grid grid-cols-2 gap-3 text-xs">
                  <div><dt className="text-slate-500">{t("Monthly amount")}</dt><dd className="mt-1 font-bold">{summary.monthly_fee_amount ?? "—"} {summary.currency ?? ""}</dd></div>
                  <div><dt className="text-slate-500">{t("Total payment")}</dt><dd className="mt-1 font-black text-[#0e8988]">{amount ?? "—"} {summary.currency ?? ""}</dd></div>
                  <div><dt className="text-slate-500">{t("Coverage starts")}</dt><dd className="mt-1 font-bold">{coveragePreview?.from ?? "—"}</dd></div>
                  <div><dt className="text-slate-500">{t("Coverage boundary (exclusive)")}</dt><dd className="mt-1 font-bold">{coveragePreview?.until ?? "—"}</dd></div>
                </dl>
                <p className="mt-3 text-[11px] text-slate-600">{t("Coverage is exclusive at the displayed boundary date.")}</p>
              </div>
              <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" onClick={() => setPaymentDialogOpen(false)} className="min-h-11 rounded-lg border border-slate-200 px-4 text-xs font-bold text-slate-700">{t("Cancel")}</button>
                <button type="submit" disabled={isSaving || !amount || !coveragePreview || (editingPayment !== null && !correctionReason.trim())} className="min-h-11 rounded-lg bg-teal-800 px-4 text-xs font-bold text-white disabled:opacity-50">{isSaving ? t("Recording…") : editingPayment ? "Save correction" : t("Record payment")}</button>
              </div>
            </form>
          </section>
        </div>
      )}
    </div>
  );
}
