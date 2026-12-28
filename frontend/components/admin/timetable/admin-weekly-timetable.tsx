"use client";

import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from "react";
import Link from "next/link";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import {
  resolveActiveCenter,
  resolveInitialAdminCenterSlug,
} from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  getAdminTimetable,
  type AdminTimetableData,
  type AdminTimetableEvent,
} from "@/lib/admin-timetable";
import {
  layoutDayEvents,
  minuteOfDay,
} from "@/lib/admin-timetable-layout.mjs";

type Mode = "all" | "group" | "teachers";
type Locale = "en" | "fr" | "ar";

function subscribeToLanguageChange(callback: () => void) {
  window.addEventListener("languagechange", callback);
  return () => window.removeEventListener("languagechange", callback);
}

function getBrowserLocale(): Locale {
  const language = navigator.language.toLowerCase();
  return language.startsWith("ar") ? "ar" : language.startsWith("fr") ? "fr" : "en";
}

function getServerLocale(): Locale {
  return "en";
}

function subscribeToCalendarDate() {
  return () => undefined;
}

function getCalendarDateSnapshot(): string {
  const now = new Date();
  return `${monday(now)}|${toDateString(now)}`;
}

function getServerCalendarDateSnapshot(): string {
  return "";
}

type Copy = {
  title: string;
  eyebrow: string;
  description: string;
  all: string;
  group: string;
  teachers: string;
  course: string;
  chooseCourse: string;
  groupLabel: string;
  chooseGroup: string;
  teacher: string;
  allTeachers: string;
  previous: string;
  next: string;
  today: string;
  loading: string;
  empty: string;
  room: string;
  roomUnassigned: string;
  online: string;
  inPerson: string;
  retry: string;
  restricted: string;
  noCenter: string;
  center: string;
  selectCenter: string;
  noGroups: string;
  sessions: string;
  groupsCount: string;
  teachersCount: string;
  groupColors: string;
  selectDay: string;
  details: string;
  close: string;
  date: string;
  time: string;
  duration: string;
  delivery: string;
  noTeacher: string;
  timezone: string;
  assignedTeachers: string;
  noLocation: string;
  manageSchedules: string;
};

const words: Record<Locale, Copy> = {
  en: {
    title: "Weekly timetable",
    eyebrow: "Academic operations",
    description:
      "A time-based view of published lessons, groups, teachers and rooms.",
    all: "All lessons",
    group: "By group",
    teachers: "By teacher",
    course: "Course",
    chooseCourse: "Choose a course",
    groupLabel: "Group",
    chooseGroup: "Choose a group",
    teacher: "Teacher",
    allTeachers: "All teachers",
    previous: "Previous week",
    next: "Next week",
    today: "Today",
    loading: "Loading timetable…",
    empty: "No published lessons are scheduled for this week.",
    room: "Room",
    roomUnassigned: "Room not assigned",
    online: "Online",
    inPerson: "In person",
    retry: "Try again",
    restricted: "Center Admin or Platform Admin access is required.",
    noCenter: "Choose an active center to view its timetable.",
    center: "Center",
    selectCenter: "Select center",
    noGroups: "No active groups are available for this course.",
    sessions: "Lessons",
    groupsCount: "Groups",
    teachersCount: "Teachers",
    groupColors: "Group colour key",
    selectDay: "Select a day",
    details: "Lesson details",
    close: "Close details",
    date: "Date",
    time: "Time",
    duration: "Duration",
    delivery: "Delivery mode",
    noTeacher: "No teacher assigned",
    timezone: "Center timezone",
    assignedTeachers: "Assigned teachers",
    noLocation: "No room is assigned to this in-person lesson.",
    manageSchedules: "Manage class schedules",
  },

  fr: {
    title: "Emploi du temps hebdomadaire",
    eyebrow: "Gestion académique",
    description:
      "Vue horaire des cours publiés, des groupes, des enseignants et des salles.",
    all: "Tous les cours",
    group: "Par groupe",
    teachers: "Par enseignant",
    course: "Cours",
    chooseCourse: "Choisir un cours",
    groupLabel: "Groupe",
    chooseGroup: "Choisir un groupe",
    teacher: "Enseignant",
    allTeachers: "Tous les enseignants",
    previous: "Semaine précédente",
    next: "Semaine suivante",
    today: "Aujourd’hui",
    loading: "Chargement de l’emploi du temps…",
    empty: "Aucun cours publié n’est prévu cette semaine.",
    room: "Salle",
    roomUnassigned: "Salle non attribuée",
    online: "En ligne",
    inPerson: "En présentiel",
    retry: "Réessayer",
    restricted:
      "Accès réservé à l’administration du centre ou de la plateforme.",
    noCenter:
      "Choisissez un centre actif pour afficher son emploi du temps.",
    center: "Centre",
    selectCenter: "Choisir un centre",
    noGroups: "Aucun groupe actif n’est disponible pour ce cours.",
    sessions: "Séances",
    groupsCount: "Groupes",
    teachersCount: "Enseignants",
    groupColors: "Couleurs des groupes",
    selectDay: "Choisir un jour",
    details: "Détails du cours",
    close: "Fermer les détails",
    date: "Date",
    time: "Horaire",
    duration: "Durée",
    delivery: "Mode de cours",
    noTeacher: "Aucun enseignant affecté",
    timezone: "Fuseau horaire du centre",
    assignedTeachers: "Enseignants affectés",
    noLocation:
      "Aucune salle n’est attribuée à ce cours en présentiel.",
    manageSchedules: "G\u00e9rer les horaires des cours",
  },

  ar: {
    title: "الجدول الأسبوعي للحصص",
    eyebrow: "الإدارة الأكاديمية",
    description:
      "عرض زمني للحصص المنشورة والمجموعات والأساتذة والقاعات.",
    all: "كل الحصص",
    group: "حسب المجموعة",
    teachers: "حسب الأستاذ",
    course: "الدورة",
    chooseCourse: "اختر دورة",
    groupLabel: "المجموعة",
    chooseGroup: "اختر مجموعة",
    teacher: "الأستاذ",
    allTeachers: "كل الأساتذة",
    previous: "الأسبوع السابق",
    next: "الأسبوع التالي",
    today: "اليوم",
    loading: "جار تحميل الجدول…",
    empty: "لا توجد حصص منشورة خلال هذا الأسبوع.",
    room: "القاعة",
    roomUnassigned: "القاعة غير محددة",
    online: "عن بعد",
    inPerson: "حضوري",
    retry: "إعادة المحاولة",
    restricted:
      "يتطلب الوصول صلاحية مدير المركز أو مدير المنصة.",
    noCenter: "اختر مركزاً نشطاً لعرض جدوله.",
    center: "المركز",
    selectCenter: "اختر المركز",
    noGroups: "لا توجد مجموعات نشطة لهذه الدورة.",
    sessions: "الحصص",
    groupsCount: "المجموعات",
    teachersCount: "الأساتذة",
    groupColors: "دليل ألوان المجموعات",
    selectDay: "اختر اليوم",
    details: "تفاصيل الحصة",
    close: "إغلاق التفاصيل",
    date: "التاريخ",
    time: "التوقيت",
    duration: "المدة",
    delivery: "طريقة التدريس",
    noTeacher: "لم يتم تعيين أستاذ",
    timezone: "التوقيت المحلي للمركز",
    assignedTeachers: "الأساتذة المعيّنون",
    noLocation:
      "لم يتم تحديد قاعة لهذه الحصة الحضورية.",
    manageSchedules: "\u0625\u062f\u0627\u0631\u0629 \u0645\u0648\u0627\u0639\u064a\u062f \u0627\u0644\u062d\u0635\u0635",
  },
};

