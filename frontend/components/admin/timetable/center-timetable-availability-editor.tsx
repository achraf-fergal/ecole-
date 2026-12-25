"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  CenterTimetableAvailabilityError,
  getCenterTimetableAvailability,
  saveCenterTimetableAvailability,
  type AvailabilityConflict,
  type AvailabilityPeriod,
  type WeeklyAvailability,
} from "@/lib/admin-timetable-availability";

type Locale = "en" | "fr" | "ar";

const DAY_KEYS = ["1", "2", "3", "4", "5", "6", "7"] as const;

const labels: Record<Locale, {
  title: string;
  description: string;
  loading: string;
  save: string;
  saving: string;
  addPeriod: string;
  remove: string;
  closed: string;
  empty: string;
  unconfigured: string;
  notConfigured: string;
  start: string;
  end: string;
  timezone: string;
  editHours: string;
  hideHours: string;
  success: string;
  reload: string;
  invalidRange: string;
  overlap: string;
  maxPeriods: string;
  conflictsTitle: string;
  outsideHours: string;
  days: string[];
}> = {
  en: {
    title: "Center opening hours",
    description: "Set the weekly windows when the physical center is open. In-person lessons must fit entirely inside one window. Online lessons are not restricted by building hours.",
    loading: "Loading opening hours…",
    save: "Save opening hours",
    saving: "Saving…",
    addPeriod: "Add period",
    remove: "Remove",
    closed: "Closed",
    empty: "No opening periods. This day is closed.",
    unconfigured: "Not configured yet",
    notConfigured: "Opening hours have not been configured yet. Existing in-person schedules are unrestricted until you save the first weekly timetable.",
    start: "From",
    end: "To",
    timezone: "Center timezone",
    editHours: "Edit opening hours",
    hideHours: "Hide opening hours",
    success: "Opening hours saved.",
    reload: "Reload latest version",
    invalidRange: "Each period must end after it starts.",
    overlap: "Opening periods on the same day cannot overlap.",
    maxPeriods: "A day can contain up to 8 opening periods.",
    conflictsTitle: "These published lessons would fall outside the new opening hours:",
    outsideHours: "outside the new opening hours",
    days: ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"],
  },
  fr: {
    title: "Heures d’ouverture du centre",
    description: "Définissez les plages horaires hebdomadaires pendant lesquelles le centre est ouvert. Chaque cours en présentiel doit être entièrement compris dans une plage. Les cours en ligne ne dépendent pas des heures du bâtiment.",
    loading: "Chargement des heures d’ouverture…",
    save: "Enregistrer les heures",
    saving: "Enregistrement…",
    addPeriod: "Ajouter une plage",
    remove: "Supprimer",
    closed: "Fermé",
    empty: "Aucune plage horaire. Ce jour est fermé.",
    unconfigured: "Non configuré",
    notConfigured: "Les heures d’ouverture ne sont pas encore configurées. Les cours en présentiel existants restent sans restriction jusqu’au premier enregistrement.",
    start: "De",
    end: "À",
    timezone: "Fuseau horaire du centre",
    editHours: "Modifier les horaires",
    hideHours: "Masquer les horaires",
    success: "Les heures d’ouverture ont été enregistrées.",
    reload: "Recharger la dernière version",
    invalidRange: "La fin de chaque plage doit être postérieure au début.",
    overlap: "Les plages d’un même jour ne peuvent pas se chevaucher.",
    maxPeriods: "Un jour peut contenir jusqu’à 8 plages horaires.",
    conflictsTitle: "Ces cours publiés seraient en dehors des nouvelles heures d’ouverture :",
    outsideHours: "en dehors des nouvelles heures d’ouverture",
    days: ["Lundi", "Mardi", "Mercredi", "Jeudi", "Vendredi", "Samedi", "Dimanche"],
  },
  ar: {
    title: "ساعات عمل المركز",
    description: "حدد الفترات الأسبوعية التي يكون فيها المركز مفتوحاً. يجب أن تقع الحصة الحضورية بالكامل داخل إحدى هذه الفترات. أما الحصص عن بُعد فلا تتقيد بساعات فتح المبنى.",
    loading: "جار تحميل ساعات العمل…",
    save: "حفظ ساعات العمل",
    saving: "جار الحفظ…",
    addPeriod: "إضافة فترة",
    remove: "حذف",
    closed: "مغلق",
    empty: "لا توجد فترات عمل. هذا اليوم مغلق.",
    unconfigured: "لم يتم الإعداد بعد",
    notConfigured: "لم يتم ضبط ساعات العمل بعد. تبقى الحصص الحضورية الحالية دون قيود إلى أن تحفظ الجدول الأسبوعي لأول مرة.",
    start: "من",
    end: "إلى",
    timezone: "المنطقة الزمنية للمركز",
    editHours: "تعديل ساعات العمل",
    hideHours: "إخفاء ساعات العمل",
    success: "تم حفظ ساعات العمل.",
    reload: "إعادة تحميل آخر نسخة",
    invalidRange: "يجب أن يكون وقت نهاية كل فترة بعد وقت بدايتها.",
    overlap: "لا يمكن أن تتداخل فترات العمل في اليوم نفسه.",
    maxPeriods: "يمكن إضافة 8 فترات عمل كحد أقصى في اليوم.",
    conflictsTitle: "هذه الحصص المنشورة ستصبح خارج ساعات العمل الجديدة:",
    outsideHours: "خارج ساعات العمل الجديدة",
    days: ["الاثنين", "الثلاثاء", "الأربعاء", "الخميس", "الجمعة", "السبت", "الأحد"],
  },
};

