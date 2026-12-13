"use client";

import Link from "next/link";
import { FolderIcon } from "lucide-react";
import { type KeyboardEvent, type ReactNode, useEffect, useId, useRef, useState } from "react";
import { loadSearchSuggestions, type SearchSuggestionsAnswer } from "@/api/client";
import { cn } from "@/lib/utils";
import { categoryHref, productHref } from "./catalog-href";
import { isShortPhrase, normalizePhrase } from "./listing-query";
import { ProductPhoto } from "./ProductPhoto";

/** The pause after the last key before the suggestions are asked for (250–300 ms of the spec). */
export const SUGGESTIONS_DELAY_MS = 280;

type Status = "idle" | "loading" | "ready" | "error";
type State = { status: Status; phrase: string; data: SearchSuggestionsAnswer | null };
type Row = { id: string; kind: "category" | "product" | "retry"; href?: string };

const IDLE: State = { status: "idle", phrase: "", data: null };

// The rows of the template, as the notes of the design (docs/features/store-design/spec.md, „Podpowiedzi wyszukiwarki”):
// `.custom-depts-row` for a category, `.custom-pick` for a product, `.nav-region-title` for the heads of the groups.
const headClass = "px-3.5 pt-2 pb-1 text-2xs font-semibold tracking-wide text-muted-foreground uppercase";
const rowClass = "block rounded-sm px-3.5 text-ui data-[active=true]:bg-soft hover:bg-soft";

/**
 * The suggestions under the field of the search box: a combobox (`role="combobox"` on the field, a `listbox` of the
 * rows, the active row named by `aria-activedescendant`, the focus never leaves the field). The hook keeps the state of
 * the requests (one at a time, the older one cancelled, after a pause in typing and from 2 characters), of the open list
 * and of the active row; `navigate` is what Enter on a row does with its address, `onPick` what a click on a row (a link
 * that navigates itself) does besides.
 *
 * `field` goes to the input (its handlers and ARIA), `popup` is the list to put in a `relative` box under the field,
 * `reset` closes everything (a submit) and `close` closes the list, cancelling the pause and the request.
 */
