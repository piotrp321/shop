import { parseGross } from "@/prices/parseGross";

/** Grosze as the text of a field in złoty („199” or „199,50”), on integers. */
export function groszeText(grosze: number): string {
  const whole = Math.floor(grosze / 100);
  const fraction = grosze % 100;
  return fraction === 0 ? String(whole) : `${whole},${String(fraction).padStart(2, "0")}`;
}

export type PriceRange = { min: number | null; max: number | null };

export type PriceRangeInput = { ok: true; range: PriceRange } | { ok: false; message: string };

function bound(text: string, name: string): { ok: true; grosze: number | null } | { ok: false; message: string } {
  if (text.trim() === "") {
    return { ok: true, grosze: null };
  }
  const parsed = parseGross(text);
  return parsed.ok ? { ok: true, grosze: parsed.grosze } : { ok: false, message: `Cena ${name}: ${parsed.message}` };
}

/** The two fields of the price filter as grosze: each is empty or an amount, and „od” is not above „do”. */
export function parsePriceRange(from: string, to: string): PriceRangeInput {
  const min = bound(from, "od");
  if (!min.ok) {
    return min;
  }
  const max = bound(to, "do");
  if (!max.ok) {
    return max;
  }
  if (min.grosze !== null && max.grosze !== null && min.grosze > max.grosze) {
    return { ok: false, message: "Cena „od” nie może być wyższa niż cena „do”." };
  }
  return { ok: true, range: { min: min.grosze, max: max.grosze } };
}
