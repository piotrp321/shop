"use client";

import { ArrowLeftIcon, ArrowRightIcon } from "lucide-react";
import { type ReactNode, useCallback, useEffect, useRef, useState } from "react";
import { SectionHead } from "@/components/SectionHead";
import { NAV_BUTTON } from "@/components/nav-button";
import { cn } from "@/lib/utils";

// Where the rail stops being at an end: a fraction of a pixel of rounding in the browser's scroll position.
const EDGE = 2;

/**
 * The rail of a shelf (`.custom-rail` of the template, without Swiper): a row of cards that the browser scrolls and snaps
 * (`scroll-snap`, so a swipe, the wheel and the keyboard focus move it natively), and the round arrows of the head, which
 * scroll by what is in view, smoothly unless the visitor asked for reduced motion. The arrows are shown from `md` (a phone
 * swipes), and an arrow at its end of the rail is `aria-disabled` and greyed, not hidden, so the focus is not lost.
 * The rail is `relative`: the absolutely positioned `sr-only` live regions of the cards are then clipped by it, not placed
 * beyond it, where they widened the page on a phone. `children` are the `<li>` cards, which size themselves from `--n` (cards in view) and `--gap`.
 */
export function ShelfRail({ title, titleId, children }: { title: string; titleId: string; children: ReactNode }) {
  const rail = useRef<HTMLUListElement>(null);
  const [edges, setEdges] = useState({ start: false, end: false });

  const measure = useCallback(() => {
    const element = rail.current;
    if (element === null) return;
    const start = element.scrollLeft <= EDGE;
    const end = element.scrollLeft + element.clientWidth >= element.scrollWidth - EDGE;
    setEdges((previous) => (previous.start === start && previous.end === end ? previous : { start, end }));
  }, []);

  useEffect(() => {
    const element = rail.current;
    if (element === null) return;
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(element);
    return () => observer.disconnect();
  }, [measure]);

  const scroll = (direction: 1 | -1) => {
    const element = rail.current;
    if (element === null || (direction === 1 ? edges.end : edges.start)) return;
    const smooth = !window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    element.scrollBy({ left: direction * element.clientWidth * 0.9, behavior: smooth ? "smooth" : "auto" });
  };

  const arrow = (direction: 1 | -1, label: string, atEnd: boolean) => (
    <button
      type="button"
      aria-label={label}
      aria-disabled={atEnd}
      onClick={() => scroll(direction)}
      className={cn(NAV_BUTTON, atEnd && "cursor-default bg-soft text-muted-foreground hover:border-line hover:bg-soft hover:text-muted-foreground active:scale-100")}
    >
      {direction === 1 ? <ArrowRightIcon aria-hidden className="size-4" /> : <ArrowLeftIcon aria-hidden className="size-4" />}
    </button>
  );

  return (
    <>
      <SectionHead
        id={titleId}
        title={title}
        aside={
          <div className="flex gap-2 max-md:hidden">
            {arrow(-1, "Poprzednie produkty", edges.start)}
            {arrow(1, "Następne produkty", edges.end)}
          </div>
        }
      />
      <ul
        ref={rail}
        onScroll={measure}
        className="relative flex items-start gap-(--gap) overflow-x-auto overscroll-x-contain snap-x snap-mandatory [--gap:0.75rem] [--n:1.6] [scrollbar-width:none] sm:[--gap:1rem] sm:[--n:2.6] lg:[--gap:1.25rem] lg:[--n:4] wide:[--gap:1.5rem] wide:[--n:5] [&::-webkit-scrollbar]:hidden"
      >
        {children}
      </ul>
    </>
  );
}
