"use client";

import { useState } from "react";
import type { TrainingAssignmentCourse } from "@/lib/admin";

type CohortScheduleSlot =
  TrainingAssignmentCourse["cohorts"][number]["schedules"][number];

const DAYS = [
  { value: 1, en: "Monday", fr: "Lundi", ar: "الاثنين" },
  { value: 2, en: "Tuesday", fr: "Mardi", ar: "الثلاثاء" },
  { value: 3, en: "Wednesday", fr: "Mercredi", ar: "الأربعاء" },
  { value: 4, en: "Thursday", fr: "Jeudi", ar: "الخميس" },
  { value: 5, en: "Friday", fr: "Vendredi", ar: "الجمعة" },
  { value: 6, en: "Saturday", fr: "Samedi", ar: "السبت" },
  { value: 7, en: "Sunday", fr: "Dimanche", ar: "الأحد" },
] as const;

type Locale = "en" | "fr" | "ar";

type Props = {
  entries: CohortScheduleSlot[];
  studyFormat: TrainingAssignmentCourse["study_format"];
  saving: boolean;
  locale: Locale;
  onChange: (entries: CohortScheduleSlot[]) => void;
  onSave: () => void;
};

const copy = {
  en: {
    title: "Weekly lesson plan",
    description: "Add lessons directly to a day. Each lesson has its own start, end, delivery mode and room.",
    empty: "No lessons on this day",
    add: "Add lesson",
    start: "Start",
    end: "End",
    delivery: "Delivery",
    room: "Room",
    inPerson: "In person",
    online: "Online",
    remove: "Remove",
    save: "Save weekly schedule",
    saving: "Saving…",
    overlap: "Lessons in the same group cannot overlap.",
    invalid: "Each lesson must end after it starts.",
  },
  fr: {
    title: "Planning hebdomadaire",
    description: "Ajoutez les cours directement dans chaque jour. Chaque cours possède son heure de début, de fin, son mode et sa salle.",
    empty: "Aucun cours ce jour",
    add: "Ajouter un cours",
    start: "Début",
    end: "Fin",
    delivery: "Mode",
    room: "Salle",
    inPerson: "Présentiel",
    online: "En ligne",
    remove: "Supprimer",
    save: "Enregistrer le planning",
    saving: "Enregistrement…",
    overlap: "Deux cours du même groupe ne peuvent pas se chevaucher.",
    invalid: "La fin du cours doit être postérieure au début.",
  },
  ar: {
    title: "جدول الحصص الأسبوعي",
    description: "أضف الحصص مباشرة داخل اليوم المطلوب. لكل حصة وقت بداية ونهاية وطريقة تدريس وقاعة خاصة بها.",
    empty: "لا توجد حصص في هذا اليوم",
    add: "إضافة حصة",
    start: "البداية",
    end: "النهاية",
    delivery: "طريقة التدريس",
    room: "القاعة",
    inPerson: "حضوري",
    online: "عن بُعد",
    remove: "حذف",
    save: "حفظ الجدول الأسبوعي",
    saving: "جار الحفظ…",
    overlap: "لا يمكن للمجموعة نفسها حضور حصتين متداخلتين.",
    invalid: "يجب أن تكون نهاية الحصة بعد بدايتها.",
  },
} satisfies Record<Locale, Record<string, string>>;

