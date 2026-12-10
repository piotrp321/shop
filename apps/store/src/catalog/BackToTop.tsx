"use client";
import { ArrowUpIcon } from "lucide-react";
import { useEffect, useState } from "react";

/**
 * The round button of the template in the bottom right corner: it shows after 500 px of scrolling and takes the page
 * back to the top (at once with reduced motion), then the focus to the first link of the header. Hidden, it is out of
 * the Tab order.
 */
export function BackToTop() {
  const [visible, setVisible] = useState(false);

  useEffect(() => {
    const update = () => setVisible(window.scrollY > 500);
    update();
    window.addEventListener("scroll", update, { passive: true });
    return () => window.removeEventListener("scroll", update);
  }, []);

  const toTop = () => {
    const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    window.scrollTo({ top: 0, behavior: reduced ? "auto" : "smooth" });
    document.querySelector<HTMLElement>("header a[href]")?.focus({ preventScroll: true });
  };

  return (
    <button
      type="button"
      onClick={toTop}
      data-visible={visible ? "" : undefined}
      className="invisible fixed right-8 bottom-8 z-20 grid size-11 translate-y-1.5 place-items-center rounded-full bg-primary text-primary-foreground opacity-0 shadow-lg transition-[opacity,translate,visibility] transition-discrete duration-500 hover:-translate-y-0.75 data-visible:visible data-visible:translate-y-0 data-visible:opacity-100 data-visible:hover:-translate-y-0.75"
    >
      <ArrowUpIcon aria-hidden className="size-5" />
      <span className="sr-only">Do góry</span>
    </button>
  );
}
