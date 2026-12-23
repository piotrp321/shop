"use client";

import Link from "next/link";
import { CLOSE_BUTTON, CLOSE_ICON } from "@/components/close-button";
import { type ComponentProps, type FocusEvent, type FormEvent, type KeyboardEvent, useRef, useState } from "react";
import { CheckIcon, MinusIcon, PlusIcon, SlidersHorizontal, XIcon } from "lucide-react";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { formatCount } from "@/reviews/format";
import { formatPrice } from "./format-price";
import { useListing } from "./listing-context";
import { parameterToken } from "./catalog-href";
import { canAddBrand, canAddPair, categoryFacetHref, clearedFilters, listingHref, type ListingMode, type ProductFacets, toggleBrand, toggleOption, toggleParameter } from "./listing-query";
import { formatProductCount } from "./product-count";
import { FILTER_FORM_ID } from "./SortSelect";

// Prices are in PLN: the facet has the amounts in grosze and no currency.
const CURRENCY = "PLN";

// The native checkbox keeps the filter working without JavaScript; its mark takes the primary of the template.
const optionClass =
  "group/option flex min-h-9 cursor-pointer items-center gap-2.5 text-ui text-soft-foreground has-checked:font-medium has-checked:text-foreground has-disabled:cursor-not-allowed has-disabled:text-muted-foreground";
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
      <input {...props} className="peer size-4 cursor-pointer appearance-none rounded-inset border border-input bg-card checked:border-primary checked:bg-primary disabled:cursor-not-allowed disabled:bg-muted" />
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
        {formatCount(value)}
      </span>
      <span className="sr-only">{`(${formatCount(value)})`}</span>
    </>
  );
}

/** A list longer than this scrolls inside its group, as `.filter-scroll` of the template (about five rows are in view). */
const SCROLL_FROM = 6;

type FacetValue = { value: string; count: number };

/**
 * One group of values with a count (the values of an axis, the brands, the values of a parameter): the head, and the
 * check boxes of a fieldset, in the scrolling list of the template when there are many. `field` and `token` are what a
 * form without JavaScript sends for a value; `onToggle` what a click does. A value that `allowed` refuses (a limit of the
 * API reached) is disabled unless checked, and `limit` says why under the values.
 */
function ValueGroup({
  title,
  field,
  values,
  token,
  checked,
  onToggle,
  allowed,
  limit,
}: {
  title: string;
  field: string;
  values: FacetValue[];
  token: (value: string) => string;
  checked: (token: string) => boolean;
  onToggle: (token: string) => void;
  allowed: (token: string) => boolean;
  limit: string;
}) {
  const disabled = (value: string) => !checked(token(value)) && !allowed(token(value));
  return (
    <details open className={groupClass}>
      <GroupSummary>{title}</GroupSummary>
      <fieldset className="mt-4 min-w-0">
        <legend className="sr-only">{title}</legend>
        <div className={cn("flex flex-col", values.length >= SCROLL_FROM && "filter-scroll")}>
          {values.map((value) => (
            <label key={value.value} className={optionClass}>
              <Checkbox
                type="checkbox"
                name={field}
                value={token(value.value)}
                checked={checked(token(value.value))}
                disabled={disabled(value.value)}
                onChange={() => onToggle(token(value.value))}
              />
              <span className="min-w-0 wrap-anywhere">{value.value}</span>
              <Count value={value.count} />
            </label>
          ))}
        </div>
        {values.some((value) => disabled(value.value)) && <p className="mt-2 text-xs text-muted-foreground">{limit}</p>}
      </fieldset>
    </details>
  );
}

const DIALOG_ID = `${FILTER_FORM_ID}-dialog`;

/**
 * „Filtry” of the toolbar below `lg`, as the template: an outline button with the number of filters in force, which
 * opens the drawer of the filters.
 */
export function FiltersButton({ count }: { count: number }) {
  return (
    <Button
      type="button"
      id={`${FILTER_FORM_ID}-toggle`}
      variant="outline-primary"
      size="sm"
      className="lg:hidden"
      aria-haspopup="dialog"
      aria-controls={DIALOG_ID}
      onClick={() => (document.getElementById(DIALOG_ID) as HTMLDialogElement | null)?.showModal()}
    >
      <SlidersHorizontal aria-hidden="true" />
      Filtry{" "}
      {count > 0 && (
        <span className="grid size-5 place-items-center rounded-full bg-primary text-2xs text-primary-foreground">
          {count}
          <span className="sr-only"> aktywne</span>
        </span>
      )}
    </Button>
  );
}

/**
 * The filter panel built from the facets of the API: categories, the values of every axis, the price and availability.
 * From `lg` a card beside the products that stays in view while they scroll; below it a modal drawer from the left
 * (`<dialog>`: the focus stays inside, Escape and a click beside it close it, and the focus returns to „Filtry”), with
 * „Wyczyść wszystko” and „Pokaż …” under the filters, as the template.
 */
