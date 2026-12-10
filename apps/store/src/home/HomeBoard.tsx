import { ArrowRightIcon, ChevronRightIcon, MountainIcon } from "lucide-react";
import Link from "next/link";
import { Surface } from "@/components/Surface";
import { Button } from "@/components/ui/button";
import type { DepartmentTile } from "./departments";
import { DepartmentPhoto } from "./DepartmentPhoto";
import { HERO, SIDE_TILES } from "./home-content";
import { photoAttributes } from "./home-images";
import { MARKETING_IMAGES } from "./marketing-images";

const heroImage = MARKETING_IMAGES.find((image) => image.id === HERO.imageId)!;

// The frame of the hero photo: about 40 % of the hero card from `lg` (the card is the screen less the list, the tiles
// and the gutters), the card's width on a phone.
const HERO_SIZES = "(min-width: 768px) 320px, 170px";
const TILE_SIZES = "(min-width: 1280px) clamp(304px, 21vw, 384px), (min-width: 1024px) 340px, 50vw";

/** The list of the departments beside the hero (from `lg`; on a phone it is in the menu). */
function DepartmentList({ departments }: { departments: DepartmentTile[] }) {
  return (
    <Surface as="nav" aria-label="Działy sklepu" padding="none" className="hidden p-2.5 lg:row-span-2 lg:block xl:row-span-1">
      <ul>
        {departments.map((department) => (
          <li key={department.id}>
            <Link
              href={department.href}
              prefetch={false}
              className="flex min-h-10.5 items-center justify-between gap-3 rounded-sm px-4 py-2 text-ui leading-[1.2] font-medium wrap-anywhere hover:bg-soft hover:text-primary"
            >
              {department.name}
              <ChevronRightIcon aria-hidden className="size-4 shrink-0 text-soft-foreground" />
            </Link>
          </li>
        ))}
      </ul>
    </Surface>
  );
}

/**
 * The hero card: the label, the one h1 of the page, a short text, the link to its department (left out when the tree
 * has none) and „Wszystkie produkty” (the listing under the board), with the photo in a portrait frame beside them (above
 * them on a phone). The photo is the one image of the page that loads with priority.
 */
function HeroCard({ href }: { href: string | null }) {
  const photo = photoAttributes(HERO.imageId, "portrait");
  return (
    <section
      aria-labelledby="home-hero"
      className="col-span-2 grid min-w-0 grid-cols-1 grid-rows-[15rem_auto] overflow-hidden rounded-xl bg-hero bg-radial-[44%_56%_at_72%_50%] from-hero-light from-46% to-hero to-72% md:aspect-4/3 md:grid-cols-[minmax(0,1fr)_minmax(0,1.08fr)] md:grid-rows-1 lg:col-span-1 lg:aspect-auto"
    >
      {/* The stage of the template: the photo stands at the bottom right over a soft floor shadow (centred on a phone). */}
      <div className="relative min-w-0 md:col-start-2 md:row-start-1">
        <span aria-hidden="true" className="absolute right-[10%] bottom-[3%] left-[6%] h-[9%] bg-radial-[closest-side] from-foreground/18 to-transparent md:bottom-[9%]" />
        <img
        src={photo.src}
        srcSet={photo.srcSet}
        sizes={HERO_SIZES}
        width={photo.width}
        height={photo.height}
        alt={heroImage.alt}
        fetchPriority="high"
        decoding="async"
          className="absolute right-1/2 bottom-[6%] z-1 aspect-4/5 h-[84%] w-auto max-w-[84%] translate-x-1/2 rounded-lg object-cover shadow-pop md:right-[9%] md:bottom-[12%] md:h-[76%] md:translate-x-0"
        />
      </div>
      <div className="flex flex-col justify-center px-6 pb-21 md:col-start-1 md:row-start-1 md:p-[clamp(1.75rem,0.5rem+2.2cqw,3.25rem)] md:pr-0 md:pb-21">
        <p className="mb-4 inline-flex items-center gap-2 text-ui leading-[1.7] font-medium text-soft-foreground">
          <MountainIcon aria-hidden className="size-5 text-primary" />
          {HERO.label}
        </p>
        <h1 id="home-hero" className="max-w-[14ch] text-[clamp(2rem,0.85rem+1.75cqw,3rem)] leading-[1.04] font-semibold tracking-tight">
          {HERO.heading}
        </h1>
        <p className="mt-4 max-w-[30ch] text-lg leading-normal text-soft-foreground max-md:text-base">{HERO.text}</p>
        <div className="mt-7 flex flex-wrap items-center gap-x-6 gap-y-3">
          {href !== null && (
            <Button asChild size="lg">
              <Link href={href} prefetch={false}>
                {HERO.link.label}
              </Link>
            </Button>
          )}
          <Link href="#wszystkie-produkty" prefetch={false} className="inline-flex min-h-11 items-center gap-1.5 text-base font-semibold hover:text-primary">
            Wszystkie produkty
            <ArrowRightIcon aria-hidden className="size-4" />
          </Link>
        </div>
      </div>
    </section>
  );
}