const GROUP_PALETTE = [
  {
    background: "#eff6ff",
    border: "#93c5fd",
    text: "#1e3a8a",
    accent: "#2563eb",
  },
  {
    background: "#ecfdf5",
    border: "#86efac",
    text: "#14532d",
    accent: "#16a34a",
  },
  {
    background: "#f5f3ff",
    border: "#c4b5fd",
    text: "#4c1d95",
    accent: "#7c3aed",
  },
  {
    background: "#fff7ed",
    border: "#fdba74",
    text: "#7c2d12",
    accent: "#ea580c",
  },
  {
    background: "#fdf2f8",
    border: "#f9a8d4",
    text: "#831843",
    accent: "#db2777",
  },
  {
    background: "#ecfeff",
    border: "#67e8f9",
    text: "#164e63",
    accent: "#0891b2",
  },
  {
    background: "#fffbeb",
    border: "#fcd34d",
    text: "#78350f",
    accent: "#d97706",
  },
  {
    background: "#f0f9ff",
    border: "#7dd3fc",
    text: "#0c4a6e",
    accent: "#0284c7",
  },
  {
    background: "#f0fdf4",
    border: "#86efac",
    text: "#166534",
    accent: "#15803d",
  },
  {
    background: "#fdf4ff",
    border: "#e9a8fd",
    text: "#701a75",
    accent: "#c026d3",
  },
  {
    background: "#f7fee7",
    border: "#bef264",
    text: "#365314",
    accent: "#65a30d",
  },
  {
    background: "#eef2ff",
    border: "#a5b4fc",
    text: "#312e81",
    accent: "#4f46e5",
  },
] as const;

const PX_PER_MINUTE = 2.4;

type PaletteColor = (typeof GROUP_PALETTE)[number];

type PlacedEvent = {
  event: AdminTimetableEvent;
  lane: number;
  laneCount: number;
};

type DayLayout = {
  items: PlacedEvent[];
  laneCount: number;
};

type GridBounds = {
  start: number;
  end: number;
};

function colorForGroup(cohortId: number): PaletteColor {
  const index = Math.abs(cohortId) % GROUP_PALETTE.length;
  return GROUP_PALETTE[index];
}

function groupLabel(event: AdminTimetableEvent): string {
  if (
    event.cohort_code &&
    event.cohort_name !== event.cohort_code
  ) {
    return `${event.cohort_code} · ${event.cohort_name}`;
  }

  return event.cohort_code || event.cohort_name;
}

function toDateString(date: Date): string {
  return [
    date.getFullYear(),
    String(date.getMonth() + 1).padStart(2, "0"),
    String(date.getDate()).padStart(2, "0"),
  ].join("-");
}

function monday(date: Date): string {
  const value = new Date(
    date.getFullYear(),
    date.getMonth(),
    date.getDate(),
  );

  value.setDate(
    value.getDate() - ((value.getDay() + 6) % 7),
  );

  return toDateString(value);
}

function shiftDate(date: string, days: number): string {
  const value = new Date(`${date}T12:00:00`);

  value.setDate(value.getDate() + days);

  return toDateString(value);
}

function shiftWeek(date: string, amount: number): string {
  return shiftDate(date, amount * 7);
}

function weekDates(weekStart: string): string[] {
  return Array.from(
    { length: 7 },
    (_, index) => shiftDate(weekStart, index),
  );
}

