"use client";

import { ChevronDown } from "lucide-react";
import { useListing } from "./listing-context";
import { defaultSort } from "./listing-query";

export const FILTER_FORM_ID = "listing-filters";

const SORTS = [
  { value: "trafnosc", label: "Trafność" },
  { value: "nazwa", label: "Nazwa A–Z" },
  { value: "cena-rosnaco", label: "Cena rosnąco" },
  { value: "cena-malejaco", label: "Cena malejąco" },
  { value: "najnowsze", label: "Najnowsze" },
];

/**
 * The sort list. A native select that belongs to the filter form (`form` attribute), so „Pokaż wyniki” sends it
 * without JavaScript; with JavaScript a change navigates at once. „Trafność” is offered only with a phrase, and the
 * default sort leaves `sort` out of the address.
 */
export function SortSelect() {
  const { state, go } = useListing();
  // The sort chosen shows at once, until the new page arrives.
  const selected = state.sort ?? defaultSort(state);
  const choose = (value: string) => go({ ...state, sort: value === defaultSort(state) ? undefined : value, page: undefined });
  return (
    <div className="flex items-center gap-2.5 text-ui text-soft-foreground">
      <label htmlFor="listing-sort" className="max-md:sr-only">
        Sortuj
      </label>
      <div className="relative min-w-43">
        <select
          id="listing-sort"
          name="sort"
          form={FILTER_FORM_ID}
          value={selected}
          onChange={(event) => choose(event.target.value)}
          className="h-11 w-full appearance-none rounded-xs border border-input bg-background py-2 pr-8 pl-3 text-sm leading-[1.6] text-foreground transition-[border-color,box-shadow] hover:border-foreground"
        >
          {SORTS.filter((sort) => sort.value !== "trafnosc" || state.q !== undefined).map((sort) => (
            <option key={sort.value} value={sort.value}>
              {sort.label}
            </option>
          ))}
        </select>
        <ChevronDown aria-hidden="true" className="pointer-events-none absolute top-1/2 right-2.5 size-4 -translate-y-1/2 text-soft-foreground" />
      </div>
    </div>
  );
}
