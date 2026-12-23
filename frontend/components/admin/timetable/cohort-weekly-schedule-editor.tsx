"use client";

import { useRef, useState } from "react";
import type { TrainingAssignmentCourse } from "@/lib/admin";

type Slot = TrainingAssignmentCourse["cohorts"][number]["schedules"][number];
type Locale = "en" | "fr" | "ar";
type Props = {
  entries: Slot[];
  studyFormat: TrainingAssignmentCourse["study_format"];
  saving: boolean;
  locale: Locale;
  timezone: string;
  cohortName: string;
  cohortPeriod: string;
  cohortStatus: string;
  saveError: string;
  onChange: (entries: Slot[]) => void;
  onClose: () => void;
  onSave: () => void | Promise<boolean>;
};

const DAYS = [
  { value: 1, en: "Monday", fr: "Lundi", ar: "الاثنين", short: ["Mon", "Lun", "اثن"] },
  { value: 2, en: "Tuesday", fr: "Mardi", ar: "الثلاثاء", short: ["Tue", "Mar", "ثلا"] },
  { value: 3, en: "Wednesday", fr: "Mercredi", ar: "الأربعاء", short: ["Wed", "Mer", "أرب"] },
  { value: 4, en: "Thursday", fr: "Jeudi", ar: "الخميس", short: ["Thu", "Jeu", "خمي"] },
  { value: 5, en: "Friday", fr: "Vendredi", ar: "الجمعة", short: ["Fri", "Ven", "جمع"] },
  { value: 6, en: "Saturday", fr: "Samedi", ar: "السبت", short: ["Sat", "Sam", "سبت"] },
  { value: 7, en: "Sunday", fr: "Dimanche", ar: "الأحد", short: ["Sun", "Dim", "أحد"] },
] as const;

