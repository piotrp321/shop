"use client";

import { ArrowLeftIcon, ArrowRightIcon, MountainIcon } from "lucide-react";
import Link from "next/link";
import { useState, useSyncExternalStore } from "react";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { HERO_SIZES, type Slide } from "./home-data";

const REDUCED_MOTION = "(prefers-reduced-motion: reduce)";

function subscribeToMotion(onChange: () => void) {
  const query = window.matchMedia(REDUCED_MOTION);
  query.addEventListener("change", onChange);
  return () => query.removeEventListener("change", onChange);
}

/**
 * Whether the carousel may advance by itself: never on the server and before hydration (the fill of the active dash
 * is the clock, and it must not start before something listens to its end), and never with reduced motion.
 */
function useAutoplayAllowed(): boolean {
  return useSyncExternalStore(
    subscribeToMotion,
    () => !window.matchMedia(REDUCED_MOTION).matches,
    () => false,
  );
}

const NAV_BUTTON =
  "grid size-10 place-items-center rounded-full border border-line bg-card text-foreground transition-colors hover:border-inverse hover:bg-inverse hover:text-inverse-foreground active:scale-95";

/** The copy and the photo of one banner, in the two columns of the template's slide (the photo above the copy on a phone). */
function SlideView({ slide, first }: { slide: Slide; first: boolean }) {
  return (
    <div className="grid h-full grid-cols-1 grid-rows-[15rem_auto] bg-hero bg-radial-[44%_56%_at_72%_50%] from-hero-light from-46% to-hero to-72% md:grid-cols-[minmax(0,1fr)_minmax(0,1.08fr)] md:grid-rows-1">
      {/* The stage of the template: the photo stands at the bottom right over a soft floor shadow (centred on a phone). */}
      <div className="relative min-w-0 md:col-start-2 md:row-start-1">
        <span aria-hidden="true" className="absolute right-[10%] bottom-[3%] left-[6%] h-[9%] bg-radial-[closest-side] from-foreground/18 to-transparent md:bottom-[9%]" />
        <img
          src={slide.photo.src}
          srcSet={slide.photo.srcSet}
          sizes={HERO_SIZES}
          width={slide.photo.width}
          height={slide.photo.height}
          alt={slide.photo.alt}
          loading={first ? undefined : "lazy"}
          fetchPriority={first ? "high" : undefined}
          decoding="async"
          className="absolute right-1/2 bottom-[6%] z-1 aspect-4/5 h-[84%] w-auto max-w-[84%] translate-x-1/2 rounded-lg object-cover shadow-pop md:right-[9%] md:bottom-[12%] md:h-[76%] md:translate-x-0"
        />
      </div>
      <div className="flex flex-col justify-center px-6 pb-21 md:col-start-1 md:row-start-1 md:p-[clamp(1.75rem,0.5rem+2.2cqw,3.25rem)] md:pr-0 md:pb-21">
        {slide.eyebrow !== null && (
          <p className="mb-4 inline-flex items-center gap-2 text-ui leading-[1.7] font-medium text-soft-foreground">
            <MountainIcon aria-hidden className="size-5 text-primary" />
            {slide.eyebrow}
          </p>
        )}
        <h2 className="max-w-[14ch] text-[clamp(2rem,0.85rem+1.75cqw,3rem)] leading-[1.04] font-semibold tracking-tight wrap-anywhere">{slide.title}</h2>
        {slide.text !== null && <p className="mt-4 max-w-[30ch] text-lg leading-normal text-soft-foreground wrap-anywhere max-md:text-base">{slide.text}</p>}
        <div className="mt-7 flex flex-wrap items-center gap-x-6 gap-y-3">
          {slide.link !== null && (
            <Button asChild size="lg">
              <Link href={slide.link.href} prefetch={false}>
                {slide.link.label}
              </Link>
            </Button>
          )}
          <Link href="#wszystkie-produkty" prefetch={false} className="inline-flex min-h-11 items-center gap-1.5 text-base font-semibold hover:text-primary">
            Wszystkie produkty
            <ArrowRightIcon aria-hidden className="size-4" />
          </Link>
        </div>
      </div>
    </div>
  );
}

