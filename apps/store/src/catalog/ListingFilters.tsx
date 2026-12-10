"use client";

import Link from "next/link";
import { type ComponentProps, type FocusEvent, type FormEvent, type KeyboardEvent, useRef, useState } from "react";
import { CheckIcon, MinusIcon, PlusIcon, SlidersHorizontal } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { formatPrice } from "./format-price";
import { useListing } from "./listing-context";
import { categoryFacetHref, type ListingMode, type ProductFacets, toggleOption } from "./listing-query";
import { FILTER_FORM_ID } from "./SortSelect";

// Prices are in PLN: the facet has the amounts in grosze and no currency.
const CURRENCY = "PLN";

// The native checkbox keeps the filter working without JavaScript; its mark takes the primary of the template.
const optionClass = "group/option flex min-h-9 cursor-pointer items-center gap-2.5 text-ui text-soft-foreground has-checked:font-medium has-checked:text-foreground";
// The groups of the template: a disclosure open from the start, its head 12 px capitals with a minus (open) or a plus.
const groupClass = "group/filter border-b border-border py-5.5 first:pt-0 last:border-b-0 last:pb-0";
const summaryClass =
  "flex min-h-6 cursor-pointer list-none items-center justify-between gap-3 text-label font-semibold tracking-wide uppercase [&::-webkit-details-marker]:hidden";

/**
 * The check box of the template: 16 px, a 5 px radius, white with the frame of fields, filled with the primary blue and
 * a white tick when it is checked.
 */
function Checkbox(props: ComponentProps<"input">) {
  return (
    <span className="relative grid size-4 shrink-0 place-items-center">
      <input {...props} className="peer size-4 cursor-pointer appearance-none rounded-inset border border-input bg-card checked:border-primary checked:bg-primary" />
      <CheckIcon aria-hidden strokeWidth={3} className="pointer-events-none absolute size-3 text-primary-foreground opacity-0 peer-checked:opacity-100" />
    </span>
  );
}

/** The head of a group: the name and the sign of its state, which a screen reader gets from the `<details>` itself. */
function GroupSummary({ children }: { children: string }) {
  return (
    <summary className={summaryClass}>
      {children}
      <MinusIcon aria-hidden className="hidden size-3 group-open/filter:block" />
      <PlusIcon aria-hidden className="size-3 group-open/filter:hidden" />
    </summary>
  );
}

/**
 * The number of products, in a pill as the template: on the soft grey beside a category, in a frame beside an option
 * (ink with white figures when it is chosen). A screen reader hears it as „czarne (4)”, and the text of the label ends
 * with „(4)” too.
 */
function Count({ value, kind = "option" }: { value: number; kind?: "category" | "option" }) {
  return (
    <>
      {" "}
      <span
        aria-hidden
        className={
          kind === "category"
            ? "ml-auto inline-grid min-w-7 place-items-center rounded-full bg-soft px-1.5 py-0.5 text-label leading-[1.2] font-medium text-muted-foreground"
            : "ml-auto inline-grid min-w-7.5 place-items-center rounded-full border border-border px-1.75 text-2xs leading-[1.5] font-medium text-muted-foreground group-has-checked/option:border-foreground group-has-checked/option:bg-foreground group-has-checked/option:text-card"
        }
      >
        {value}
      </span>
      <span className="sr-only">{`(${value})`}</span>
    </>
  );
}