/** A tile beside the hero: a link to a department with its photo, a title and a short text. */
function SideTile({ department, title, text, tone }: { department: DepartmentTile; title: string; text: string; tone: "card" | "hero" }) {
  return (
    <Link
      href={department.href}
      prefetch={false}
      className={
        tone === "card"
          ? "group flex min-h-60 flex-col overflow-hidden rounded-xl bg-card p-2 shadow-card lg:min-h-0"
          : "group flex min-h-60 flex-col overflow-hidden rounded-xl bg-hero bg-radial from-hero-light to-hero to-70% p-2 lg:min-h-0"
      }
    >
      <DepartmentPhoto imageId={department.imageId} sizes={TILE_SIZES} className="h-34 w-full shrink-0 rounded-lg max-lg:h-31.5 max-sm:h-auto max-sm:flex-1" />
      <span className="relative mt-auto flex items-end justify-between gap-3 px-3 pt-4 pb-3 max-sm:block max-sm:px-1.5">
        <span className="block min-w-0 max-sm:pr-12">
          <span className="block text-xl leading-[1.15] font-semibold tracking-[-0.02em] wrap-anywhere max-sm:text-[1.0625rem]">{title}</span>
          <span className="mt-1.5 block text-ui leading-[1.45] text-soft-foreground max-sm:text-sm">{text}</span>
        </span>
        <span aria-hidden="true" className="grid size-10 shrink-0 place-items-center rounded-full bg-soft text-foreground group-hover:bg-primary group-hover:text-primary-foreground max-sm:absolute max-sm:right-0 max-sm:bottom-3">
          <ArrowRightIcon className="size-4" />
        </span>
      </span>
    </Link>
  );
}

/**
 * The board at the top of the home page, as the template (docs/features/store-design/spec.md, „Strona główna”): from
 * `xl` the list of the departments, the hero and two tiles of departments in a 280 | 1fr | 304–384 grid; from `lg` the
 * list beside the hero with the tiles under it; below `lg` the hero and two tiles side by side under it. `departments` is the tree's: a tile whose department is not in it is left out.
 */
export function HomeBoard({ departments, heroHref }: { departments: DepartmentTile[]; heroHref: string | null }) {
  const tiles = SIDE_TILES.flatMap((tile) => {
    const department = departments.find((candidate) => candidate.slug === tile.slug);
    return department === undefined ? [] : [{ ...tile, department }];
  });
  return (
    <div className="@container grid grid-cols-2 gap-5 lg:grid-cols-[16.5rem_minmax(0,1fr)] lg:grid-rows-[clamp(30rem,calc(100svh-23.75rem),38rem)_12rem] lg:gap-4 xl:h-[clamp(30rem,calc(100svh-23.75rem),38rem)] xl:grid-cols-[17.5rem_minmax(0,1fr)_clamp(19rem,21vw,24rem)] xl:grid-rows-[minmax(0,1fr)] xl:gap-5">
      {departments.length > 0 ? <DepartmentList departments={departments} /> : <div className="hidden lg:row-span-2 lg:block xl:row-span-1" />}
      <HeroCard href={heroHref} />
      {tiles.length > 0 && (
        <div className="contents lg:col-start-2 lg:grid lg:grid-cols-2 lg:gap-4 xl:col-start-3 xl:grid-cols-1 xl:grid-rows-2 xl:gap-5">
          {tiles.map((tile, index) => (
            <SideTile key={tile.slug} department={tile.department} title={tile.title} text={tile.text} tone={index === 0 ? "card" : "hero"} />
          ))}
        </div>
      )}
    </div>
  );
}
