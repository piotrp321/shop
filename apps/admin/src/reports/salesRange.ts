import type { LocationQuery } from "vue-router";

/** The ranges of the sales report (docs/features/sales-reports/spec.md, D1); `custom` takes `from` and `to` from the address. */
export const RANGE_PRESETS = ["today", "yesterday", "7d", "30d", "month", "previous-month", "year", "custom"] as const;
export type RangePreset = (typeof RANGE_PRESETS)[number];

export const DEFAULT_PRESET = "30d" satisfies RangePreset;

export const PRESET_LABELS: Record<RangePreset, string> = {
  today: "Dzisiaj",
  yesterday: "Wczoraj",
  "7d": "Ostatnie 7 dni",
  "30d": "Ostatnie 30 dni",
  month: "Bieżący miesiąc",
  "previous-month": "Poprzedni miesiąc",
  year: "Bieżący rok",
  custom: "Własny zakres",
};

/** Days of the calendar as `YYYY-MM-DD`, both included. */
export interface DayRange {
  from: string;
  to: string;
}

export interface RangeChoice extends DayRange {
  preset: RangePreset;
}

const DAY = /^\d{4}-\d{2}-\d{2}$/;
// en-CA writes a date as YYYY-MM-DD; Poland is the only market, so „today” is the day of the Polish clock.
const warsawDay = new Intl.DateTimeFormat("en-CA", { timeZone: "Europe/Warsaw", year: "numeric", month: "2-digit", day: "2-digit" });

/** The day of the Polish clock at the moment `now`. */
export function warsawToday(now: Date = new Date()): string {
  return warsawDay.format(now);
}

/** Whether the text is a day of the calendar (`2026-02-30` is not). */
export function isDay(text: string): boolean {
  if (!DAY.test(text)) {
    return false;
  }
  const date = new Date(`${text}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === text;
}

/** Calendar arithmetic on a day: the dates are read and written in UTC, so no clock change moves them. */
function shift(day: string, change: (date: Date) => void): string {
  const date = new Date(`${day}T00:00:00Z`);
  change(date);
  return date.toISOString().slice(0, 10);
}

function plusDays(day: string, days: number): string {
  return shift(day, (date) => date.setUTCDate(date.getUTCDate() + days));
}

/** The days of a preset counted from `today`; the ranges that end today include it. */
export function presetRange(preset: Exclude<RangePreset, "custom">, today: string): DayRange {
  switch (preset) {
    case "today":
      return { from: today, to: today };
    case "yesterday": {
      const yesterday = plusDays(today, -1);
      return { from: yesterday, to: yesterday };
    }
    case "7d":
      return { from: plusDays(today, -6), to: today };
    case "30d":
      return { from: plusDays(today, -29), to: today };
    case "month":
      return { from: `${today.slice(0, 8)}01`, to: today };
    case "previous-month": {
      const firstOfMonth = `${today.slice(0, 8)}01`;
      const last = plusDays(firstOfMonth, -1);
      return { from: `${last.slice(0, 8)}01`, to: last };
    }
    case "year":
      return { from: `${today.slice(0, 4)}-01-01`, to: today };
  }
}

const isPreset = (value: unknown): value is RangePreset => typeof value === "string" && (RANGE_PRESETS as readonly string[]).includes(value);

/**
 * The range of the address: `?range=<preset>`, or `?from=&to=` for an own range. Without both days of an own range,
 * or with an unknown preset, the default range. The days of an own range go to the API as they are: it says what is
 * wrong with them.
 */
export function rangeFromQuery(query: LocationQuery, today: string): RangeChoice {
  const from = query.from;
  const to = query.to;
  if (typeof from === "string" && typeof to === "string" && from !== "" && to !== "") {
    return { preset: "custom", from, to };
  }
  const asked = query.range;
  const preset: Exclude<RangePreset, "custom"> = isPreset(asked) && asked !== "custom" ? asked : DEFAULT_PRESET;
  return { preset, ...presetRange(preset, today) };
}

/** The address of a choice: nothing for the default range, the preset, or the days of an own range. */
export function queryOfRange(choice: RangeChoice): Record<string, string> {
  if (choice.preset === "custom") {
    return { from: choice.from, to: choice.to };
  }
  return choice.preset === DEFAULT_PRESET ? {} : { range: choice.preset };
}