/**
 * The hero of the home page, the deal slider of the template: the slides fade into one another (700 ms), the
 * previous and next buttons and a dash per slide sit at the bottom left, and the active dash fills over the 6.5 s of
 * the autoplay. The carousel pauses while the pointer or the focus is inside it and does not advance by itself with
 * reduced motion; the buttons and the dashes are the keyboard's way. On a phone the dashes share the width left
 * between the buttons (the ten banners of the limit fit 320 px; the buttons are the target of the same actions). One banner is a plain card without controls. The
 * titles of the slides are h2 (the h1 of the page is the one outside the carousel); the first banner has the one photo
 * of the page that loads with priority.
 */
export function HeroCarousel({ slides }: { slides: Slide[] }) {
  const [requested, setActive] = useState(0);
  const [hovered, setHovered] = useState(false);
  const [focused, setFocused] = useState(false);
  const autoplayAllowed = useAutoplayAllowed();
  const count = slides.length;
  // The banners may be fewer than when the index was set: the hero never shows no slide.
  const active = Math.min(requested, count - 1);
  const several = count > 1;
  const running = several && autoplayAllowed;
  const paused = hovered || focused;
  const go = (index: number) => setActive(((index % count) + count) % count);

  return (
    <section
      aria-roledescription={several ? "carousel" : undefined}
      aria-label="Oferty sklepu"
      onMouseEnter={() => setHovered(true)}
      onMouseLeave={() => setHovered(false)}
      onFocus={() => setFocused(true)}
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setFocused(false);
      }}
      className="@container relative col-span-2 min-w-0 overflow-hidden rounded-xl bg-hero md:aspect-4/3 lg:col-span-1 lg:aspect-auto"
    >
      {/* The slides share one cell, so the card is as tall as the tallest; a slide that is not shown is inert. */}
      <div aria-live={running && !paused ? "off" : "polite"} className="grid h-full">
        {slides.map((slide, index) => {
          const shown = index === active;
          return (
            <div
              key={slide.id}
              role={several ? "group" : undefined}
              aria-roledescription={several ? "slide" : undefined}
              aria-label={several ? `${index + 1} z ${count}: ${slide.title}` : undefined}
              aria-hidden={shown ? undefined : true}
              inert={!shown}
              className={cn("col-start-1 row-start-1 transition-opacity duration-700", shown ? "opacity-100" : "pointer-events-none opacity-0")}
            >
              <SlideView slide={slide} first={index === 0} />
            </div>
          );
        })}
      </div>
      {several && (
        <div className="absolute right-6 bottom-6 left-6 z-5 flex items-center gap-2 md:right-auto md:bottom-[clamp(1.25rem,0.5rem+1.6cqw,2rem)] md:left-[clamp(2rem,1rem+2.4cqw,3.5rem)]">
          <button type="button" aria-label="Poprzednia oferta" className={cn(NAV_BUTTON, "shrink-0")} onClick={() => go(active - 1)}>
            <ArrowLeftIcon aria-hidden className="size-4" />
          </button>
          <div role="group" aria-label="Wybór oferty" className="flex min-w-0 flex-1 items-center px-1 md:flex-none md:px-2">
            {slides.map((slide, index) => (
              <button
                key={slide.id}
                type="button"
                aria-label={`Oferta ${index + 1} z ${count}`}
                aria-current={index === active ? "true" : undefined}
                className="group grid h-6 min-w-0 flex-1 place-items-center md:w-9 md:flex-none"
                onClick={() => go(index)}
              >
                <span className="relative block h-1 w-[calc(100%-3px)] max-w-8 overflow-hidden md:w-8 rounded-full bg-foreground/16 group-hover:bg-foreground/30">
                  {index === active &&
                    (running ? (
                      // Restarts at every slide (the key); its end is the autoplay's clock, and it stands still while paused.
                      <span key={active} onAnimationEnd={() => go(active + 1)} className={cn("absolute inset-0 origin-left animate-hero-dash rounded-full bg-primary", paused && "anim-paused")} />
                    ) : (
                      <span className="absolute inset-0 rounded-full bg-primary" />
                    ))}
                </span>
              </button>
            ))}
          </div>
          <button type="button" aria-label="Następna oferta" className={cn(NAV_BUTTON, "shrink-0")} onClick={() => go(active + 1)}>
            <ArrowRightIcon aria-hidden className="size-4" />
          </button>
        </div>
      )}
    </section>
  );
}