function formatDate(
  date: string,
  locale: Locale,
  options: Intl.DateTimeFormatOptions,
): string {
  return new Intl.DateTimeFormat(locale, {
    ...options,
    timeZone: "UTC",
  }).format(
    new Date(`${date}T12:00:00Z`),
  );
}

function formatMinutes(value: number): string {
  const hours = Math.floor(value / 60);
  const minutes = value % 60;

  return `${String(hours).padStart(2, "0")}:${String(minutes).padStart(2, "0")}`;
}

function durationLabel(totalMinutes: number): string {
  return `${totalMinutes} min`;
}

function getGridBounds(
  events: AdminTimetableEvent[],
): GridBounds {
  const validStarts = events
    .map((event) => minuteOfDay(event.start_time))
    .filter(Number.isFinite);

  const validEnds = events
    .map((event) => minuteOfDay(event.end_time))
    .filter(Number.isFinite);

  if (
    validStarts.length === 0 ||
    validEnds.length === 0
  ) {
    return {
      start: 8 * 60,
      end: 20 * 60,
    };
  }

  const earliest = Math.min(...validStarts);
  const latest = Math.max(...validEnds);

  return {
    start: Math.max(
      0,
      Math.floor(earliest / 30) * 30 - 30,
    ),
    end: Math.min(
      24 * 60,
      Math.ceil(latest / 30) * 30 + 30,
    ),
  };
}

function getDayLayout(
  events: AdminTimetableEvent[],
): DayLayout {
  const result = layoutDayEvents(events) as {
    items: PlacedEvent[];
    laneCount: number;
  };

  return result;
}

function EventBlock({
  event,
  height,
  text,
  onOpen,
}: {
  event: AdminTimetableEvent;
  height: number;
  text: Copy;
  onOpen: () => void;
}) {
  const palette = colorForGroup(event.cohort_id);

  const isOnline = event.delivery_mode === "online";

  const teacherNames = event.teachers
    .map((teacher) => teacher.name)
    .filter((name): name is string => Boolean(name));

  const teacherSummary = teacherNames.join(", ");

  const roomSummary = isOnline
    ? text.online
    : event.location?.trim() || text.roomUnassigned;

  const group = groupLabel(event);

  const showGroup = height >= 48;
  const showTeachers = height >= 64;

  const accessibleLabel = [
    `${event.start_time}–${event.end_time}`,
    event.course_title,
    group,
    `${text.room}: ${
      isOnline
        ? text.online
        : event.location || text.roomUnassigned
    }`,
    `${text.teacher}: ${
      teacherSummary || text.noTeacher
    }`,
  ].join(", ");

  return (
    <button
      type="button"
      onClick={onOpen}
      title={accessibleLabel}
      aria-label={accessibleLabel}
      className="flex h-full min-w-0 w-full flex-col overflow-hidden rounded-md border border-slate-300/80 border-s-4 text-start shadow-sm transition hover:z-30 hover:shadow-md focus-visible:z-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
      style={{
        backgroundColor: palette.background,
        color: palette.text,
        borderInlineStartColor: palette.accent,
      }}
    >
      <div className="flex min-w-0 items-center justify-between gap-1 px-1.5 pt-1">
        <time
          dir="ltr"
          className="shrink-0 whitespace-nowrap text-[9px] font-black leading-3 tabular-nums sm:text-[10px]"
        >
          {event.start_time}–{event.end_time}
        </time>

        <span
          className="min-w-0 truncate text-[9px] font-bold leading-3 sm:text-[10px]"
          title={roomSummary}
        >
          {roomSummary}
        </span>
      </div>

      <p
        className="mt-0.5 min-w-0 truncate px-1.5 text-[10px] font-extrabold leading-4 sm:text-[11px]"
        title={event.course_title}
      >
        {event.course_title}
      </p>

      {showGroup && (
        <div className="flex min-w-0 items-center justify-between gap-1 px-1.5 text-[9px] font-semibold leading-3 sm:text-[10px]">
          <p className="min-w-0 truncate">{group}</p>

          <span className="shrink-0 rounded bg-white/70 px-1 py-0.5 text-[8px] font-extrabold leading-3">
            {isOnline ? text.online : text.inPerson}
          </span>
        </div>
      )}

      {showTeachers && (
        <p className="min-w-0 truncate px-1.5 pb-1 text-[9px] leading-3 sm:text-[10px]">
          {teacherSummary || text.noTeacher}
        </p>
      )}
    </button>
  );
}