export function useSearchSuggestions({ navigate, onPick }: { navigate: (href: string) => void; onPick: () => void }) {
  const [state, setState] = useState<State>(IDLE);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(-1);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const request = useRef<AbortController | null>(null);
  const listId = useId();

  const stop = () => {
    if (timer.current !== null) clearTimeout(timer.current);
    timer.current = null;
    request.current?.abort();
    request.current = null;
  };
  useEffect(() => stop, []);

  const ask = (phrase: string) => {
    request.current?.abort();
    const controller = new AbortController();
    request.current = controller;
    // Only the rows of this same phrase may stay under „Szukam…” (asked again); those of another one are stale.
    setState((previous) => ({ status: "loading", phrase, data: previous.status !== "error" && previous.phrase === phrase ? previous.data : null }));
    setActive(-1);
    setOpen(true);
    void loadSearchSuggestions(phrase, controller.signal).then((data) => {
      if (controller.signal.aborted) return;
      setState({ status: data === null ? "error" : "ready", phrase, data });
    });
  };

  const reset = () => {
    stop();
    setState(IDLE);
    setOpen(false);
    setActive(-1);
  };

  // Closes the list and cancels the pause and the request of a phrase: neither may open it again. The rows of an
  // answer stay for the arrows; a cancelled request leaves nothing to show.
  const close = () => {
    stop();
    setState((previous) => (previous.status === "loading" ? IDLE : previous));
    setOpen(false);
    setActive(-1);
  };

  const rows: Row[] = [];
  if (state.status === "error") {
    rows.push({ id: `${listId}-retry`, kind: "retry" });
  } else if (state.data !== null) {
    state.data.categories.forEach((category) => rows.push({ id: `${listId}-c-${category.id}`, kind: "category", href: categoryHref(category.path) }));
    state.data.products.forEach((product) => rows.push({ id: `${listId}-p-${product.id}`, kind: "product", href: productHref(product) }));
  }

  const choose = (row: Row | undefined) => {
    if (row === undefined) return;
    if (row.kind === "retry") {
      ask(state.phrase);
      return;
    }
    if (row.href !== undefined) {
      stop();
      setOpen(false);
      setActive(-1);
      navigate(row.href);
    }
  };

  const pick = () => {
    stop();
    setOpen(false);
    setActive(-1);
    onPick();
  };

  // The popup shows the list only for the phrase that is in the field: a phrase that is too short has none.
  const visible = open && state.status !== "idle";

  const onInput = (value: string) => {
    // The answer of the phrase that was in the field is stale once it changes, even before the pause ends.
    stop();
    const phrase = normalizePhrase(value);
    if (isShortPhrase(phrase)) {
      reset();
      return;
    }
    // The rows of the previous phrase go at once: during the pause and the request none of them may be chosen.
    setState((previous) => (previous.phrase === phrase ? previous : { status: "loading", phrase, data: null }));
    setActive(-1);
    timer.current = setTimeout(() => {
      timer.current = null;
      ask(phrase);
    }, SUGGESTIONS_DELAY_MS);
  };

  const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === "Escape") {
      // A pause or a request in progress never opens the list after an Escape.
      close();
      if (!visible) return;
      // Closes the list only: the panel of a phone (and the field's own clearing) wait for the next Escape.
      event.preventDefault();
      event.stopPropagation();
      return;
    }
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      if (state.status === "idle" || rows.length === 0) return;
      event.preventDefault();
      if (!visible) {
        setOpen(true);
        return;
      }
      const step = event.key === "ArrowDown" ? 1 : -1;
      setActive(active === -1 ? (step === 1 ? 0 : rows.length - 1) : (active + step + rows.length) % rows.length);
      return;
    }
    if (event.key === "Enter" && visible && active >= 0) {
      // A row is chosen: it is not the submit of the phrase.
      event.preventDefault();
      choose(rows[active]);
    }
  };

  const status = !visible ? "" : statusText(state, rows.length);
  const activeId = visible && active >= 0 ? rows[active]?.id : undefined;

  const popup: ReactNode = (
    <>
      {/* One live region from the first render: its text is what a screen reader announces as the list changes. */}
      <p role="status" aria-live="polite" className="sr-only">
        {status}
      </p>
      {visible && (
        <div
          // The focus stays in the field: a press on the list must not blur it.
          onMouseDown={(event) => event.preventDefault()}
          className={cn(
            "z-50 max-h-[min(35rem,calc(100svh-7rem))] overflow-y-auto overscroll-contain text-left",
            "lg:absolute lg:inset-x-0 lg:top-[calc(100%+0.625rem)] lg:rounded-lg lg:border lg:border-border lg:bg-popover lg:p-2 lg:shadow-pop",
            "max-lg:mt-6",
          )}
        >
          {state.status === "loading" && rows.length === 0 && <p className="px-3.5 py-3 text-ui text-muted-foreground">Szukam…</p>}
          {state.status === "ready" && rows.length === 0 && <p className="px-3.5 py-3 text-ui text-muted-foreground">{`Brak podpowiedzi dla „${state.phrase}”.`}</p>}
          {state.status === "error" && <p className="px-3.5 pt-3 pb-1 text-ui text-destructive">Nie udało się wczytać podpowiedzi.</p>}
          <div id={listId} role="listbox" aria-label="Podpowiedzi" hidden={rows.length === 0}>
            {state.status === "error" ? (
              <div
                id={rows[0].id}
                role="option"
                aria-selected={active === 0}
                data-active={active === 0}
                className={cn(rowClass, "cursor-pointer py-2 font-medium text-primary")}
                onClick={() => choose(rows[0])}
              >
                Spróbuj ponownie
              </div>
            ) : (
              <>
                <Group title="Kategorie" count={state.data?.categories.length ?? 0}>
                  {state.data?.categories.map((category, index) => {
                    const row = rows[index];
                    return (
                      <div key={row.id} id={row.id} role="option" aria-selected={active === index} data-active={active === index} className={cn(rowClass, "min-h-9.5 font-medium")}>
                        <Link href={row.href ?? "#"} prefetch={false} tabIndex={-1} onClick={pick} className="flex min-h-9.5 items-center gap-3.5">
                          <FolderIcon aria-hidden className="size-5 shrink-0 text-muted-foreground" />
                          <span className="min-w-0 wrap-anywhere">{category.name}</span>
                        </Link>
                      </div>
                    );
                  })}
                </Group>
                <Group title="Produkty" count={state.data?.products.length ?? 0} separated={(state.data?.categories.length ?? 0) > 0}>
                  {state.data?.products.map((product, index) => {
                    const at = (state.data?.categories.length ?? 0) + index;
                    const row = rows[at];
                    return (
                      <div key={row.id} id={row.id} role="option" aria-selected={active === at} data-active={active === at} className={cn(rowClass, "group/pick")}>
                        <Link href={row.href ?? "#"} prefetch={false} tabIndex={-1} onClick={pick} className="grid grid-cols-[4.25rem_minmax(0,1fr)] items-center gap-3.5 py-2 lg:grid-cols-[5rem_minmax(0,1fr)]">
                          <span aria-hidden className="relative block aspect-square overflow-hidden rounded-md bg-product p-3">
                            <ProductPhoto image={product.image} sizes="80px" className="size-full object-contain mix-blend-multiply transition-transform duration-300 group-hover/pick:scale-105" />
                          </span>
                          <span className="min-w-0">
                            {product.brand !== null && <span className="block text-2xs font-semibold tracking-wide text-muted-foreground uppercase">{product.brand}</span>}
                            <span className="line-clamp-2 text-ui leading-[1.35] font-medium wrap-anywhere group-hover/pick:text-primary group-data-[active=true]/pick:text-primary">{product.name}</span>
                          </span>
                        </Link>
                      </div>
                    );
                  })}
                </Group>
              </>
            )}
          </div>
        </div>
      )}
    </>
  );

  return {
    field: {
      role: "combobox" as const,
      autoComplete: "off",
      "aria-autocomplete": "list" as const,
      "aria-expanded": visible && rows.length > 0,
      "aria-controls": listId,
      "aria-activedescendant": activeId,
      onInput: (event: { currentTarget: HTMLInputElement }) => onInput(event.currentTarget.value),
      onKeyDown,
    },
    popup,
    reset,
    close,
  };
}

/** A group of rows under its head (a `group` of the listbox named by the head); nothing when it has no rows. */
function Group({ title, count, separated = false, children }: { title: string; count: number; separated?: boolean; children: ReactNode }) {
  const headId = useId();
  if (count === 0) return null;
  return (
    <div role="group" aria-labelledby={headId} className={cn(separated && "mt-1.5 border-t border-border pt-1.5")}>
      <div id={headId} className={headClass}>
        {title}
      </div>
      {children}
    </div>
  );
}

function statusText(state: State, rowCount: number): string {
  if (state.status === "loading") return state.data === null ? "Szukam podpowiedzi." : "";
  if (state.status === "error") return "Nie udało się wczytać podpowiedzi.";
  if (rowCount === 0) return `Brak podpowiedzi dla „${state.phrase}”.`;
  return `Liczba podpowiedzi: ${rowCount}. Strzałki w górę i w dół wybierają, Enter otwiera.`;
}
