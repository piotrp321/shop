import { computed, type Ref, ref } from "vue";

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