function TimetableGrid({
  days,
  layouts,
  bounds,
  timezone,
  locale,
  text,
  onOpenEvent,
}: {
  days: string[];
  layouts: Record<string, DayLayout>;
  bounds: GridBounds;
  timezone: string;
  locale: Locale;
  text: Copy;
  onOpenEvent: (event: AdminTimetableEvent) => void;
}) {
  // Horizontal timeline configuration
  const DAY_COLUMN_WIDTH = 170;
  const LANE_HEIGHT = 104;

  const timelineWidth =
    (bounds.end - bounds.start) * PX_PER_MINUTE;

  // Time marks every 30 minutes
  const ticks = Array.from(
    {
      length: Math.ceil(
        (bounds.end - bounds.start) / 30,
      ) + 1,
    },
    (_, index) => bounds.start + index * 30,
  ).filter((tick) => tick <= bounds.end);

  const gridColumns =
    `${DAY_COLUMN_WIDTH}px ${timelineWidth}px`;

  return (
    <div className="overflow-auto rounded-xl border border-slate-200 bg-white">
      <div
        dir="ltr"
        className="min-w-0"
        style={{
          width: `${DAY_COLUMN_WIDTH + timelineWidth}px`,
          minWidth: "100%",
        }}
      >
        {/* TOP HEADER: TIME IS HORIZONTAL */}
        <div
          className="sticky top-0 z-30 grid border-b border-slate-200 bg-slate-50"
          style={{
            gridTemplateColumns: gridColumns,
          }}
        >
          {/* Left corner: timezone */}
          <div className="sticky left-0 z-40 flex items-center justify-center border-e border-slate-200 bg-slate-100 px-2 py-3 text-center">
            <span className="break-words text-[10px] font-bold text-slate-600">
              {timezone}
            </span>
          </div>

          {/* Horizontal time labels */}
          <div
            className="relative h-14"
            aria-label="Timetable hours"
          >
            {ticks.map((tick, index) => {
              const offset =
                (tick - bounds.start) *
                PX_PER_MINUTE;

              const isFullHour = tick % 60 === 0;

              return (
                <div
                  key={tick}
                  className="absolute inset-y-0 flex flex-col items-center justify-center"
                  style={{
                    left: `${offset}px`,
                    transform:
                      index === 0
                        ? "translateX(0)"
                        : "translateX(-50%)",
                  }}
                >
                  <span
                    dir="ltr"
                    className={`whitespace-nowrap tabular-nums ${
                      isFullHour
                        ? "text-[11px] font-black text-[#092443]"
                        : "text-[9px] font-medium text-slate-500"
                    }`}
                  >
                    {formatMinutes(tick)}
                  </span>

                  <span
                    className={`mt-1 h-2 ${
                      isFullHour
                        ? "w-px bg-slate-400"
                        : "w-px bg-slate-300"
                    }`}
                  />
                </div>
              );
            })}
          </div>
        </div>

        {/* BODY: DAYS ARE VERTICAL ON THE LEFT */}
        {days.map((day) => {
          const layout = layouts[day] ?? {
            items: [],
            laneCount: 1,
          };

          const rowHeight =
            Math.max(1, layout.laneCount) *
            LANE_HEIGHT;

          const dayEvents = layout.items.length;

          return (
            <div
              key={day}
              className="grid border-b border-slate-200"
              style={{
                gridTemplateColumns: gridColumns,
                minHeight: `${rowHeight}px`,
              }}
            >
              {/* LEFT SIDE: DAY INFORMATION */}
              <div
                dir={locale === "ar" ? "rtl" : "ltr"}
                className="sticky left-0 z-20 flex min-w-0 flex-col justify-center border-e border-slate-200 bg-slate-50 px-2 py-3 text-start"
                style={{
                  minHeight: `${rowHeight}px`,
                }}
              >
                <p className="break-words text-xs font-extrabold capitalize text-[#092443] sm:text-sm">
                  {formatDate(day, locale, {
                    weekday: "long",
                  })}
                </p>

                <p className="mt-1 text-xs font-semibold tabular-nums text-slate-500">
                  {formatDate(day, locale, {
                    day: "numeric",
                    month: "short",
                    year: "numeric",
                  })}
                </p>

                <span className="mt-2 w-fit rounded-full bg-white px-2 py-1 text-[10px] font-bold text-slate-600">
                  {dayEvents} {text.sessions.toLowerCase()}
                </span>
              </div>

              {/* RIGHT SIDE: HORIZONTAL TIME GRID */}
              <div
                className="relative min-w-0 bg-white"
                style={{
                  height: `${rowHeight}px`,
                }}
              >
                {/* Vertical time lines */}
                {ticks.map((tick) => {
                  const offset =
                    (tick - bounds.start) *
                    PX_PER_MINUTE;

                  const isFullHour = tick % 60 === 0;

                  return (
                    <div
                      key={`line-${day}-${tick}`}
                      aria-hidden="true"
                      className={`absolute inset-y-0 border-s ${
                        isFullHour
                          ? "border-slate-300"
                          : "border-dashed border-slate-200"
                      }`}
                      style={{
                        left: `${offset}px`,
                      }}
                    />
                  );
                })}

                {/* Lesson blocks */}
                {layout.items.map(
                  ({ event, lane }) => {
                    const start = minuteOfDay(
                      event.start_time,
                    );

                    const end = minuteOfDay(
                      event.end_time,
                    );

                    const duration = end - start;

                    // Horizontal position depends on start time.
                    const left =
                      (start - bounds.start) *
                      PX_PER_MINUTE;

                    // Horizontal width depends on actual duration.
                    const width =
                      duration * PX_PER_MINUTE - 3;

                    // Vertical position is used only to separate
                    // overlapping lessons.
                    const top =
                      lane * LANE_HEIGHT + 4;

                    const height =
                      LANE_HEIGHT - 8;

                    return (
                      <div
                        key={event.id}
                        className="absolute z-10 min-w-0"
                        style={{
                          left: `${left}px`,
                          top: `${top}px`,
                          width: `${Math.max(20, width)}px`,
                          height: `${height}px`,
                          zIndex: 10 + lane,
                        }}
                      >
                        <EventBlock
                          event={event}
                          height={height}
                          text={text}
                          onOpen={() =>
                            onOpenEvent(event)
                          }
                        />
                      </div>
                    );
                  },
                )}

                {/* Empty day */}
                {layout.items.length === 0 && (
                  <div className="absolute inset-0 flex items-center justify-center">
                    <span className="text-xs text-slate-300">
                      —
                    </span>
                  </div>
                )}
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}

function DetailRow({
  label,
  value,
}: {
  label: string;
  value: string;
}) {
  return (
    <div className="min-w-0 rounded-lg bg-slate-50 p-3">
      <p className="text-[11px] font-semibold text-slate-500">
        {label}
      </p>

      <p className="mt-1 break-words text-sm font-bold leading-relaxed text-slate-800">
        {value}
      </p>
    </div>
  );
}

export default function AdminWeeklyTimetable() {
  const calendarDateSnapshot = useSyncExternalStore(
    subscribeToCalendarDate,
    getCalendarDateSnapshot,
    getServerCalendarDateSnapshot,
  );
  const [initialWeekDate, initialSelectedDay] = calendarDateSnapshot
    ? calendarDateSnapshot.split("|")
    : ["", ""];
  const [user, setUser] = useState<AuthUser | null>(null);

  const [centerSlug, setCenterSlug] = useState("");
  const [loadingUser, setLoadingUser] = useState(true);

  const locale = useSyncExternalStore(
    subscribeToLanguageChange,
    getBrowserLocale,
    getServerLocale,
  );
  const [weekDateOverride, setWeekDateOverride] = useState("");
  const [selectedDay, setSelectedDay] = useState("");
  const weekDate = weekDateOverride || initialWeekDate;

  const [mode, setMode] = useState<Mode>("all");
  const [courseId, setCourseId] = useState("");
  const [cohortId, setCohortId] = useState("");
  const [teacherId, setTeacherId] = useState("");

  const [data, setData] =
    useState<AdminTimetableData | null>(null);

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [retryCount, setRetryCount] = useState(0);

  const [selectedEvent, setSelectedEvent] =
    useState<AdminTimetableEvent | null>(null);

  const requestSequence = useRef(0);

  const text = words[locale];

  useEffect(() => {
    let alive = true;

    void apiGetMe()
      .then((currentUser) => {
        if (!alive) return;

        setUser(currentUser);

        setCenterSlug(
          currentUser
            ? resolveInitialAdminCenterSlug(currentUser)
            : "",
        );
      })
      .finally(() => {
        if (alive) setLoadingUser(false);
      });

    return () => {
      alive = false;
    };
  }, []);

  const authorized = Boolean(
    user?.is_platform_admin ||
      user?.centers.some((center) =>
        center.roles.some(
          (role) => role.key === "center_admin",
        ),
      ),
  );

  const activeCenter = user
    ? resolveActiveCenter(user, centerSlug)
    : null;

  const canManageCenter = Boolean(
    activeCenter &&
      (user?.is_platform_admin ||
        activeCenter.roles.some(
          (role) => role.key === "center_admin",
        )),
  );

  useEffect(() => {
    const requestId = ++requestSequence.current;
    let active = true;

    if (!centerSlug || !weekDate || !canManageCenter) {
      return () => {
        active = false;
      };
    }

    const timer = window.setTimeout(() => {
      setLoading(true);
      setError("");
      void getAdminTimetable(centerSlug, {
        weekDate,

        ...(mode === "group" && courseId
          ? { courseId: Number(courseId) }
          : {}),

        ...(mode === "group" && cohortId
          ? { cohortId: Number(cohortId) }
          : {}),

        ...(mode === "teachers" && teacherId
          ? { teacherId: Number(teacherId) }
          : {}),
      })
        .then((result) => {
          if (
            active &&
            requestSequence.current === requestId
          ) {
            setData(result);
          }
        })
        .catch((cause: unknown) => {
          if (
            active &&
            requestSequence.current === requestId
          ) {
            setError(
              cause instanceof Error
                ? cause.message
                : "Unable to load timetable.",
            );
          }
        })
        .finally(() => {
          if (
            active &&
            requestSequence.current === requestId
          ) {
            setLoading(false);
          }
        });
    }, 0);

    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [
    canManageCenter,
    centerSlug,
    cohortId,
    courseId,
    mode,
    retryCount,
    teacherId,
    weekDate,
  ]);

  useEffect(() => {
    if (!selectedEvent) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        setSelectedEvent(null);
      }
    };

    window.addEventListener("keydown", handleKeyDown);

    return () =>
      window.removeEventListener(
        "keydown",
        handleKeyDown,
      );
  }, [selectedEvent]);

  const weekStart = data?.week_start || weekDate;

  const days = useMemo(
    () => (weekStart ? weekDates(weekStart) : []),
    [weekStart],
  );

  const cohorts =
    data?.filters.cohorts.filter(
      (cohort) =>
        !courseId ||
        cohort.course_id === Number(courseId),
    ) ?? [];

  const dayLayouts = useMemo(() => {
    const layouts: Record<string, DayLayout> = {};

    for (const day of days) {
      layouts[day] = getDayLayout(
        (data?.events ?? []).filter(
          (event) => event.date === day,
        ),
      );
    }

    return layouts;
  }, [data?.events, days]);

  const gridBounds = useMemo(
    () => getGridBounds(data?.events ?? []),
    [data?.events],
  );

  const selectedDayInWeek = days.includes(selectedDay)
    ? selectedDay
    : days.includes(initialSelectedDay)
      ? initialSelectedDay
      : days[0] ?? "";

  const centerOptions = user?.centers ?? [];

  const groupCount = new Set(
    (data?.events ?? []).map(
      (event) => event.cohort_id,
    ),
  ).size;

  const teacherCount = new Set(
    (data?.events ?? []).flatMap((event) =>
      event.teachers.map(
        (teacher) => teacher.id,
      ),
    ),
  ).size;

  const groupLegend = useMemo(() => {
    const groups = new Map<
      number,
      {
        id: number;
        label: string;
        color: PaletteColor;
      }
    >();

    for (const event of data?.events ?? []) {
      if (!groups.has(event.cohort_id)) {
        groups.set(event.cohort_id, {
          id: event.cohort_id,
          label: groupLabel(event),
          color: colorForGroup(event.cohort_id),
        });
      }
    }

    return Array.from(groups.values());
  }, [data?.events]);

  const changeCenter = (slug: string) => {
    requestSequence.current += 1;

    setCenterSlug(slug);
    setCourseId("");
    setCohortId("");
    setTeacherId("");

    setData(null);
    setError("");
    setSelectedEvent(null);
  };

  const changeWeek = (amount: number) => {
    if (!weekDate) return;

    const nextWeek = shiftWeek(
      monday(new Date(`${weekDate}T12:00:00`)),
      amount,
    );

    setWeekDateOverride(nextWeek);
    setSelectedDay(nextWeek);
    setSelectedEvent(null);
  };

  const goToToday = () => {
    const today = toDateString(new Date());

    setWeekDateOverride(monday(new Date()));
    setSelectedDay(today);
    setSelectedEvent(null);
  };

  const openEvent = (
    event: AdminTimetableEvent,
  ) => {
    setSelectedEvent(event);
  };

  if (loadingUser) {
    return (
      <div className="flex min-h-screen items-center justify-center text-sm text-slate-500">
        {text.loading}
      </div>
    );
  }

  if (!user || !authorized) {
    return (
      <div className="p-8 text-center text-sm text-slate-600">
        {text.restricted}
      </div>
    );
  }

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={changeCenter}
    >
      <main
        dir={locale === "ar" ? "rtl" : "ltr"}
        className="mx-auto max-w-[1800px] space-y-5 p-4 sm:p-6"
      >
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div className="min-w-0">
            <p className="text-[11px] font-extrabold uppercase tracking-[0.16em] text-teal-700">
              {text.eyebrow}
            </p>

            <h1 className="mt-1 text-2xl font-black tracking-tight text-[#092443] sm:text-3xl">
              {text.title}
            </h1>

            <p className="mt-1 max-w-3xl text-sm leading-relaxed text-slate-600">
              {text.description}
            </p>
          </div>

          <div className="flex flex-wrap items-end gap-2">
            {user.is_platform_admin && (
              <label className="grid min-w-48 gap-1 text-xs font-bold text-slate-700">
                <span>{text.center}</span>

                <select
                  className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100"
                  value={centerSlug}
                  onChange={(event) => changeCenter(event.target.value)}
                >
                  <option value="">{text.selectCenter}</option>

                  {centerOptions.map((center) => (
                    <option key={center.id} value={center.slug}>
                      {center.name}
                    </option>
                  ))}
                </select>
              </label>
            )}

            <Link
              href={`/admin/timetable/manage?center=${encodeURIComponent(centerSlug)}`}
              className="inline-flex min-h-10 items-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white hover:bg-[#123b64] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
            >
              {text.manageSchedules}
            </Link>
          </div>
        </header>

        {/* Filters */}
        <section className="grid min-w-0 gap-3 rounded-2xl border border-slate-200 bg-white p-4 xl:flex xl:flex-wrap xl:items-end">
          <div
            className="flex min-w-0 flex-wrap gap-2"
            role="group"
            aria-label={text.title}
          >
            {(["all", "group", "teachers"] as const).map(
              (value) => (
                <button
                  key={value}
                  type="button"
                  aria-pressed={mode === value}
                  onClick={() => {
                    setSelectedEvent(null);
                    setMode(value);
                  }}
                  className={`min-h-10 rounded-lg px-3 text-sm font-bold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] ${
                    mode === value
                      ? "bg-[#092443] text-white shadow-sm"
                      : "border border-slate-200 bg-white text-slate-700 hover:bg-slate-50"
                  }`}
                >
                  {text[value]}
                </button>
              ),
            )}
          </div>

          {mode === "group" && (
            <>
              <label className="grid min-w-0 gap-1 text-xs font-bold text-slate-700 xl:min-w-48">
                <span>{text.course}</span>

                <select
                  className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600"
                  value={courseId}
                  onChange={(event) => {
                    setSelectedEvent(null);
                    setCourseId(event.target.value);
                    setCohortId("");
                  }}
                >
                  <option value="">
                    {text.chooseCourse}
                  </option>

                  {data?.filters.courses.map((course) => (
                    <option
                      key={course.id}
                      value={course.id}
                    >
                      {course.title}
                    </option>
                  ))}
                </select>
              </label>

              <label className="grid min-w-0 gap-1 text-xs font-bold text-slate-700 xl:min-w-48">
                <span>{text.groupLabel}</span>

                <select
                  className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600 disabled:bg-slate-50"
                  value={cohortId}
                  disabled={!courseId}
                  onChange={(event) => {
                    setSelectedEvent(null);
                    setCohortId(event.target.value);
                  }}
                >
                  <option value="">
                    {text.chooseGroup}
                  </option>

                  {cohorts.map((cohort) => (
                    <option
                      key={cohort.id}
                      value={cohort.id}
                    >
                      {cohort.code
                        ? `${cohort.code} · `
                        : ""}
                      {cohort.name}
                    </option>
                  ))}
                </select>
              </label>
            </>
          )}

          {mode === "teachers" && (
            <label className="grid min-w-0 gap-1 text-xs font-bold text-slate-700 xl:min-w-48">
              <span>{text.teacher}</span>

              <select
                className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600"
                value={teacherId}
                onChange={(event) => {
                  setSelectedEvent(null);
                  setTeacherId(event.target.value);
                }}
              >
                <option value="">
                  {text.allTeachers}
                </option>

                {data?.filters.teachers.map((teacher) => (
                  <option
                    key={teacher.id}
                    value={teacher.id}
                  >
                    {teacher.name}
                  </option>
                ))}
              </select>
            </label>
          )}
        </section>

        {/* Timetable */}
        <section className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
          <div className="mb-4 flex min-w-0 items-center justify-between gap-2">
            <button
              type="button"
              disabled={loading || !weekDate}
              onClick={() => changeWeek(-1)}
              className="min-h-10 shrink-0 rounded-lg border border-slate-200 px-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50 disabled:opacity-40"
              aria-label={text.previous}
            >
              <span aria-hidden="true">‹</span>

              <span className="ms-1 hidden sm:inline">
                {text.previous}
              </span>
            </button>

            <div className="min-w-0 text-center">
              <h2 className="break-words text-sm font-black text-[#092443] sm:text-base">
                {days.length
                  ? `${formatDate(days[0], locale, {
                      day: "numeric",
                      month: "short",
                    })} – ${formatDate(days[6], locale, {
                      day: "numeric",
                      month: "short",
                      year: "numeric",
                    })}`
                  : text.loading}
              </h2>

              {data && (
                <p className="mt-0.5 text-[10px] text-slate-500 sm:text-xs">
                  {text.timezone}: {data.center.timezone}
                </p>
              )}
            </div>

            <div className="flex shrink-0 gap-2">
              <button
                type="button"
                disabled={loading || !weekDate}
                onClick={goToToday}
                className="hidden min-h-10 rounded-lg border border-slate-200 px-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50 disabled:opacity-40 sm:block"
              >
                {text.today}
              </button>

              <button
                type="button"
                disabled={loading || !weekDate}
                onClick={() => changeWeek(1)}
                className="min-h-10 shrink-0 rounded-lg border border-slate-200 px-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50 disabled:opacity-40"
                aria-label={text.next}
              >
                <span className="hidden sm:inline">
                  {text.next}{" "}
                </span>

                <span aria-hidden="true">›</span>
              </button>
            </div>
          </div>

          {!centerSlug || !canManageCenter ? (
            <p className="rounded-xl bg-slate-50 p-8 text-center text-sm text-slate-500">
              {text.noCenter}
            </p>
          ) : error ? (
            <div
              role="alert"
              className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"
            >
              <p>{error}</p>

              <button
                type="button"
                onClick={() =>
                  setRetryCount((value: number) => value + 1)
                }
                className="mt-2 font-bold underline"
              >
                {text.retry}
              </button>
            </div>
          ) : loading || !data ? (
            <p
              role="status"
              className="rounded-xl bg-slate-50 p-8 text-center text-sm text-slate-500"
            >
              {text.loading}
            </p>
          ) : mode === "group" &&
            (!courseId || !cohortId) ? (
            <p className="rounded-xl bg-slate-50 p-8 text-center text-sm text-slate-500">
              {courseId && cohorts.length === 0
                ? text.noGroups
                : text.chooseGroup}
            </p>
          ) : data.events.length === 0 ? (
            <p className="rounded-xl bg-slate-50 p-8 text-center text-sm text-slate-500">
              {text.empty}
            </p>
          ) : (
            <>
              {/* Statistics */}
              <div className="mb-4 grid grid-cols-3 gap-2 sm:gap-3">
                <div className="rounded-xl bg-slate-50 p-3">
                  <p className="text-[10px] font-semibold text-slate-500 sm:text-xs">
                    {text.sessions}
                  </p>

                  <p className="mt-1 text-xl font-black tabular-nums text-[#092443]">
                    {data.events.length}
                  </p>
                </div>

                <div className="rounded-xl bg-slate-50 p-3">
                  <p className="text-[10px] font-semibold text-slate-500 sm:text-xs">
                    {text.groupsCount}
                  </p>

                  <p className="mt-1 text-xl font-black tabular-nums text-[#092443]">
                    {groupCount}
                  </p>
                </div>

                <div className="rounded-xl bg-slate-50 p-3">
                  <p className="text-[10px] font-semibold text-slate-500 sm:text-xs">
                    {text.teachersCount}
                  </p>

                  <p className="mt-1 text-xl font-black tabular-nums text-[#092443]">
                    {teacherCount}
                  </p>
                </div>
              </div>

              {/* Group colour legend */}
              <div className="mb-4 rounded-xl border border-slate-100 p-3">
                <p className="mb-2 text-[10px] font-extrabold uppercase tracking-wide text-slate-500">
                  {text.groupColors}
                </p>

                <div className="flex flex-wrap gap-x-4 gap-y-2">
                  {groupLegend.map((group) => (
                    <div
                      key={group.id}
                      className="flex min-w-0 items-center gap-1.5"
                    >
                      <span
                        className="h-2.5 w-2.5 shrink-0 rounded-sm"
                        style={{
                          backgroundColor: group.color.accent,
                        }}
                      />

                      <span className="max-w-48 break-words text-[10px] font-medium text-slate-600">
                        {group.label}
                      </span>
                    </div>
                  ))}
                </div>
              </div>

              {/* Small screens: choose a day, keep the time axis */}
              <div
                className="mb-3 flex gap-1 overflow-x-auto pb-1 xl:hidden"
                role="group"
                aria-label={text.selectDay}
              >
                {days.map((day) => {
                  const active =
                    selectedDayInWeek === day;

                  const eventCount =
                    dayLayouts[day]?.items.length ?? 0;

                  return (
                    <button
                      key={day}
                      type="button"
                      aria-pressed={active}
                      onClick={() => setSelectedDay(day)}
                      className={`min-w-[76px] shrink-0 rounded-lg border px-2 py-2 text-center transition ${
                        active
                          ? "border-[#092443] bg-[#092443] text-white"
                          : "border-slate-200 bg-white text-slate-700 hover:bg-slate-50"
                      }`}
                    >
                      <span className="block text-[10px] font-bold uppercase">
                        {formatDate(day, locale, {
                          weekday: "short",
                        })}
                      </span>

                      <span className="mt-0.5 block text-sm font-black tabular-nums">
                        {formatDate(day, locale, {
                          day: "numeric",
                        })}
                      </span>

                      <span
                        className={`mt-0.5 block text-[9px] ${
                          active
                            ? "text-slate-200"
                            : "text-slate-500"
                        }`}
                      >
                        {eventCount}{" "}
                        {text.sessions.toLowerCase()}
                      </span>
                    </button>
                  );
                })}
              </div>

              {/* Daily time grid */}
              <div className="xl:hidden">
                <TimetableGrid
                  days={
                    selectedDayInWeek
                      ? [selectedDayInWeek]
                      : []
                  }
                  layouts={dayLayouts}
                  bounds={gridBounds}
                  timezone={data.center.timezone}
                  locale={locale}
                  text={text}
                  onOpenEvent={openEvent}
                />
              </div>

              {/* Full weekly time grid */}
              <div className="hidden xl:block">
                <TimetableGrid
                  days={days}
                  layouts={dayLayouts}
                  bounds={gridBounds}
                  timezone={data.center.timezone}
                  locale={locale}
                  text={text}
                  onOpenEvent={openEvent}
                />
              </div>
            </>
          )}
        </section>

        {/* Complete lesson details */}
        {selectedEvent && (
          <div
            className="fixed inset-0 z-[100] flex justify-end bg-slate-950/45"
            onMouseDown={(event) => {
              if (event.target === event.currentTarget) {
                setSelectedEvent(null);
              }
            }}
          >
            <section
              role="dialog"
              aria-modal="true"
              aria-labelledby="timetable-event-title"
              className="h-full w-full max-w-lg overflow-y-auto border-s border-slate-200 bg-white p-5 shadow-2xl sm:p-6"
            >
              <header className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="text-[10px] font-extrabold uppercase tracking-[0.15em] text-teal-700">
                    {text.details}
                  </p>

                  <h2
                    id="timetable-event-title"
                    className="mt-1 break-words text-xl font-black text-[#092443]"
                  >
                    {selectedEvent.course_title}
                  </h2>
                </div>

                <button
                  type="button"
                  autoFocus
                  onClick={() => setSelectedEvent(null)}
                  aria-label={text.close}
                  className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-xl text-slate-600 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                >
                  ×
                </button>
              </header>

              <div
                className="mt-5 rounded-xl border p-3"
                style={{
                  backgroundColor: colorForGroup(
                    selectedEvent.cohort_id,
                  ).background,

                  borderColor: colorForGroup(
                    selectedEvent.cohort_id,
                  ).border,

                  borderInlineStartWidth: 4,

                  borderInlineStartColor: colorForGroup(
                    selectedEvent.cohort_id,
                  ).accent,
                }}
              >
                <p
                  className="break-words text-sm font-extrabold"
                  style={{
                    color: colorForGroup(
                      selectedEvent.cohort_id,
                    ).text,
                  }}
                >
                  {groupLabel(selectedEvent)}
                </p>
              </div>

              <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <DetailRow
                  label={text.date}
                  value={formatDate(
                    selectedEvent.date,
                    locale,
                    {
                      weekday: "long",
                      day: "numeric",
                      month: "long",
                      year: "numeric",
                    },
                  )}
                />

                <DetailRow
                  label={text.time}
                  value={`${selectedEvent.start_time} – ${selectedEvent.end_time}`}
                />

                <DetailRow
                  label={text.duration}
                  value={durationLabel(
                    minuteOfDay(selectedEvent.end_time) -
                      minuteOfDay(selectedEvent.start_time),
                  )}
                />

                <DetailRow
                  label={text.delivery}
                  value={
                    selectedEvent.delivery_mode === "online"
                      ? text.online
                      : text.inPerson
                  }
                />

                <DetailRow
                  label={text.room}
                  value={
                    selectedEvent.delivery_mode === "online"
                      ? text.online
                      : selectedEvent.location ||
                        text.roomUnassigned
                  }
                />

                <DetailRow
                  label={text.timezone}
                  value={
                    selectedEvent.timezone ||
                    data?.center.timezone ||
                    "—"
                  }
                />

                <div className="sm:col-span-2">
                  <DetailRow
                    label={text.assignedTeachers}
                    value={
                      selectedEvent.teachers
                        .map(
                          (teacher) =>
                            teacher.name || text.noTeacher,
                        )
                        .join(", ") || text.noTeacher
                    }
                  />
                </div>

                {selectedEvent.delivery_mode ===
                  "in_person" &&
                  !selectedEvent.location && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-relaxed text-amber-900 sm:col-span-2">
                      {text.noLocation}
                    </p>
                  )}
              </div>

              <button
                type="button"
                onClick={() => setSelectedEvent(null)}
                className="mt-6 min-h-11 w-full rounded-xl bg-[#092443] px-4 text-sm font-bold text-white transition hover:bg-[#153c64] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
              >
                {text.close}
              </button>
            </section>
          </div>
        )}
      </main>
    </DashboardLayout>
  );
}