function emptyWeek(): WeeklyAvailability {
  return Object.fromEntries(DAY_KEYS.map((day) => [day, []])) as WeeklyAvailability;
}

function normalizeWeek(days: WeeklyAvailability | undefined): WeeklyAvailability {
  const normalized = emptyWeek();
  for (const day of DAY_KEYS) {
    const periods = Array.isArray(days?.[day]) ? days[day] : [];
    normalized[day] = periods.map((period) => ({
      start: period.start.slice(0, 5),
      end: period.end.slice(0, 5),
    }));
  }
  return normalized;
}

function nextDefaultPeriod(periods: AvailabilityPeriod[]): AvailabilityPeriod {
  const candidates = [
    { start: "08:00", end: "12:00" },
    { start: "14:00", end: "18:00" },
    { start: "20:00", end: "22:00" },
    { start: "06:00", end: "07:00" },
  ];

  return candidates.find((candidate) =>
    periods.every((period) =>
      candidate.start >= period.end || period.start >= candidate.end
    )
  ) ?? { start: "09:00", end: "10:00" };
}

function validateWeek(days: WeeklyAvailability, text: typeof labels.en): string | null {
  for (const day of DAY_KEYS) {
    const periods = [...(days[day] ?? [])].sort((a, b) => a.start.localeCompare(b.start));
    if (periods.length > 8) return text.maxPeriods;

    let previousEnd: string | null = null;
    for (const period of periods) {
      if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(period.start)
        || !/^([01]\d|2[0-3]):[0-5]\d$/.test(period.end)
        || period.end <= period.start) {
        return text.invalidRange;
      }
      if (previousEnd !== null && period.start < previousEnd) {
        return text.overlap;
      }
      previousEnd = period.end;
    }
  }
  return null;
}

