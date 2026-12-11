"use client";
import { type KeyboardEvent, type ReactNode, useEffect, useId, useLayoutEffect, useRef, useState } from "react";

/** The event by which a link elsewhere on the page opens a tab (the template's `open-reviews`); its detail is the tab id. */
const OPEN_TAB = "product-tab-open";

/** Opens the tab with the id and scrolls the panel of the tabs into view, its tab focused. */
export function openProductTab(id: string) {
  window.dispatchEvent(new CustomEvent<string>(OPEN_TAB, { detail: id }));
}

type Tab = {
  id: string;
  label: string;
  /** Soft text after the label, e.g. the count of the reviews „(12)”. */
  note?: string;
  /** The id of the panel, an address of the page (`#opinie`): the panel is chosen when the page opens with it. */
  anchor?: string;
  content: ReactNode;
};

/**
 * The texts of a product in one white panel with tabs, as the template: the tabs over the full width of the panel on a
 * desktop (from `md`), side by side on a phone, an underline that slides under the chosen one in 480 ms, and the chosen
 * panel fading in. WAI-ARIA tabs: one tab in the Tab order, arrows, Home and End move and choose. A link elsewhere
 * opens a tab with `openProductTab` (the panel scrolls into view, its tab gets the focus); the page address with the
 * `anchor` of a tab opens with that tab. Without JavaScript every panel is shown, one under another, and the anchor
 * leads to its panel.
 */
export function ProductTabs({ tabs }: { tabs: Tab[] }) {
  const [active, setActive] = useState(0);
  const [bar, setBar] = useState<{ left: number; width: number } | null>(null);
  const buttons = useRef<(HTMLButtonElement | null)[]>([]);
  const panel = useRef<HTMLDivElement>(null);
  const base = useId();
  const panelId = (tab: Tab) => tab.anchor ?? `${base}-${tab.id}`;

  useEffect(() => {
    const open = (event: Event) => {
      const index = tabs.findIndex((tab) => tab.id === (event as CustomEvent<string>).detail);
      if (index < 0) return;
      setActive(index);
      panel.current?.scrollIntoView({ block: "start", behavior: window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
      buttons.current[index]?.focus({ preventScroll: true });
    };
    window.addEventListener(OPEN_TAB, open);
    // The address of a panel (`#opinie`, the return from the login) opens its tab.
    const hashed = tabs.find((tab) => tab.anchor !== undefined && `#${tab.anchor}` === window.location.hash);
    if (hashed) openProductTab(hashed.id);
    return () => window.removeEventListener(OPEN_TAB, open);
  }, [tabs]);

  useLayoutEffect(() => {
    const place = () => {
      const button = buttons.current[active];
      if (button) setBar({ left: button.offsetLeft, width: button.offsetWidth });
    };
    place();
    window.addEventListener("resize", place);
    return () => window.removeEventListener("resize", place);
  }, [active]);

  const choose = (index: number) => {
    setActive(index);
    buttons.current[index]?.focus();
  };
  const onKeyDown = (event: KeyboardEvent) => {
    const last = tabs.length - 1;
    const next = { ArrowRight: active === last ? 0 : active + 1, ArrowLeft: active === 0 ? last : active - 1, Home: 0, End: last }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    choose(next);
  };

  return (
    <div ref={panel} data-product-tabs className="mt-7 anim-fade-up rounded-xl bg-card p-panel shadow-card">
      <div role="tablist" aria-label="Informacje o produkcie" onKeyDown={onKeyDown} className="relative flex overflow-x-auto border-b border-border [@media(scripting:none)]:hidden">
        {tabs.map((tab, index) => (
          <button
            key={tab.id}
            ref={(element) => {
              buttons.current[index] = element;
            }}
            type="button"
            role="tab"
            id={`${base}-${tab.id}-tab`}
            aria-selected={index === active}
            aria-controls={panelId(tab)}
            tabIndex={index === active ? 0 : -1}
            onClick={() => setActive(index)}
            className="flex shrink-0 items-center justify-center gap-2 px-4 pt-3 pb-3.5 text-base font-medium whitespace-nowrap text-soft-foreground hover:text-foreground aria-selected:font-semibold aria-selected:text-primary md:flex-1"
          >
            {tab.label}
            {tab.note !== undefined && <span className="font-normal text-soft-foreground"> {tab.note}</span>}
          </button>
        ))}
        {bar && (
          <span
            aria-hidden="true"
            className="absolute bottom-0 left-0 h-0.5 rounded-t-xs bg-primary transition-[translate,width] duration-480"
            style={{ width: bar.width, translate: `${bar.left}px 0` }}
          />
        )}
      </div>
      {tabs.map((tab, index) => (
        <div
          key={tab.id}
          role="tabpanel"
          id={panelId(tab)}
          aria-labelledby={`${base}-${tab.id}-tab`}
          tabIndex={0}
          className={
            index === active
              ? "mt-10 animate-fade-in [@media(scripting:none)]:mt-0"
              : "mt-10 [@media(scripting:enabled)]:hidden [@media(scripting:none)]:mt-0"
          }
        >
          <h2 className="sr-only [@media(scripting:none)]:not-sr-only [@media(scripting:none)]:mb-5 [@media(scripting:none)]:text-section [@media(scripting:none)]:font-semibold">
            {tab.label}
            {tab.note !== undefined && ` ${tab.note}`}
          </h2>
          {tab.content}
        </div>
      ))}
    </div>
  );
}