const copy = {
  en: {
    title: "Weekly lesson plan", eyebrow: "Group timetable",
    description: "Choose a day to view and edit its lessons. This pattern repeats every week.",
    repeat: "Repeats every week", period: "Group period", timezone: "Center timezone", total: "Weekly lessons",
    lessons: "lessons", onDay: "Lessons on", empty: "No lessons scheduled for this day.",
    emptyHint: "Add the first lesson to build this group's weekly plan.",
    add: "Add lesson", lesson: "Lesson", start: "Start", end: "End",
    delivery: "Delivery mode", room: "Room", roomPlaceholder: "e.g. Room 101",
    inPerson: "In person", online: "Online", remove: "Remove lesson",
    saveDraft: "Save draft schedule", reviewPublish: "Review & publish changes",
    saving: "Saving…", close: "Close editor",
    overlap: "Lessons in the same group cannot overlap.",
    invalid: "Each lesson must have a valid time range and end after it starts.",
    draftInfo: "This group is a draft. Saving keeps the schedule in draft; it does not publish it.",
    activeInfo: "This group is already open. Saving will publish a new weekly schedule from now on and affect future lessons.",
    oneDate: "This editor changes the recurring weekly pattern. Changing only one lesson on a specific date is not available here.",
    locked: "This group is completed or cancelled. Its timetable is read-only.",
    publishTitle: "Publish these weekly changes?",
    publishInfo: "This replaces the group's repeating weekly pattern from now on. Past lessons are not changed.",
    confirmPublish: "Confirm and publish", keepEditing: "Keep editing",
    discardTitle: "Close without saving?", discardInfo: "Your unsaved timetable changes will be lost.",
    discard: "Discard changes", stay: "Stay here",
    draft: "Draft", published: "Published schedule", readOnly: "Read only",
  },
  fr: {
    title: "Planning hebdomadaire", eyebrow: "Emploi du temps du groupe",
    description: "Choisissez un jour pour afficher et modifier ses cours. Ce planning se répète chaque semaine.",
    repeat: "Répété chaque semaine", period: "Période du groupe", timezone: "Fuseau horaire du centre", total: "Cours par semaine",
    lessons: "cours", onDay: "Cours du", empty: "Aucun cours prévu ce jour.",
    emptyHint: "Ajoutez le premier cours pour construire le planning hebdomadaire du groupe.",
    add: "Ajouter un cours", lesson: "Cours", start: "Début", end: "Fin",
    delivery: "Mode d’enseignement", room: "Salle", roomPlaceholder: "Ex. Salle 101",
    inPerson: "Présentiel", online: "En ligne", remove: "Supprimer le cours",
    saveDraft: "Enregistrer le brouillon", reviewPublish: "Vérifier et publier",
    saving: "Enregistrement…", close: "Fermer l’éditeur",
    overlap: "Les cours d’un même groupe ne peuvent pas se chevaucher.",
    invalid: "Chaque cours doit avoir des horaires valides et une fin postérieure au début.",
    draftInfo: "Vous modifiez un groupe brouillon. L’enregistrement conserve le planning en brouillon, sans publication.",
    activeInfo: "Ce groupe est déjà ouvert. L’enregistrement publiera un nouveau planning hebdomadaire pour les prochains cours.",
    oneDate: "Cet éditeur modifie le planning hebdomadaire récurrent. La modification d’un seul cours à une date précise n’est pas disponible ici.",
    locked: "Ce groupe est terminé ou annulé. Son planning est en lecture seule.",
    publishTitle: "Publier ces changements hebdomadaires ?",
    publishInfo: "Le planning hebdomadaire récurrent sera remplacé à partir de maintenant. Les cours passés ne changent pas.",
    confirmPublish: "Confirmer et publier", keepEditing: "Continuer la modification",
    discardTitle: "Fermer sans enregistrer ?", discardInfo: "Les modifications non enregistrées seront perdues.",
    discard: "Abandonner les modifications", stay: "Rester ici",
    draft: "Brouillon", published: "Planning publié", readOnly: "Lecture seule",
  },
  ar: {
    title: "الجدول الأسبوعي للحصص", eyebrow: "جدول المجموعة",
    description: "اختر يوماً لعرض حصصه وتعديلها. هذا النمط يتكرر كل أسبوع.",
    repeat: "يتكرر كل أسبوع", period: "مدة المجموعة", timezone: "المنطقة الزمنية للمركز", total: "عدد الحصص الأسبوعية",
    lessons: "حصص", onDay: "حصص يوم", empty: "لا توجد حصص مبرمجة في هذا اليوم.",
    emptyHint: "أضف الحصة الأولى لبناء الجدول الأسبوعي لهذه المجموعة.",
    add: "إضافة حصة", lesson: "الحصة", start: "البداية", end: "النهاية",
    delivery: "طريقة التدريس", room: "القاعة", roomPlaceholder: "مثال: القاعة 101",
    inPerson: "حضوري", online: "عن بُعد", remove: "حذف الحصة",
    saveDraft: "حفظ الجدول كمسودة", reviewPublish: "مراجعة التغييرات قبل النشر",
    saving: "جار الحفظ…", close: "إغلاق المحرر",
    overlap: "لا يمكن أن تتداخل حصتان للمجموعة نفسها.",
    invalid: "يجب إدخال وقتين صحيحين وأن تكون النهاية بعد البداية.",
    draftInfo: "المجموعة في وضع المسودة. الحفظ يبقي الجدول مسودة ولا ينشره.",
    activeInfo: "المجموعة مفتوحة بالفعل. الحفظ سينشر جدولاً أسبوعياً جديداً ويؤثر على الحصص القادمة.",
    oneDate: "هذا المحرر يغيّر النمط الأسبوعي المتكرر. تعديل حصة واحدة بتاريخ محدد غير متاح هنا.",
    locked: "المجموعة منتهية أو ملغاة، لذلك جدولها للعرض فقط.",
    publishTitle: "هل تريد نشر هذه التغييرات الأسبوعية؟",
    publishInfo: "سيتم استبدال النمط الأسبوعي المتكرر ابتداءً من الآن. لن تتغير الحصص الماضية.",
    confirmPublish: "تأكيد النشر", keepEditing: "متابعة التعديل",
    discardTitle: "إغلاق المحرر دون حفظ؟", discardInfo: "ستفقد التعديلات التي لم تحفظها.",
    discard: "تجاهل التغييرات", stay: "البقاء في المحرر",
    draft: "مسودة", published: "جدول منشور", readOnly: "للقراءة فقط",
  },
} satisfies Record<Locale, Record<string, string>>;

