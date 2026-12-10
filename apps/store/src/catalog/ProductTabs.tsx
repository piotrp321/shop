"use client";
import { type KeyboardEvent, type ReactNode, useId, useLayoutEffect, useRef, useState } from "react";

/**
 * The texts of a product in one white panel with tabs, as the template: the tabs over the full width of the panel on a
 * desktop (from `md`), side by side on a phone, an underline that slides under the chosen one in 480 ms, and the chosen
 * panel fading in. WAI-ARIA tabs: one tab in the Tab order, arrows, Home and End move and choose. Without JavaScript
 * every panel is shown, one under another.
 */
export function ProductTabs({ tabs }: { tabs: { id: string; label: string; content: ReactNode }[] }) {
  const [active, setActive] = useState(0);
  const [bar, setBar] = useState<{ left: number; width: number } | null>(null);
  const buttons = useRef<(HTMLButtonElement | null)[]>([]);
  const base = useId();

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
    <div data-product-tabs className="mt-7 anim-fade-up rounded-xl bg-card p-panel shadow-card">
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
            aria-controls={`${base}-${tab.id}`}
            tabIndex={index === active ? 0 : -1}
            onClick={() => setActive(index)}
            className="flex shrink-0 items-center justify-center gap-2 px-4 pt-3 pb-3.5 text-base font-medium whitespace-nowrap text-soft-foreground hover:text-foreground aria-selected:font-semibold aria-selected:text-primary md:flex-1"
          >
            {tab.label}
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
          id={`${base}-${tab.id}`}
          aria-labelledby={`${base}-${tab.id}-tab`}
          tabIndex={0}
          className={
            index === active
              ? "mt-10 animate-fade-in [@media(scripting:none)]:mt-0"
              : "mt-10 [@media(scripting:enabled)]:hidden [@media(scripting:none)]:mt-0"
          }
        >
          <h2 className="sr-only [@media(scripting:none)]:not-sr-only [@media(scripting:none)]:mb-5 [@media(scripting:none)]:text-section [@media(scripting:none)]:font-semibold">{tab.label}</h2>
          {tab.content}
        </div>
      ))}
    </div>
  );
}
