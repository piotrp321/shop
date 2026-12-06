import Link from "next/link";
import { X } from "lucide-react";
import { clearedFilters, listingHref, type ListingState } from "./listing-query";

/**
 * A pair `<name>:<value>` of an axis or a parameter (the name has no colon, so the first one splits) as „Kolor: czarny”.
 */
function optionLabel(option: string): string {
  const colon = option.indexOf(":");
  return colon < 0 ? option : `${option.slice(0, colon)}: ${option.slice(colon + 1)}`;
}

/**
 * The filters in force as links that remove one filter each, and „Wyczyść filtry” that removes them all but keeps the
 * phrase and the sort. Plain links, so they work without JavaScript. `categoryName` is the name of the category of a
 * search (`state.category` is its slug path).
 */
export function ActiveFilters({ basePath, state, categoryName }: { basePath: string; state: ListingState; categoryName?: string }) {
  // `key` tells apart chips of one label: an axis and a parameter can share a name and a value.
  const chips: { key: string; label: string; href: string }[] = [];
  const brands = state.brands ?? [];
  const parameters = state.parameters ?? [];
  state.options.forEach((option) => {
    chips.push({ key: `o:${option}`, label: optionLabel(option), href: listingHref(basePath, state, { options: state.options.filter((other) => other !== option) }) });
  });
  brands.forEach((brand) => {
    chips.push({ key: `marka:${brand}`, label: `Marka: ${brand}`, href: listingHref(basePath, state, { brands: brands.filter((other) => other !== brand) }) });
  });
  parameters.forEach((parameter) => {
    chips.push({ key: `p:${parameter}`, label: optionLabel(parameter), href: listingHref(basePath, state, { parameters: parameters.filter((other) => other !== parameter) }) });
  });
  if (state.priceFrom !== undefined) chips.push({ key: "cena-od", label: `Cena od ${state.priceFrom} zł`, href: listingHref(basePath, state, { priceFrom: undefined }) });
  if (state.priceTo !== undefined) chips.push({ key: "cena-do", label: `Cena do ${state.priceTo} zł`, href: listingHref(basePath, state, { priceTo: undefined }) });
  if (state.available !== undefined) chips.push({ key: "dostepne", label: "Tylko dostępne", href: listingHref(basePath, state, { available: undefined }) });
  if (state.category !== undefined) chips.push({ key: "kategoria", label: `Kategoria: ${categoryName ?? state.category}`, href: listingHref(basePath, state, { category: undefined }) });

  if (chips.length === 0) return null;
  return (
    <div className="flex flex-wrap items-center gap-x-3.5 gap-y-2">
      <ul aria-label="Aktywne filtry" className="flex flex-wrap items-center gap-2">
        {chips.map((chip) => (
          <li key={chip.key}>
            <Link
              href={chip.href}
              prefetch={false}
              aria-label={`Usuń filtr: ${chip.label}`}
              className="inline-flex min-h-9 items-center gap-2 rounded-md border border-input bg-card px-3 text-sm hover:bg-muted"
            >
              {chip.label}
              <X aria-hidden="true" className="size-3.5" />
            </Link>
          </li>
        ))}
      </ul>
      <Link href={listingHref(basePath, clearedFilters(state))} prefetch={false} className="inline-block py-1.5 text-sm underline underline-offset-4">
        Wyczyść filtry
      </Link>
    </div>
  );
}
