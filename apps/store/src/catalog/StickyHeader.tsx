"use client";
import { type ReactNode, useEffect, useRef, useState } from "react";

/**
 * The header of every page, stuck to the top as the template's: from `lg` the top bar and the row of the logo and the
 * search scroll away and the row of the departments stays, below it the whole header stays. `data-stuck` (the template's
 * `is-stuck`) marks a header that stays while the page scrolls under it: it casts a shadow and, from `lg`, moves the
 * account and the cart into the row of the departments.
 */
export function StickyHeader({ children }: { children: ReactNode }) {
  const ref = useRef<HTMLElement>(null);
  const [stuck, setStuck] = useState(false);

  useEffect(() => {
    const header = ref.current;
    if (header === null) return;
    const update = () => setStuck(window.scrollY > 0 && header.getBoundingClientRect().top <= parseFloat(getComputedStyle(header).top) + 0.5);
    update();
    window.addEventListener("scroll", update, { passive: true });
    window.addEventListener("resize", update);
    return () => {
      window.removeEventListener("scroll", update);
      window.removeEventListener("resize", update);
    };
  }, []);

  return (
    <header
      ref={ref}
      data-stuck={stuck ? "" : undefined}
      className="group/header sticky top-0 z-30 border-b border-border bg-card transition-shadow duration-500 data-stuck:shadow-sticky lg:-top-29.5"
    >
      {children}
    </header>
  );
}