function nextLessonTime(entries: CohortScheduleSlot[], day: number): { start_time: string; end_time: string } {
  const periods = entries
    .filter((entry) => entry.day_of_week === day)
    .map((entry) => ({
      start: entry.start_time.slice(0, 5),
      end: entry.end_time.slice(0, 5),
    }))
    .sort((a, b) => a.start.localeCompare(b.start));

  const candidates = [
    { start_time: "09:00", end_time: "10:00" },
    { start_time: "10:00", end_time: "11:00" },
    { start_time: "14:00", end_time: "15:00" },
    { start_time: "16:00", end_time: "17:00" },
    { start_time: "20:00", end_time: "21:00" },
  ];

  const freeCandidate = candidates.find((candidate) =>
    periods.every((period) =>
      candidate.start_time >= period.end || period.start >= candidate.end_time
    )
  );

  if (freeCandidate) return freeCandidate;

  const latestEnd = periods.reduce(
    (latest, period) => period.end > latest ? period.end : latest,
    "08:00",
  );
  const [hours, minutes] = latestEnd.split(":").map(Number);
  const nextStartMinutes = hours * 60 + minutes + 15;
  const startHour = Math.floor(nextStartMinutes / 60);
  const startMinute = nextStartMinutes % 60;

  if (startHour >= 23) {
    return { start_time: "08:00", end_time: "09:00" };
  }

  const endMinutes = Math.min(nextStartMinutes + 60, 23 * 60 + 45);
  const format = (total: number) =>
    `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;

  return {
    start_time: format(nextStartMinutes),
    end_time: format(endMinutes),
  };
}

function validateDay(entries: CohortScheduleSlot[], day: number, invalid: string, overlap: string): string | null {
  const rows = entries
    .filter((entry) => entry.day_of_week === day)
    .map((entry) => ({
      start: entry.start_time.slice(0, 5),
      end: entry.end_time.slice(0, 5),
    }))
    .sort((a, b) => a.start.localeCompare(b.start));

  for (let index = 0; index < rows.length; index += 1) {
    const row = rows[index];
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(row.start)
      || !/^([01]\d|2[0-3]):[0-5]\d$/.test(row.end)
      || row.end <= row.start) {
      return invalid;
    }
    if (index > 0 && row.start < rows[index - 1].end) {
      return overlap;
    }
  }

  return null;
}

export default function CohortWeeklyScheduleEditor({
  entries,
  studyFormat,
  saving,
  locale,
  onChange,
  onSave,
}: Props) {
  const text = copy[locale];
  const [validationError, setValidationError] = useState("");

  function update(index: number, patch: Partial<CohortScheduleSlot>) {
    onChange(entries.map((entry, entryIndex) =>
      entryIndex === index ? { ...entry, ...patch } : entry
    ));
    setValidationError("");
  }

  function add(day: number) {
    const time = nextLessonTime(entries, day);
    onChange([
      ...entries,
      {
        day_of_week: day,
        start_time: time.start_time,
        end_time: time.end_time,
        location_label: null,
        delivery_mode: studyFormat === "online" ? "online" : "in_person",
      },
    ]);
  }

  function remove(index: number) {
    setValidationError("");
    onChange(entries.filter((_, entryIndex) => entryIndex !== index));
  }

  function save() {
    for (const day of DAYS) {
      const error = validateDay(entries, day.value, text.invalid, text.overlap);
      if (error) {
        setValidationError(error);
        return;
      }
    }
    setValidationError("");
    onSave();
  }

  return (
    <section className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" aria-labelledby="cohort-weekly-schedule-title">
      <header className="mb-4">
        <h3 id="cohort-weekly-schedule-title" className="text-base font-black text-[#092443]">
          {text.title}
        </h3>
        <p className="mt-1 text-xs leading-5 text-slate-500">{text.description}</p>
      </header>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-7">
        {DAYS.map((day) => {
          const dayEntries = entries
            .map((entry, index) => ({ entry, index }))
            .filter(({ entry }) => entry.day_of_week === day.value)
            .sort((a, b) => a.entry.start_time.localeCompare(b.entry.start_time));

          return (
            <section key={day.value} className="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-2.5">
              <header className="mb-3 flex items-center justify-between gap-2">
                <h4 className="text-xs font-extrabold text-[#092443]">{day[locale]}</h4>
                <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold tabular-nums text-slate-500">
                  {dayEntries.length}
                </span>
              </header>

              <div className="space-y-2">
                {dayEntries.map(({ entry, index }) => (
                  <article key={`${day.value}-${index}`} className="rounded-lg border border-slate-200 bg-white p-2">
                    <label className="grid gap-1 text-[10px] font-bold text-slate-600">
                      <span>{text.start}</span>
                      <input
                        type="time"
                        step={900}
                        dir="ltr"
                        value={entry.start_time.slice(0, 5)}
                        onChange={(event) => update(index, { start_time: event.target.value })}
                        className="min-h-9 w-full rounded-md border border-slate-200 px-2 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100"
                      />
                    </label>
                    <label className="mt-2 grid gap-1 text-[10px] font-bold text-slate-600">
                      <span>{text.end}</span>
                      <input
                        type="time"
                        step={900}
                        dir="ltr"
                        value={entry.end_time.slice(0, 5)}
                        onChange={(event) => update(index, { end_time: event.target.value })}
                        className="min-h-9 w-full rounded-md border border-slate-200 px-2 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100"
                      />
                    </label>
                    <label className="mt-2 grid gap-1 text-[10px] font-bold text-slate-600">
                      <span>{text.delivery}</span>
                      <select
                        value={entry.delivery_mode}
                        disabled={studyFormat !== "hybrid"}
                        onChange={(event) => update(index, {
                          delivery_mode: event.target.value as CohortScheduleSlot["delivery_mode"],
                          location_label: event.target.value === "online" ? null : entry.location_label,
                        })}
                        className="min-h-9 w-full rounded-md border border-slate-200 bg-white px-2 text-xs font-semibold disabled:bg-slate-100"
                      >
                        <option value="in_person">{text.inPerson}</option>
                        <option value="online">{text.online}</option>
                      </select>
                    </label>

                    {entry.delivery_mode === "in_person" && (
                      <label className="mt-2 grid gap-1 text-[10px] font-bold text-slate-600">
                        <span>{text.room}</span>
                        <input
                          value={entry.location_label ?? ""}
                          onChange={(event) => update(index, { location_label: event.target.value || null })}
                          className="min-h-9 w-full rounded-md border border-slate-200 px-2 text-xs"
                          placeholder={text.room}
                        />
                      </label>
                    )}

                    <button
                      type="button"
                      onClick={() => remove(index)}
                      className="mt-2 min-h-8 w-full rounded-md px-2 text-[11px] font-bold text-rose-700 hover:bg-rose-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                    >
                      {text.remove}
                    </button>
                  </article>
                ))}

                {dayEntries.length === 0 && (
                  <p className="rounded-lg border border-dashed border-slate-300 bg-white p-3 text-center text-[11px] leading-5 text-slate-500">
                    {text.empty}
                  </p>
                )}
              </div>

              <button
                type="button"
                onClick={() => add(day.value)}
                className="mt-3 min-h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-[11px] font-bold text-[#092443] hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
              >
                + {text.add}
              </button>
            </section>
          );
        })}
      </div>

      {validationError && (
        <p role="alert" className="mt-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs font-semibold text-rose-800">{validationError}</p>
      )}

      <footer className="mt-4 flex justify-end border-t border-slate-100 pt-4">
        <button
          type="button"
          disabled={saving}
          onClick={save}
          className="min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
        >
          {saving ? text.saving : text.save}
        </button>
      </footer>
    </section>
  );
}
