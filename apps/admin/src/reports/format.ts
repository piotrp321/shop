import type { SalesReport } from "./useSalesReport";
import { formatMoney } from "@/prices/format";

export type Granularity = SalesReport["granularity"];
export type ChartMetric = "gross" | "net" | "orderCount" | "quantity";

export const CHART_METRICS: { value: ChartMetric; label: string }[] = [
  { value: "gross", label: "Brutto" },
  { value: "net", label: "Netto" },
  { value: "orderCount", label: "Zamówienia" },
  { value: "quantity", label: "Sztuki" },
];

export const isMoneyMetric = (metric: ChartMetric): boolean => metric === "gross" || metric === "net";

const countFormatter = new Intl.NumberFormat("pl-PL");
const compactCount = new Intl.NumberFormat("pl-PL", { notation: "compact", maximumFractionDigits: 1 });
const compactMoney = new Map<string, Intl.NumberFormat>();
const changeFormatter = new Intl.NumberFormat("pl-PL", { style: "percent", maximumFractionDigits: 1, signDisplay: "exceptZero" });

export function formatCount(value: number): string {
  return countFormatter.format(value);
}

/** A value of a metric of the chart: an amount from grosze or a count. */
export function formatMetric(metric: ChartMetric, value: number, currency: string): string {
  return isMoneyMetric(metric) ? formatMoney(value, currency) : formatCount(value);
}

/** A short value for the axis of the chart („12 tys. zł”). */
export function formatAxis(metric: ChartMetric, value: number, currency: string): string {
  if (!isMoneyMetric(metric)) {
    return compactCount.format(value);
  }
  let formatter = compactMoney.get(currency);
  if (formatter === undefined) {
    formatter = new Intl.NumberFormat("pl-PL", { style: "currency", currency, notation: "compact", maximumFractionDigits: 1 });
    compactMoney.set(currency, formatter);
  }
  return formatter.format(value / 100);
}

/** A change from the API in basis points as „+12,5%”. */
export function formatChange(basisPoints: number): string {
  return changeFormatter.format(basisPoints / 10000);
}

// Poland is the only market: every moment is shown on the Polish clock, whatever the browser says.
const zone = { timeZone: "Europe/Warsaw" } as const;
const hourTick = new Intl.DateTimeFormat("pl-PL", { ...zone, hour: "2-digit", minute: "2-digit", hourCycle: "h23" });
const dayTick = new Intl.DateTimeFormat("pl-PL", { ...zone, day: "2-digit", month: "2-digit" });
const monthTick = new Intl.DateTimeFormat("pl-PL", { ...zone, month: "short", year: "numeric" });
const hourFull = new Intl.DateTimeFormat("pl-PL", { ...zone, day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit", hourCycle: "h23" });
const dayFull = new Intl.DateTimeFormat("pl-PL", { ...zone, weekday: "short", day: "2-digit", month: "2-digit", year: "numeric" });
const monthFull = new Intl.DateTimeFormat("pl-PL", { ...zone, month: "long", year: "numeric" });
const dateFull = new Intl.DateTimeFormat("pl-PL", { ...zone, day: "2-digit", month: "2-digit", year: "numeric" });

/** The label of a bucket on the axis. */
export function bucketTick(start: string, granularity: Granularity): string {
  const date = new Date(start);
  switch (granularity) {
    case "hour":
      return hourTick.format(date);
    case "day":
    case "week":
      return dayTick.format(date);
    case "month":
      return monthTick.format(date);
  }
}

/** The full name of a bucket, for the tooltip and the table of the chart. */
export function bucketLabel(start: string, granularity: Granularity): string {
  const date = new Date(start);
  switch (granularity) {
    case "hour":
      return hourFull.format(date);
    case "day":
      return dayFull.format(date);
    case "week":
      return `tydzień od ${dateFull.format(date)}`;
    case "month":
      return monthFull.format(date);
  }
}

/** A day of the calendar (`YYYY-MM-DD`) as „11.12.2026”. */
export function formatDay(day: string): string {
  const [year, month, date] = day.split("-");
  return `${date}.${month}.${year}`;
}

export function formatDayRange(from: string, to: string): string {
  return from === to ? formatDay(from) : `${formatDay(from)} – ${formatDay(to)}`;
}