function nextLessonTime(entries: Slot[], day: number) {
  const periods = entries.filter((entry) => entry.day_of_week === day)
    .map((entry) => ({ start: entry.start_time.slice(0, 5), end: entry.end_time.slice(0, 5) }))
    .sort((a, b) => a.start.localeCompare(b.start));
  const candidates = [
    { start_time: "09:00", end_time: "10:00" },
    { start_time: "10:00", end_time: "11:00" },
    { start_time: "14:00", end_time: "15:00" },
    { start_time: "16:00", end_time: "17:00" },
    { start_time: "20:00", end_time: "21:00" },
  ];
  const free = candidates.find((candidate) =>
    periods.every((period) => candidate.start_time >= period.end || period.start >= candidate.end_time),
  );
  if (free) return free;
  const latestEnd = periods.reduce((latest, period) => period.end > latest ? period.end : latest, "08:00");
  const [hours, minutes] = latestEnd.split(":").map(Number);
  const start = hours * 60 + minutes + 15;
  if (Math.floor(start / 60) >= 23) return { start_time: "08:00", end_time: "09:00" };
  const end = Math.min(start + 60, 23 * 60 + 45);
  const format = (value: number) =>
    String(Math.floor(value / 60)).padStart(2, "0") + ":" + String(value % 60).padStart(2, "0");
  return { start_time: format(start), end_time: format(end) };
}

function validate(entries: Slot[], invalid: string, overlap: string) {
  for (const day of DAYS) {
    const rows = entries.filter((entry) => entry.day_of_week === day.value)
      .map((entry) => ({ start: entry.start_time.slice(0, 5), end: entry.end_time.slice(0, 5) }))
      .sort((a, b) => a.start.localeCompare(b.start));
    for (let index = 0; index < rows.length; index += 1) {
      const row = rows[index];
      if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(row.start)
        || !/^([01]\d|2[0-3]):[0-5]\d$/.test(row.end)
        || row.end <= row.start) return { day: day.value, message: invalid };
      if (index > 0 && row.start < rows[index - 1].end) return { day: day.value, message: overlap };
    }
  }
  return null;
}