/** The filter panel built from the facets of the API: categories, the values of every axis, the price and availability. */
export function ListingFilters({ mode, facets }: { mode: ListingMode; facets: ProductFacets }) {
  // `current` is what the panel shows until the new page arrives: the change just made, here or in the sort.
  const { basePath, state: current, go } = useListing();
  const [open, setOpen] = useState(false);
  const priceGroup = useRef<HTMLFieldSetElement>(null);

  // The price fields keep what is typed; a new price in the address (a link, a removed filter) replaces it.
  const [priceFrom, setPriceFrom] = useState(current.priceFrom ?? "");
  const [syncedFrom, setSyncedFrom] = useState(current.priceFrom);
  if (current.priceFrom !== syncedFrom) {
    setSyncedFrom(current.priceFrom);
    setPriceFrom(current.priceFrom ?? "");
  }
  const [priceTo, setPriceTo] = useState(current.priceTo ?? "");
  const [syncedTo, setSyncedTo] = useState(current.priceTo);
  if (current.priceTo !== syncedTo) {
    setSyncedTo(current.priceTo);
    setPriceTo(current.priceTo ?? "");
  }

  // Whole zloty exactly as typed (trimmed); the conversion to grosze and the judgement are for the page and the API.
  const applyPrice = () => {
    const from = priceFrom.trim() || undefined;
    const to = priceTo.trim() || undefined;
    if (from === current.priceFrom && to === current.priceTo) return;
    go({ ...current, priceFrom: from, priceTo: to, page: undefined });
  };

  const leavePriceField = (event: FocusEvent<HTMLInputElement>) => {
    // Moving from one price field to the other is not leaving the price.
    if (event.relatedTarget instanceof Node && priceGroup.current?.contains(event.relatedTarget)) return;
    applyPrice();
  };

  // A form with several text fields and no submit button is not submitted by Enter, so the key is handled here.
  const priceKey = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    applyPrice();
  };

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    applyPrice();
  };

  return (
    <div className="mb-4 flex flex-col gap-3 lg:mb-0">
      <Button
        type="button"
        id={`${FILTER_FORM_ID}-toggle`}
        variant="outline-primary"
        className="self-start lg:hidden"
        aria-expanded={open}
        aria-controls={FILTER_FORM_ID}
        onClick={() => setOpen((value) => !value)}
      >
        <SlidersHorizontal aria-hidden="true" />
        Filtry
      </Button>
      <form
        id={FILTER_FORM_ID}
        method="get"
        action={basePath}
        onSubmit={submit}
        className={cn(open ? "flex" : "hidden lg:flex", "flex-col rounded-xl bg-card p-6 shadow-card")}
      >
        {current.category !== undefined && <input type="hidden" name="kategoria" value={current.category} />}

        <div className="flex flex-col">
          {facets.categories.length > 0 && (
            <details open className={groupClass}>
              <GroupSummary>Kategorie</GroupSummary>
              <nav aria-label="Kategorie">
                <ul className="mt-4 flex flex-col gap-0.5">
                  {facets.categories.map((category) => (
                    <li key={category.id}>
                      <Link
                        href={categoryFacetHref(mode, category.path, current)}
                        prefetch={false}
                        className="flex items-center gap-3 py-1.75 text-sm leading-[1.6] text-soft-foreground wrap-anywhere hover:text-primary"
                      >
                        {category.name}
                        <Count value={category.count} kind="category" />
                      </Link>
                    </li>
                  ))}
                </ul>
              </nav>
            </details>
          )}

          {facets.options.map((facet) => (
            <details key={facet.axis} open className={groupClass}>
              <GroupSummary>{facet.axis}</GroupSummary>
              <fieldset className="mt-4 flex min-w-0 flex-col">
                <legend className="sr-only">{facet.axis}</legend>
                {facet.values.map((value) => {
                  const option = `${facet.axis}:${value.value}`;
                  return (
                    <label key={value.value} className={optionClass}>
                      <Checkbox
                        type="checkbox"
                        name="o"
                        value={option}
                        checked={current.options.includes(option)}
                        onChange={() => go(toggleOption(current, option))}
                      />
                      <span className="min-w-0 wrap-anywhere">{value.value}</span>
                      <Count value={value.count} />
                    </label>
                  );
                })}
              </fieldset>
            </details>
          ))}

          <details open className={groupClass}>
            <GroupSummary>Cena (zł)</GroupSummary>
          <fieldset ref={priceGroup} className="mt-4 min-w-0">
            <legend className="sr-only">Cena (zł)</legend>
            <div className="grid grid-cols-2 gap-2.5">
              <label className="flex flex-col gap-1 text-sm text-soft-foreground">
                Cena od
                <Input name="cena-od" type="text" inputMode="numeric" value={priceFrom} onChange={(event) => setPriceFrom(event.target.value)} onKeyDown={priceKey} onBlur={leavePriceField} />
              </label>
              <label className="flex flex-col gap-1 text-sm text-soft-foreground">
                Cena do
                <Input name="cena-do" type="text" inputMode="numeric" value={priceTo} onChange={(event) => setPriceTo(event.target.value)} onKeyDown={priceKey} onBlur={leavePriceField} />
              </label>
            </div>
            {facets.price !== null && (
              <p className="mt-2 text-xs text-muted-foreground">{`Ceny od ${formatPrice(facets.price.min, CURRENCY)} do ${formatPrice(facets.price.max, CURRENCY)}`}</p>
            )}
          </fieldset>
          </details>

          <div className={groupClass}>
            <label className={optionClass}>
              <Checkbox
                type="checkbox"
                name="dostepne"
                value="1"
                checked={current.available === "1"}
                onChange={() => go({ ...current, available: current.available === "1" ? undefined : "1", page: undefined })}
              />
              Tylko dostępne
              <Count value={facets.availableCount} />
            </label>
          </div>
        </div>

        {/* Without JavaScript the form is sent with this button; the panel and the filter button of narrow screens are then
            shown as they are. */}
        <noscript>
          <style>{`#${FILTER_FORM_ID} { display: flex !important; } #${FILTER_FORM_ID}-toggle { display: none !important; }`}</style>
          <Button type="submit" className="mt-4">
            Pokaż wyniki
          </Button>
        </noscript>
      </form>
    </div>
  );
}
