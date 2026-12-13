"use client";

import { usePathname, useRouter } from "next/navigation";
import { SearchIcon, XIcon } from "lucide-react";
import { type FocusEvent, type FormEvent, type KeyboardEvent, Suspense, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { searchHref } from "./catalog-href";
import { announcePanel, onOtherPanel } from "./header-panels";
import { normalizePhrase } from "./listing-query";
import { parseSearchPath } from "./search-path";
import { useSearchSuggestions } from "./SearchSuggestions";

const FIELD_ID = "header-search";
const FORM_ID = "header-search-form";
const TOGGLE_ID = "header-search-toggle";

// Below 1024 px the row of the header is the template's phone row (the brand, the search button, the cart, the menu), so
// the form is a panel under the header that the button opens. Without JavaScript the button cannot open it, so the form is
// then a row of its own under the first one.
const COMPACT_CSS = `@media (max-width: 1023.98px) { #${FORM_ID} { display: flex !important; position: static !important; padding: 0 var(--gutter) 0.75rem !important; background: none !important; } #${FORM_ID} [data-panel-only], #${TOGGLE_ID} { display: none !important; } }`;

// A submit from the open panel to a search from another page replaces the page of the `@search` slot, so the box is mounted
// again and the focus that `submit` gave the button is lost with the old button. The marker outlives the old box: it holds
// the address the submit goes to, and the box that is mounted takes it (every mount does, so nothing is left for a later
// one) and gives the focus to its own button only when the page is at that address. A submit that mounts no box (a search
// from `/szukaj` keeps it) leaves the marker, which the next mount drops: it happens at another address, since a box is
// mounted again only by a move between the slot pages. A submit to the address the page is at changes nothing, so it sets none.
let submittedTo: string | null = null;

/** The phrase of a search address (`/szukaj/<phrase>`, its pages), `""` elsewhere. */
function phraseOf(pathname: string): string {
  const [, root, segment, ...rest] = pathname.split("/");
  if (root !== "szukaj" || segment === undefined) return "";
  const path = parseSearchPath(segment, rest);
  return path.kind === "search" ? path.phrase : "";
}

/**
 * Puts the phrase of `/szukaj/<phrase>` into the field, which is otherwise uncontrolled. It renders nothing, so the
 * field is one element from the page HTML on: what the user typed before the hydration stays. The field is written only
 * when the phrase changes (a new search, leaving the search), not when the page or the filters do, and on the first run
 * only when empty.
 */
function CurrentPhrase() {
  const pathname = usePathname();
  const phrase = phraseOf(pathname);
  // A marker of a submit whose navigation went elsewhere (another link won, a redirect) is dropped when the address
  // changes to anything but its target, so a later mount does not take a focus meant for an old submit. It reads the
  // address, so it lives here, inside `Suspense`.
  useEffect(() => {
    if (submittedTo !== null && submittedTo !== pathname) submittedTo = null;
  }, [pathname]);
  // `null` until the first run.
  const applied = useRef<string | null>(null);
  useEffect(() => {
    const input = document.getElementById(FIELD_ID) as HTMLInputElement | null;
    if (!input || applied.current === phrase) return;
    if (applied.current !== null || input.value === "") input.value = phrase;
    applied.current = phrase;
  }, [phrase]);
  return null;
}

/**
 * The search box of the header. With JavaScript a submit goes to the address of the phrase, `/szukaj/<phrase>`
 * (`/szukaj` for an empty one); without it the form is a GET to `/szukaj?q=<phrase>`, which redirects there. `phrase` is
 * the phrase of the search in the server HTML (the
 * `@search` slot of the root layout); elsewhere the HTML is the same for everybody (Varnish shares it) and the field
 * is empty. After that the browser keeps the field in step with the address. The form and the field are outside
 * `Suspense`, which only holds the part that reads the address.
 *
 * As in the template: from `lg` a field 52 px tall with the blue submit button (52 × 40) inside its right end, in the middle of the main
 * row. Below `lg` a round search button of the phone row (`aria-expanded`) opens the form as a panel over the top of
 * the screen, the page dimmed under it: the title, a field drawn as a line with the bare magnifier at its end, and a cross that closes it (focus goes
 * to the field; the cross, Escape, a submit, the focus leaving and another panel of the header close it, and they give
 * the focus back to the button, also when the submit mounts the box again). The form is in
 * the HTML once, so there is no second copy to skip.
 */
export function SearchBox({ phrase }: { phrase?: string }) {
  const [open, setOpen] = useState(false);
  const toggle = useRef<HTMLButtonElement>(null);
  const form = useRef<HTMLFormElement>(null);
  const focusField = useRef(false);
  const router = useRouter();

  // Leaves the open panel of a phone for `target`, as a submit does (see `submittedTo`).
  const leavePanel = (target: string) => {
    if (!open) return;
    setOpen(false);
    toggle.current?.focus();
    submittedTo = target === location.pathname ? null : target;
  };
  const suggestions = useSearchSuggestions({
    navigate: (href) => {
      leavePanel(href);
      router.push(href);
    },
    // A click on a row is a link that navigates itself.
    onPick: () => {
      if (open) {
        setOpen(false);
        toggle.current?.focus();
      }
    },
  });

  // The box was mounted by the submit of the one before it: its button gets the focus.
  useEffect(() => {
    const target = submittedTo;
    submittedTo = null;
    if (target !== null && target === location.pathname) toggle.current?.focus();
  }, []);

  useEffect(() => {
    if (open && focusField.current) document.getElementById(FIELD_ID)?.focus();
    focusField.current = false;
  }, [open]);

  useEffect(() => {
    if (!open) return;
    const closeOutside = (event: MouseEvent) => {
      const target = event.target as Node;
      if (!form.current?.contains(target) && !toggle.current?.contains(target)) setOpen(false);
    };
    document.addEventListener("mousedown", closeOutside);
    return () => document.removeEventListener("mousedown", closeOutside);
  }, [open]);

  // A press anywhere outside the form closes the list of suggestions (also when it moves no focus), the way it closes the panel.
  const closeList = useRef(suggestions.close);
  useEffect(() => {
    closeList.current = suggestions.close;
  });
  useEffect(() => {
    const closeOutside = (event: MouseEvent) => {
      if (!form.current?.contains(event.target as Node)) closeList.current();
    };
    document.addEventListener("mousedown", closeOutside);
    return () => document.removeEventListener("mousedown", closeOutside);
  }, []);

  // A closed panel (the cross, Escape, another panel, a press outside) closes its list and cancels its request.
  useEffect(() => {
    if (!open) closeList.current();
  }, [open]);

  // One panel of the header at a time: the menu drawer and this panel close each other.
  useEffect(() => {
    if (!open) return;
    announcePanel("search");
    return onOtherPanel("search", () => setOpen(false));
  }, [open]);

  // A submit from the open panel hides the form with the focused field, so the focus goes to the button, as on Escape. When
  // the navigation mounts the box again, the new box does it (see `submittedTo`).
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const target = searchHref(normalizePhrase(String(new FormData(event.currentTarget).get("q") ?? "")));
    suggestions.reset();
    leavePanel(target);
    router.push(target);
  };

  const closeOnEscape = (event: KeyboardEvent) => {
    if (event.key !== "Escape" || !open) return;
    setOpen(false);
    toggle.current?.focus();
  };

  // Only a move of the focus to an element outside the button and the form closes the panel.
  const closeOnLeave = (event: FocusEvent) => {
    const next = event.relatedTarget;
    if (next instanceof Node && !form.current?.contains(next) && !toggle.current?.contains(next)) {
      setOpen(false);
      suggestions.close();
    }
  };

  return (
    <>
      <Button
        ref={toggle}
        id={TOGGLE_ID}
        type="button"
        variant="ghost"
        size="icon"
        aria-expanded={open}
        aria-controls={FORM_ID}
        className="max-lg:-mr-1.5 lg:hidden"
        onClick={() => {
          focusField.current = !open;
          setOpen(!open);
        }}
        onKeyDown={closeOnEscape}
        onBlur={closeOnLeave}
      >
        <SearchIcon aria-hidden className="size-5" />
        <span className="sr-only">Wyszukiwarka</span>
      </Button>
      <form
        ref={form}
        id={FORM_ID}
        action="/szukaj"
        role="search"
        data-state={open ? "open" : "closed"}
        className={
          "flex min-w-0 items-center " +
          "max-lg:fixed max-lg:inset-x-0 max-lg:top-0 max-lg:z-50 max-lg:max-h-dvh max-lg:flex-col max-lg:overflow-y-auto max-lg:bg-background max-lg:px-gutter max-lg:py-[clamp(3.5rem,11vh,7rem)] max-lg:scrim-below max-lg:data-[state=closed]:hidden " +
          "lg:w-full lg:max-w-147"
        }
        onSubmit={submit}
        onKeyDown={closeOnEscape}
        onBlur={closeOnLeave}
      >
        <Button
          data-panel-only
          type="button"
          variant="ghost"
          size="icon"
          className="absolute top-5 right-gutter rounded-full text-muted-foreground lg:hidden"
          onClick={() => {
            setOpen(false);
            toggle.current?.focus();
          }}
        >
          <XIcon aria-hidden className="size-5" />
          <span className="sr-only">Zamknij wyszukiwarkę</span>
        </Button>
        <p data-panel-only aria-hidden="true" className="mb-9 text-center text-search-title font-semibold tracking-tight lg:hidden">
          Szukaj w sklepie
        </p>
        <div className="relative w-full min-w-0 max-lg:max-w-176">
          <div className="relative flex items-center">
            <label htmlFor={FIELD_ID} className="sr-only">
              Szukaj produktów
            </label>
            <Input
              id={FIELD_ID}
              type="search"
              name="q"
              defaultValue={phrase}
              placeholder="Czego szukasz?"
              {...suggestions.field}
              className="h-13 flex-1 pr-17 pl-4.75 md:text-base max-lg:h-14 max-lg:rounded-none max-lg:border-0 max-lg:border-b max-lg:bg-transparent max-lg:pr-12 max-lg:pl-0 max-lg:text-search"
            />
            <Button
              type="submit"
              className="absolute right-1.5 h-10 w-13 rounded-inset px-0 max-lg:right-0 max-lg:w-10 max-lg:rounded-full max-lg:border-0 max-lg:bg-transparent max-lg:text-muted-foreground max-lg:hover:bg-soft max-lg:hover:text-foreground"
            >
              <SearchIcon aria-hidden className="size-5 max-lg:size-5.5" />
              <span className="sr-only">Szukaj</span>
            </Button>
          </div>
          {suggestions.popup}
        </div>
        <noscript>
          <style>{COMPACT_CSS}</style>
        </noscript>
        <Suspense>
          <CurrentPhrase />
        </Suspense>
      </form>
    </>
  );
}