export function ListingFilters({ mode, facets, total }: { mode: ListingMode; facets: ProductFacets; total: number }) {
  // `current` is what the panel shows until the new page arrives: the change just made, here or in the sort.
  const { basePath, state: current, go } = useListing();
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

  const close = () => (document.getElementById(DIALOG_ID) as HTMLDialogElement | null)?.close();

  return (
    <dialog
      id={DIALOG_ID}
      data-lock-scroll
      aria-labelledby={`${DIALOG_ID}-title`}
      onClick={(event) => event.target === event.currentTarget && close()}
      className={cn(
        // A drawer from the left below `lg`: 23rem (90% of a phone), sliding in 450 ms over a fading scrim.
        "border-0 max-lg:fixed max-lg:inset-y-0 max-lg:left-0 max-lg:m-0 max-lg:h-dvh max-lg:max-h-none max-lg:w-[min(23rem,90vw)] max-lg:max-w-none max-lg:flex-col max-lg:bg-background max-lg:p-0 max-lg:text-foreground max-lg:shadow-drawer max-lg:open:flex",
        "max-lg:-translate-x-full max-lg:transition-[translate,overlay,display] max-lg:transition-discrete max-lg:duration-450 max-lg:open:translate-x-0 max-lg:starting:open:-translate-x-full",
        "max-lg:backdrop:bg-inverse/45 max-lg:backdrop:opacity-0 max-lg:backdrop:transition-[opacity,overlay,display] max-lg:backdrop:transition-discrete max-lg:backdrop:duration-400 max-lg:open:backdrop:opacity-100 max-lg:starting:open:backdrop:opacity-0",
        "lg:sticky lg:top-[calc(3.5rem+1.25rem)] lg:m-0 lg:block lg:max-h-none lg:border-0 lg:w-auto lg:max-w-none lg:bg-transparent lg:p-0 lg:text-foreground",
      )}
    >
      <div className="flex items-center justify-between border-b border-border px-6 py-5 lg:hidden">
        <h2 id={`${DIALOG_ID}-title`} className="text-xl leading-[1.4] font-semibold tracking-[-0.025em]">
          Filtry
        </h2>
        <button
          type="button"
          onClick={close}
          className={CLOSE_BUTTON}
        >
          <XIcon aria-hidden className={CLOSE_ICON} />
          <span className="sr-only">Zamknij filtry</span>
        </button>
      </div>
      <form
        id={FILTER_FORM_ID}
        method="get"
        action={basePath}
        onSubmit={submit}
        className="flex flex-col overscroll-contain max-lg:flex-1 max-lg:overflow-y-auto max-lg:p-6 lg:rounded-xl lg:bg-card lg:p-6 lg:shadow-card"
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

          {facets.brands.length > 0 && (
            <ValueGroup
              title="Marka"
              field="marka"
              values={facets.brands}
              token={(value) => value}
              checked={(brand) => current.brands.includes(brand)}
              onToggle={(brand) => go(toggleBrand(current, brand))}
              allowed={() => canAddBrand(current)}
              limit="Można wybrać najwyżej 20 marek."
            />
          )}

          {facets.options.map((facet) => (
            <ValueGroup
              key={`o:${facet.axis}`}
              title={facet.axis}
              field="o"
              values={facet.values}
              token={(value) => `${facet.axis}:${value}`}
              checked={(option) => current.options.includes(option)}
              onToggle={(option) => go(toggleOption(current, option))}
              allowed={(option) => canAddPair(current.options, option)}
              limit="Można wybrać najwyżej 50 opcji z 5 różnych cech."
            />
          ))}

          {/* A name with a colon cannot be a `parametr` token (the API splits on the first colon), so it is not offered. */}
          {facets.parameters
            .filter((parameter) => parameterToken(parameter.name, "") !== null)
            .map((parameter) => (
              <ValueGroup
                key={`p:${parameter.name}`}
                title={parameter.name}
                field="parametr"
                values={parameter.values}
                token={(value) => `${parameter.name}:${value}`}
                checked={(token) => current.parameters.includes(token)}
                onToggle={(token) => go(toggleParameter(current, token))}
                allowed={(token) => canAddPair(current.parameters, token)}
                limit="Można wybrać najwyżej 50 wartości z 5 różnych parametrów."
              />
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

        {/* Without JavaScript the drawer cannot open: the panel is then shown in the page and sent with this button. */}
        <noscript>
          <style>{`#${DIALOG_ID} { display: block !important; position: static !important; translate: none !important; width: auto !important; height: auto !important; box-shadow: none !important; } #${DIALOG_ID} > div, #${FILTER_FORM_ID}-toggle { display: none !important; }`}</style>
          <Button type="submit" className="mt-4">
            Pokaż wyniki
          </Button>
        </noscript>
      </form>
      <div className="flex gap-3 border-t border-border px-6 py-4 lg:hidden">
        <Link href={listingHref(basePath, clearedFilters(current))} prefetch={false} onClick={close} className={cn(buttonVariants({ variant: "outline-primary" }), "h-13 shrink-0 px-4")}>
          Wyczyść{" "}<span className="sr-only">wszystko</span>
        </Link>
        <Button type="button" variant="dark" className="h-auto min-h-13 min-w-0 flex-1 px-4 whitespace-normal text-balance" onClick={close}>
          Pokaż {formatProductCount(total)}
        </Button>
      </div>
    </dialog>
  );
}
