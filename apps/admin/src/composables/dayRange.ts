import { useIntervalFn, useNow } from "@vueuse/core";
import { computed, type Ref, ref } from "vue";
import { presetRange, warsawToday } from "@/reports/salesRange";

/** The first and the last day the API takes in a range of days of a list. */
export const FIRST_DAY = "2000-01-01";
export const LAST_DAY = "2999-12-31";

export const RANGE_ERROR = "Data „Do” nie może być wcześniejsza niż data „Od”.";

/** The day as `YYYY-MM-DD` when it is a date of 2000 to 2999 (the API takes no other), otherwise null. */
export function validDay(text: string): string | null {
  const match = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(text);
  if (match === null) {
    return null;
  }
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const date = new Date(Date.UTC(year, month - 1, day));
  const real = date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
  return real && year >= 2000 && year <= 2999 ? text : null;
}

/**
 * The two date fields of a range of days of a list („Od”, „Do”) next to the days applied in the address: what was
 * chosen, also an end before the start that is not applied (and says why). `applied` reads the days of the address.
 */
export function useDayRangeFields(applied: () => { from: string | null; to: string | null }) {
  const fromField: Ref<string> = ref(applied().from ?? "");
  const toField: Ref<string> = ref(applied().to ?? "");

  /**
   * The day a field stands for: none when it is empty, the day when it is one, and what is applied now while it holds
   * something that is no day the API takes. Chrome passes through such values while a year is typed (0002, 0020, 0202,
   * then 2026), and each of them must neither clear the day nor ask for a list.
   */
  const dayOf = (field: string, day: string | null) => (field === "" ? null : (validDay(field) ?? day));

  /** The days the fields stand for: what would be applied, and what the range is checked and the fields are bounded by. */
  const fromDay = computed(() => dayOf(fromField.value, applied().from));
  const toDay = computed(() => dayOf(toField.value, applied().to));

  const rangeError = computed(() => (fromDay.value !== null && toDay.value !== null && fromDay.value > toDay.value ? RANGE_ERROR : null));

  /** `min` and `max` of the fields: the years the API takes, and the other end of the range. */
  const dayBounds = computed(() => ({
    fromMin: FIRST_DAY,
    fromMax: toDay.value ?? LAST_DAY,
    toMin: fromDay.value ?? FIRST_DAY,
    toMax: LAST_DAY,
  }));

  /** The address changed from outside: its days are the new truth for the fields. */
  function sync(): void {
    fromField.value = applied().from ?? "";
    toField.value = applied().to ?? "";
  }

  return { fromField, toField, fromDay, toDay, rangeError, dayBounds, sync };
}

/** The ranges of the select „Data” of a list: days counted from today on the Polish clock; „custom” shows the fields „Od” and „Do”. */
export const DAY_PRESETS = [
  { value: "today", label: "Dziś" },
  { value: "7d", label: "Ostatnie 7 dni" },
  { value: "30d", label: "Ostatnie 30 dni" },
  { value: "year", label: "Ten rok" },
] as const;
export type DayPreset = (typeof DAY_PRESETS)[number]["value"] | "custom" | "all";

/**
 * The select „Data” over the fields of a range (`useDayRangeFields`): the preset whose days the address has, an own range
 * or every day. A preset sets its days in the fields and `apply` applies them, „all” drops them, „custom” keeps them and
 * shows the fields; `customRange` is reset by the list when the address has no days any more.
 */
export function useDayPreset(days: ReturnType<typeof useDayRangeFields>, applied: () => { from: string | null; to: string | null }, apply: () => void) {
  // „Własny zakres” chosen while no day is set yet: the fields show before a day is in the address.
  const customRange = ref(false);
  // The clock, read again every minute: after midnight the days of „Dziś” are yesterday and the select says so.
  const now = useNow({ scheduler: (tick) => useIntervalFn(tick, 60_000) });

  const dayPreset = computed<DayPreset>(() => {
    const { from, to } = applied();
    if (from === null && to === null) {
      return customRange.value ? "custom" : "all";
    }
    const today = warsawToday(now.value);
    const preset = DAY_PRESETS.find(({ value }) => {
      const range = presetRange(value, today);
      return range.from === from && range.to === to;
    });
    return customRange.value || preset === undefined ? "custom" : preset.value;
  });

  function selectDayPreset(selected: DayPreset): void {
    customRange.value = selected === "custom";
    if (selected === "custom") {
      return;
    }
    const range = selected === "all" ? { from: null, to: null } : presetRange(selected, warsawToday());
    days.fromField.value = range.from ?? "";
    days.toField.value = range.to ?? "";
    apply();
  }

  return { customRange, dayPreset, selectDayPreset };
}