export default function CohortWeeklyScheduleEditor({
  entries, studyFormat, saving, locale, timezone, cohortName, cohortPeriod, cohortStatus, saveError,
  onChange, onClose, onSave,
}: Props) {
  const text = copy[locale];
  const [selectedDay, setSelectedDay] = useState(
    () => DAYS.find((day) => entries.some((entry) => entry.day_of_week === day.value))?.value ?? 1,
  );
  const [validationError, setValidationError] = useState("");
  const [confirmPublish, setConfirmPublish] = useState(false);
  const [confirmClose, setConfirmClose] = useState(false);
  const initialSignature = useRef(JSON.stringify(entries));
  const dayTabRefs = useRef<Array<HTMLButtonElement | null>>([]);
  const locked = cohortStatus === "completed" || cohortStatus === "cancelled";
  const willPublish = cohortStatus !== "draft" && !locked;
  const dirty = JSON.stringify(entries) !== initialSignature.current;
  const currentDay = DAYS.find((day) => day.value === selectedDay) ?? DAYS[0];
  const dayEntries = entries.map((entry, index) => ({ entry, index }))
    .filter(({ entry }) => entry.day_of_week === selectedDay)
    .sort((a, b) => a.entry.start_time.localeCompare(b.entry.start_time));

  function update(index: number, patch: Partial<Slot>) {
    onChange(entries.map((entry, i) => i === index ? { ...entry, ...patch } : entry));
    setValidationError("");
    setConfirmPublish(false);
  }

  function add() {
    const time = nextLessonTime(entries, selectedDay);
    onChange([...entries, {
      day_of_week: selectedDay,
      start_time: time.start_time,
      end_time: time.end_time,
      location_label: null,
      delivery_mode: studyFormat === "online" ? "online" : "in_person",
    }]);
    setValidationError("");
    setConfirmPublish(false);
  }

  function save() {
    const issue = validate(entries, text.invalid, text.overlap);
    if (issue) {
      setSelectedDay(issue.day);
      setValidationError(issue.message);
      return;
    }
    setValidationError("");
    if (willPublish) setConfirmPublish(true);
    else void onSave();
  }

  function close() {
    if (dirty) setConfirmClose(true);
    else onClose();
  }

  return (
    <div className="fixed inset-0 z-[100] bg-slate-950/45"
      onMouseDown={(event) => { if (event.target === event.currentTarget) close(); }}>
      <section role="dialog" aria-modal="true" aria-labelledby="cohort-weekly-schedule-title"
        className="absolute inset-y-0 end-0 flex w-full max-w-4xl flex-col overflow-hidden border-s border-slate-200 bg-white shadow-2xl"
        onMouseDown={(event) => event.stopPropagation()}
        onKeyDown={(event) => { if (event.key === "Escape") { event.preventDefault(); close(); } }}>
        <header className="shrink-0 border-b border-slate-200 px-4 py-4 sm:px-6">
          <div className="flex items-start justify-between gap-4">
            <div className="min-w-0">
              <p className="text-[10px] font-extrabold uppercase tracking-[0.16em] text-teal-700">{text.eyebrow}</p>
              <h2 id="cohort-weekly-schedule-title" className="mt-1 text-xl font-black text-[#092443] sm:text-2xl">{text.title}</h2>
              <p className="mt-1 break-words text-sm font-semibold text-slate-700">{cohortName}</p>
              <p className="mt-1 max-w-2xl text-xs leading-5 text-slate-500">{text.description}</p>
            </div>
            <button type="button" onClick={close} aria-label={text.close}
              className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-xl text-slate-600 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]">×</button>
          </div>
          <div className="mt-4 flex flex-wrap items-center gap-2">
            <span className="inline-flex min-h-8 items-center rounded-full bg-sky-50 px-3 text-xs font-bold text-sky-800">↻ {text.repeat}</span>
            <span className="inline-flex min-h-8 items-center rounded-full bg-slate-100 px-3 text-xs font-semibold text-slate-700">{text.total}: <b className="ms-1 tabular-nums">{entries.length}</b></span>
            <span className="inline-flex min-h-8 items-center rounded-full bg-slate-100 px-3 text-xs font-semibold text-slate-700">{text.period}: <b className="ms-1" dir="ltr">{cohortPeriod}</b></span>
            <span className="inline-flex min-h-8 items-center rounded-full bg-slate-100 px-3 text-xs font-semibold text-slate-700">{text.timezone}: <b className="ms-1" dir="ltr">{timezone}</b></span>
            <span className="inline-flex min-h-8 items-center rounded-full bg-slate-100 px-3 text-xs font-bold text-slate-700">{locked ? text.readOnly : willPublish ? text.published : text.draft}</span>
          </div>
          {!locked && <p className={willPublish
            ? "mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-950"
            : "mt-3 rounded-xl border border-sky-200 bg-sky-50 p-3 text-xs leading-5 text-sky-950"}>{willPublish ? text.activeInfo : text.draftInfo}</p>}
          {locked && <p className="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-700">{text.locked}</p>}
        </header>

        <div className="min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-6">
          {saveError && (
            <p role="alert" className="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm font-semibold leading-5 text-rose-800">
              {saveError}
            </p>
          )}
          {confirmPublish && (
            {confirmPublish && <section className="mt-4 rounded-2xl border border-amber-300 bg-amber-50 p-4" aria-live="polite">
              <h3 className="text-sm font-extrabold text-amber-950">{text.publishTitle}</h3>
              <p className="mt-1 text-xs leading-5 text-amber-900">{text.publishInfo}</p>
              <div className="mt-3 flex flex-wrap justify-end gap-2">
                <button type="button" onClick={() => setConfirmPublish(false)} className="min-h-10 rounded-lg border border-amber-300 bg-white px-3 text-xs font-bold text-amber-950">{text.keepEditing}</button>
                <button type="button" disabled={saving} onClick={() => { setConfirmPublish(false); void onSave(); }} className="min-h-10 rounded-lg bg-amber-900 px-4 text-xs font-bold text-white disabled:opacity-50">{saving ? text.saving : text.confirmPublish}</button>
              </div>
            </section>}
          )}
          {confirmClose && (
            {confirmClose && <section className="mt-4 rounded-2xl border border-rose-200 bg-rose-50 p-4" aria-live="polite">
              <h3 className="text-sm font-extrabold text-rose-950">{text.discardTitle}</h3>
              <p className="mt-1 text-xs leading-5 text-rose-900">{text.discardInfo}</p>
              <div className="mt-3 flex flex-wrap justify-end gap-2">
                <button type="button" onClick={() => setConfirmClose(false)} className="min-h-10 rounded-lg border border-rose-200 bg-white px-3 text-xs font-bold text-rose-950">{text.stay}</button>
                <button type="button" onClick={onClose} className="min-h-10 rounded-lg bg-rose-800 px-4 text-xs font-bold text-white">{text.discard}</button>
              </div>
            </section>}
          )}
          <div className="mb-3 flex items-center justify-between gap-3">
            <h3 className="text-xs font-extrabold uppercase tracking-wide text-slate-500">{text.day}</h3>
            <span className="text-xs font-semibold tabular-nums text-slate-500">{dayEntries.length} {text.lessons}</span>
          </div>
          <div role="tablist" aria-label={text.day} className="grid grid-cols-4 gap-2 sm:grid-cols-7">
            {DAYS.map((day, dayIndex) => {
              const count = entries.filter((entry) => entry.day_of_week === day.value).length;
              const active = selectedDay === day.value;
              const short = day.short[locale === "en" ? 0 : locale === "fr" ? 1 : 2];
              const daySlots = entries
                .filter((entry) => entry.day_of_week === day.value)
                .sort((a, b) => a.start_time.localeCompare(b.start_time));
              return (
                <button key={day.value} ref={(node) => { dayTabRefs.current[dayIndex] = node; }}
                  id={"cohort-day-tab-" + day.value} type="button" role="tab"
                  aria-selected={active} aria-controls="cohort-day-panel"
                  aria-label={day[locale] + " · " + count + " " + text.lessons}
                  onClick={() => { setSelectedDay(day.value); setValidationError(""); setConfirmPublish(false); }}
                  onKeyDown={(event) => {
                    let nextIndex = dayIndex;
                    if (event.key === "ArrowRight") nextIndex = (dayIndex + (locale === "ar" ? -1 : 1) + DAYS.length) % DAYS.length;
                    else if (event.key === "ArrowLeft") nextIndex = (dayIndex + (locale === "ar" ? 1 : -1) + DAYS.length) % DAYS.length;
                    else if (event.key === "Home") nextIndex = 0;
                    else if (event.key === "End") nextIndex = DAYS.length - 1;
                    else return;
                    event.preventDefault();
                    setSelectedDay(DAYS[nextIndex].value);
                    setValidationError("");
                    setConfirmPublish(false);
                    dayTabRefs.current[nextIndex]?.focus();
                  }}
                  className={active
                    ? "min-h-20 rounded-xl border border-[#092443] bg-[#092443] px-2 py-2 text-center text-white shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                    : "min-h-20 rounded-xl border border-slate-200 bg-white px-2 py-2 text-center text-slate-700 hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"}>
                  <span className="block text-xs font-extrabold sm:hidden">{short}</span>
                  <span className="hidden text-xs font-extrabold sm:block">{day[locale]}</span>
                  <span className={active
                    ? "mt-1 inline-flex min-w-5 justify-center rounded-full bg-white/15 px-1.5 py-0.5 text-[10px] font-bold text-white"
                    : "mt-1 inline-flex min-w-5 justify-center rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"}>{count}</span>
                  <span className="mt-1 block space-y-0.5" dir="ltr">
                    {daySlots.slice(0, 2).map((slot) => (
                      <span key={slot.start_time + slot.end_time} className={active
                        ? "block truncate text-[9px] font-semibold text-slate-200"
                        : "block truncate text-[9px] font-semibold text-slate-500"}>
                        {slot.start_time.slice(0, 5)}–{slot.end_time.slice(0, 5)}
                      </span>
                    ))}
                    {daySlots.length > 2 && <span className={active ? "block text-[9px] text-slate-200" : "block text-[9px] text-slate-500"}>+{daySlots.length - 2}</span>}
                    {daySlots.length === 0 && <span className={active ? "block text-[9px] text-slate-300" : "block text-[9px] text-slate-400"}>—</span>}
                  </span>
                </button>
              );
            })}
          </div>

          <section id="cohort-day-panel" role="tabpanel" aria-labelledby={"cohort-day-tab-" + selectedDay} className="mt-5">
            <header className="mb-3 flex flex-wrap items-center justify-between gap-3">
              <div>
                <h3 className="text-lg font-black text-[#092443]">{text.onDay} {currentDay[locale]}</h3>
                <p className="mt-0.5 text-xs text-slate-500">{dayEntries.length} {text.lessons}</p>
              </div>
              <button type="button" disabled={locked} onClick={add}
                className="inline-flex min-h-10 items-center justify-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">+ {text.add}</button>
            </header>

            {dayEntries.length === 0 ? (
              <div className="rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-5 py-10 text-center">
                <div aria-hidden="true" className="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-white text-xl text-slate-500 shadow-sm">+</div>
                <p className="mt-3 text-sm font-bold text-slate-800">{text.empty}</p>
                <p className="mx-auto mt-1 max-w-sm text-xs leading-5 text-slate-500">{text.emptyHint}</p>

              </div>
            ) : (
              <div className="space-y-3">
                {dayEntries.map(({ entry, index }, itemIndex) => (
                  <article key={entry.day_of_week + "-" + index} className="rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
                    <header className="mb-3 flex flex-wrap items-center justify-between gap-2">
                      <div className="flex items-center gap-2">
                        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-xs font-black tabular-nums text-slate-700">{itemIndex + 1}</span>
                        <span className="text-xs font-extrabold uppercase tracking-wide text-slate-500">{text.lesson} {itemIndex + 1}</span>
                        <span className="rounded-full bg-sky-50 px-2 py-1 text-xs font-bold tabular-nums text-sky-800" dir="ltr">{entry.start_time.slice(0, 5)} – {entry.end_time.slice(0, 5)}</span>
                      </div>
                      <button type="button" disabled={locked} onClick={() => { onChange(entries.filter((_, i) => i !== index)); setValidationError(""); setConfirmPublish(false); }}
                        className="min-h-9 rounded-lg px-3 text-xs font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-40">{text.remove}</button>
                    </header>
                    <div className="grid gap-3 sm:grid-cols-2">
                      <label className="grid gap-1.5 text-xs font-bold text-slate-700"><span>{text.start}</span>
                        <input type="time" step={900} dir="ltr" disabled={locked} value={entry.start_time.slice(0, 5)}
                          onChange={(event) => update(index, { start_time: event.target.value })}
                          className="min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100 disabled:bg-slate-100" />
                      </label>
                      <label className="grid gap-1.5 text-xs font-bold text-slate-700"><span>{text.end}</span>
                        <input type="time" step={900} dir="ltr" disabled={locked} value={entry.end_time.slice(0, 5)}
                          onChange={(event) => update(index, { end_time: event.target.value })}
                          className="min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold tabular-nums text-slate-900 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100 disabled:bg-slate-100" />
                      </label>
                      <label className="grid gap-1.5 text-xs font-bold text-slate-700 sm:col-span-2"><span>{text.delivery}</span>
                        <select value={entry.delivery_mode} disabled={locked || studyFormat !== "hybrid"}
                          onChange={(event) => update(index, {
                            delivery_mode: event.target.value as Slot["delivery_mode"],
                            location_label: event.target.value === "online" ? null : entry.location_label,
                          })}
                          className="min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-900 disabled:bg-slate-100">
                          <option value="in_person">{text.inPerson}</option><option value="online">{text.online}</option>
                        </select>
                      </label>
                      {entry.delivery_mode === "in_person" && <label className="grid gap-1.5 text-xs font-bold text-slate-700 sm:col-span-2"><span>{text.room}</span>
                        <input value={entry.location_label ?? ""} disabled={locked}
                          onChange={(event) => update(index, { location_label: event.target.value || null })}
                          className="min-h-11 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal disabled:bg-slate-100" placeholder={text.roomPlaceholder} />
                      </label>}
                    </div>
                  </article>
                ))}
              </div>
            )}
          </section>

          {validationError && <p role="alert" className="mt-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm font-semibold text-rose-800">{validationError}</p>}
          {!locked && <p className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-600">{text.oneDate}</p>}




        </div>

        <footer className="shrink-0 border-t border-slate-200 bg-white px-4 py-3 sm:px-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <button type="button" onClick={close} className="min-h-10 rounded-lg border border-slate-200 px-4 text-xs font-bold text-slate-700 hover:bg-slate-50">{text.close}</button>
            <button type="button" disabled={saving || locked} onClick={save}
              className="min-h-11 rounded-lg bg-[#092443] px-5 text-sm font-bold text-white hover:bg-[#123b64] disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
              {saving ? text.saving : willPublish ? text.reviewPublish : text.saveDraft}
            </button>
          </div>
        </footer>
      </section>
    </div>
  );
}
