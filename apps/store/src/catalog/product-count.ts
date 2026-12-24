import { formatCount } from "@/reviews/format";

/**
 * The number of products with the Polish grouping and the Polish form of "produkt": 1 produkt, 2-4 produkty (also
 * 22-24, 32-34, ...), and produktów for the rest, including 12-14; 1310992 is „1 310 992 produkty”.
 */
export function formatProductCount(count: number): string {
  const lastDigit = count % 10;
  const lastTwoDigits = count % 100;
  if (count === 1) return "1 produkt";
  if (lastDigit >= 2 && lastDigit <= 4 && !(lastTwoDigits >= 12 && lastTwoDigits <= 14)) return `${formatCount(count)} produkty`;
  return `${formatCount(count)} produktów`;
}
