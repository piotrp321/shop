const moneyFormatters = new Map<string, Intl.NumberFormat>();
const rateFormatter = new Intl.NumberFormat("pl-PL", { style: "percent", maximumFractionDigits: 2 });

/**
 * Shows an amount from the API. `amount` is in grosze (an integer); the division by 100 only turns it into the unit
 * `Intl` formats, no amount is ever computed here.
 */
export function formatMoney(amount: number, currency: string): string {
  let formatter = moneyFormatters.get(currency);
  if (formatter === undefined) {
    formatter = new Intl.NumberFormat("pl-PL", { style: "currency", currency });
    moneyFormatters.set(currency, formatter);
  }
  return formatter.format(amount / 100);
}

/**
 * Shows the price range of a product from the API (both ends in grosze): „199,00 zł”, or „199,00–249,00 zł” when the
 * ends differ (`Intl` writes the currency once).
 */
export function formatMoneyRange(from: number, to: number, currency: string): string {
  if (from === to) {
    return formatMoney(from, currency);
  }
  formatMoney(0, currency);
  return moneyFormatters.get(currency)!.formatRange(from / 100, to / 100);
}

/** Shows a VAT rate from the API, given in basis points (2300 is 23%). */
export function formatRate(basisPoints: number): string {
  return rateFormatter.format(basisPoints / 10000);
}

// Poland is the only market, so times are shown in Polish time whatever the time zone of the browser.
const dateTimeFormatter = new Intl.DateTimeFormat("pl-PL", {
  timeZone: "Europe/Warsaw",
  day: "2-digit",
  month: "2-digit",
  year: "numeric",
  hour: "2-digit",
  minute: "2-digit",
  second: "2-digit",
  hourCycle: "h23",
});

/** Shows a moment from the API (RFC 3339) in Polish time; a value that is not a moment is shown as it came. */
export function formatDateTime(moment: string): string {
  const date = new Date(moment);
  return Number.isNaN(date.getTime()) ? moment : dateTimeFormatter.format(date);
}

const dateFormatter = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", day: "2-digit", month: "2-digit", year: "numeric" });
const timeFormatter = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", hour: "2-digit", minute: "2-digit", hourCycle: "h23" });

/** The day of a moment from the API in Polish time, for a cell that shows the day and the time on two lines. */
export function formatDate(moment: string): string {
  const date = new Date(moment);
  return Number.isNaN(date.getTime()) ? moment : dateFormatter.format(date);
}

/** The hour and the minute of a moment from the API in Polish time; empty for a value that is not a moment. */
export function formatTime(moment: string): string {
  const date = new Date(moment);
  return Number.isNaN(date.getTime()) ? "" : timeFormatter.format(date);
}

/** A moment as one line without the seconds („11.11.2026, 00:00”), for a text that holds a period. */
export function formatMinute(moment: string): string {
  const time = formatTime(moment);
  return time === "" ? moment : `${formatDate(moment)}, ${time}`;
}

const sourceLabels: Record<string, string> = {
  staff: "Pracownik",
  seed: "Dane demo",
  tax_reconciliation: "Uzgodnienie podatkowe",
};

/** Names what made a price change; a source the panel does not know is shown as the API sent it. */
export function sourceLabel(source: string): string {
  return sourceLabels[source] ?? source;
}