export default function CenterTimetableAvailabilityEditor({
  centerSlug,
  locale,
}: {
  centerSlug: string;
  locale: Locale;
}) {
  const [days, setDays] = useState<WeeklyAvailability>(() => emptyWeek());
  const [revision, setRevision] = useState(0);
  const [timezone, setTimezone] = useState("Africa/Casablanca");
  const [configured, setConfigured] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [conflicts, setConflicts] = useState<AvailabilityConflict[]>([]);
  const [currentRevision, setCurrentRevision] = useState<number | null>(null);
  const [expanded, setExpanded] = useState(false);

  const text = labels[locale];

  const reload = useCallback(async () => {
    if (!centerSlug) return;
    setLoading(true);
    setError("");
    setNotice("");
    setConflicts([]);
    setCurrentRevision(null);

    try {
      const result = await getCenterTimetableAvailability(centerSlug);
      setDays(normalizeWeek(result.days));
      setRevision(result.revision);
      setTimezone(result.timezone);
      setConfigured(result.configured);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Unable to load center hours.");
    } finally {
      setLoading(false);
    }
  }, [centerSlug]);

  useEffect(() => {
    let active = true;

    getCenterTimetableAvailability(centerSlug)
      .then((result) => {
        if (!active) return;
        setDays(normalizeWeek(result.days));
        setRevision(result.revision);
        setTimezone(result.timezone);
        setConfigured(result.configured);
      })
      .catch((cause: unknown) => {
        if (!active) return;
        setError(cause instanceof Error ? cause.message : "Unable to load center hours.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [centerSlug]);

  const activePeriodCount = useMemo(
    () => DAY_KEYS.reduce((count, day) => count + (days[day]?.length ?? 0), 0),
    [days],
  );

  function updatePeriod(day: string, index: number, field: keyof AvailabilityPeriod, value: string) {
    setDays((current) => ({
      ...current,
      [day]: current[day].map((period, periodIndex) =>
        periodIndex === index ? { ...period, [field]: value } : period
      ),
    }));
    setError("");
    setConflicts([]);
    setNotice("");
  }

  function addPeriod(day: string) {
    setDays((current) => {
      const periods = current[day] ?? [];
      if (periods.length >= 8) return current;
      return {
        ...current,
        [day]: [...periods, nextDefaultPeriod(periods)].sort((a, b) => a.start.localeCompare(b.start)),
      };
    });
    setError("");
    setConflicts([]);
    setNotice("");
  }

  function removePeriod(day: string, index: number) {
    setDays((current) => ({
      ...current,
      [day]: current[day].filter((_, periodIndex) => periodIndex !== index),
    }));
    setError("");
    setConflicts([]);
    setNotice("");
  }

  async function save() {
    const validationError = validateWeek(days, text);
    if (validationError) {
      setError(validationError);
      setConflicts([]);
      setNotice("");
      return;
    }

    setSaving(true);
    setError("");
    setNotice("");
    setConflicts([]);
    setCurrentRevision(null);

    const sortedDays = emptyWeek();
    for (const day of DAY_KEYS) {
      sortedDays[day] = [...(days[day] ?? [])].sort((a, b) => a.start.localeCompare(b.start));
    }

    try {
      const result = await saveCenterTimetableAvailability(centerSlug, {
        version: 1,
        revision,
        days: sortedDays,
      });
      setDays(normalizeWeek(result.days));
      setRevision(result.revision);
      setConfigured(result.configured);
      setTimezone(result.timezone);
      setNotice(text.success);
    } catch (cause) {
      if (cause instanceof CenterTimetableAvailabilityError) {
        setError(cause.message);
        setConflicts(cause.conflicts);
        setCurrentRevision(cause.currentRevision ?? null);
      } else {
        setError(cause instanceof Error ? cause.message : "Unable to save center hours.");
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <section
      dir={locale === "ar" ? "rtl" : "ltr"}
      className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"
      aria-labelledby="center-opening-hours-title"
    >
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div className="max-w-3xl">
          <p className="text-xs font-extrabold uppercase tracking-wider text-teal-700">
            {text.timezone}: {timezone}
          </p>
          <h2 id="center-opening-hours-title" className="mt-1 text-xl font-black text-[#092443]">
            {text.title}
          </h2>
          <p className="mt-2 text-sm leading-6 text-slate-600">{text.description}</p>
          {!configured && !loading && (
            <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
              {text.notConfigured}
            </p>
          )}
        </div>
        <div className="flex items-center gap-2 text-xs text-slate-500">
          <span dir="ltr" className="tabular-nums">{activePeriodCount} {locale === "ar" ? "فترة" : locale === "fr" ? "plages" : "periods"}</span>
          <span aria-hidden="true">·</span>
          <span dir="ltr" className="tabular-nums">{locale === "ar" ? "كل الأوقات" : locale === "fr" ? "Format 24 h" : "24-hour time"}</span>
        </div>
        <button
          type="button"
          aria-expanded={expanded}
          aria-controls="center-opening-hours-settings"
          onClick={() => setExpanded((value) => !value)}
          className="inline-flex min-h-10 items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 text-xs font-bold text-[#092443] hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
        >
          <span aria-hidden="true">{expanded ? "−" : "+"}</span>
          {expanded ? text.hideHours : text.editHours}
        </button>
      </header>

      <div id="center-opening-hours-settings" hidden={!expanded} className="space-y-4">
      {loading ? (
        <p role="status" className="rounded-xl bg-slate-50 p-5 text-sm text-slate-500">{text.loading}</p>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-7">
          {DAY_KEYS.map((day, index) => {
            const periods = days[day] ?? [];
            return (
              <section key={day} className="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <header className="mb-3 flex items-center justify-between gap-2">
                  <h3 className="text-sm font-extrabold text-[#092443]">{text.days[index]}</h3>
                  <span className="text-[10px] font-semibold text-slate-500">
                    {periods.length === 0 ? (configured ? text.closed : text.unconfigured) : `${periods.length}`}
                  </span>
                </header>

                <div className="space-y-2">
                  {periods.map((period, periodIndex) => (
                    <article key={periodIndex} className="rounded-lg border border-emerald-200 bg-emerald-50 p-2">
                      <label className="grid gap-1 text-[10px] font-bold text-slate-600">
                        <span>{text.start}</span>
                        <input
                          type="time"
                          step={900}
                          dir="ltr"
                          value={period.start}
                          onChange={(event) => updatePeriod(day, periodIndex, "start", event.target.value)}
                          className="min-h-9 w-full rounded-md border border-emerald-200 bg-white px-2 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                          aria-label={`${text.days[index]} ${text.start} ${periodIndex + 1}`}
                        />
                      </label>
                      <label className="mt-2 grid gap-1 text-[10px] font-bold text-slate-600">
                        <span>{text.end}</span>
                        <input
                          type="time"
                          step={900}
                          dir="ltr"
                          value={period.end}
                          onChange={(event) => updatePeriod(day, periodIndex, "end", event.target.value)}
                          className="min-h-9 w-full rounded-md border border-emerald-200 bg-white px-2 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                          aria-label={`${text.days[index]} ${text.end} ${periodIndex + 1}`}
                        />
                      </label>
                      <button
                        type="button"
                        onClick={() => removePeriod(day, periodIndex)}
                        className="mt-2 min-h-8 w-full rounded-md px-2 text-[11px] font-bold text-rose-700 hover:bg-rose-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                      >
                        {text.remove}
                      </button>
                    </article>
                  ))}

                  {periods.length === 0 && (
                    <p className="rounded-lg border border-dashed border-slate-300 bg-white p-3 text-xs leading-5 text-slate-500">
                      {configured ? text.empty : text.unconfigured}
                    </p>
                  )}
                </div>

                <button
                  type="button"
                  disabled={periods.length >= 8}
                  onClick={() => addPeriod(day)}
                  className="mt-3 min-h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-xs font-bold text-[#092443] hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                >
                  + {text.addPeriod}
                </button>
              </section>
            );
          })}
        </div>
      )}

      {error && (
        <div role="alert" className="space-y-2 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">
          <p className="font-semibold">{error}</p>
          {conflicts.length > 0 && (
            <>
              <p className="font-bold">{text.conflictsTitle}</p>
              <ul className="space-y-2">
                {conflicts.map((conflict) => (
                  <li key={conflict.schedule_slot_id} className="rounded-lg border border-rose-200 bg-white p-3">
                    <p className="font-bold">{conflict.cohort_name}</p>
                    <p className="mt-1 text-xs text-rose-800">
                      {text.days[conflict.day_of_week - 1] ?? conflict.day_of_week} ·{" "}
                      <span dir="ltr" className="tabular-nums">{conflict.start_time}–{conflict.end_time}</span>
                      {" · "}{text.outsideHours}
                    </p>
                    <p className="mt-1 text-[11px] text-slate-500">
                      {locale === "ar" ? "رقم الحصة" : locale === "fr" ? "Séance" : "Lesson"} #{conflict.schedule_slot_id}
                    </p>
                  </li>
                ))}
              </ul>
            </>
          )}
          {currentRevision !== null && (
            <button
              type="button"
              onClick={() => void reload()}
              className="min-h-9 rounded-lg border border-rose-300 bg-white px-3 text-xs font-bold text-rose-900 hover:bg-rose-100"
            >
              {text.reload}
            </button>
          )}
        </div>
      )}

      {notice && (
        <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm font-semibold text-emerald-900">
          {notice}
        </p>
      )}

      <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
        <p className="text-xs text-slate-500">
          {locale === "ar" ? "لن يتم حفظ التغييرات إذا أخرجت حصة منشورة من ساعات العمل." : locale === "fr" ? "Les modifications sont refusées si elles excluent un cours publié." : "Changes are rejected if they exclude a published lesson."}
        </p>
        <button
          type="button"
          onClick={() => void save()}
          disabled={loading || saving}
          className="min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white transition hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
        >
          {saving ? text.saving : text.save}
        </button>
      </footer>
      </div>
    </section>
  );
}
