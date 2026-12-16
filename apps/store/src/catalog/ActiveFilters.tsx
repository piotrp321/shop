import Link from "next/link";
import { X } from "lucide-react";
import { splitParameterToken } from "./catalog-href";
import { clearedFilters, listingHref, type ListingState } from "./listing-query";

/** An option `<axis>:<value>` or a parameter `<name>:<value>` (neither name has a colon, so the first one splits) as „Kolor: czarne”. */
function optionLabel(option: string): string {
  const { name, value } = splitParameterToken(option);
  return option.includes(":") ? `${name}: ${value}` : option;
}

/** The number of filters in force, the badge of „Filtry” on narrow screens. */
export function activeFilterCount(state: ListingState): number {
  return state.options.length + state.brands.length + state.parameters.length + [state.priceFrom, state.priceTo, state.available, state.category].filter((value) => value !== undefined).length;
}

/**
 * The filters in force as links that remove one filter each, and „Wyczyść filtry” that removes them all but keeps the
 * phrase and the sort. Plain links, so they work without JavaScript. `categoryName` is the name of the category of a
 * search (`state.category` is its slug path).
 */
export function ActiveFilters({ basePath, state, categoryName }: { basePath: string; state: ListingState; categoryName?: string }) {
  const chips: { label: string; href: string }[] = [];
  state.options.forEach((option) => {
    chips.push({ label: optionLabel(option), href: listingHref(basePath, state, { options: state.options.filter((other) => other !== option) }) });
  });
  state.brands.forEach((brand) => {
    chips.push({ label: `Marka: ${brand}`, href: listingHref(basePath, state, { brands: state.brands.filter((other) => other !== brand) }) });
  });
  state.parameters.forEach((parameter) => {
    chips.push({ label: optionLabel(parameter), href: listingHref(basePath, state, { parameters: state.parameters.filter((other) => other !== parameter) }) });
  });
  if (state.priceFrom !== undefined) chips.push({ label: `Cena od ${state.priceFrom} zł`, href: listingHref(basePath, state, { priceFrom: undefined }) });
  if (state.priceTo !== undefined) chips.push({ label: `Cena do ${state.priceTo} zł`, href: listingHref(basePath, state, { priceTo: undefined }) });
  if (state.available !== undefined) chips.push({ label: "Tylko dostępne", href: listingHref(basePath, state, { available: undefined }) });
  if (state.category !== undefined) chips.push({ label: `Kategoria: ${categoryName ?? state.category}`, href: listingHref(basePath, state, { category: undefined }) });

  if (chips.length === 0) return null;
  return (
    <div className="mt-5 flex flex-wrap items-center gap-2">
      <ul aria-label="Aktywne filtry" className="flex flex-wrap items-center gap-2">
        {chips.map((chip) => (
          <li key={chip.href}>
            <Link
              href={chip.href}
              prefetch={false}
              aria-label={`Usuń filtr: ${chip.label}`}
              className="group/chip inline-flex min-h-7 items-center gap-1 rounded-full border border-chip-border bg-chip py-1 pr-1.5 pl-2.5 text-sm leading-[1.2] font-medium text-chip-foreground"
            >
              {chip.label}
              <span aria-hidden="true" className="grid size-4.5 place-items-center rounded-full group-hover/chip:bg-chip-foreground group-hover/chip:text-card">
                <X className="size-3" />
              </span>
            </Link>
          </li>
        ))}
      </ul>
      <Link href={listingHref(basePath, clearedFilters(state))} prefetch={false} className="ml-1 inline-flex min-h-6.5 items-center text-base font-semibold text-foreground underline decoration-border underline-offset-4 hover:decoration-foreground">
        Wyczyść filtry
      </Link>
    </div>
  );
}
