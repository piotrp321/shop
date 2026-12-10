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
const HERO_SIZES = "(min-width: 1280px) 34vw, (min-width: 1024px) 30vw, calc(100vw - 4rem)";
const TILE_SIZES = "(min-width: 1024px) 304px, 50vw";

/** The list of the departments beside the hero (from `lg`; on a phone it is in the menu). */
function DepartmentList({ departments }: { departments: DepartmentTile[] }) {
  return (
    <Surface as="nav" aria-label="Działy sklepu" padding="none" className="hidden p-2.5 xl:block">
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
    <section aria-labelledby="home-hero" className="grid min-h-0 overflow-hidden rounded-xl bg-hero bg-radial-[44%_56%_at_72%_50%] from-hero-light from-46% to-hero to-72% p-6 md:aspect-4/3 md:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)] md:items-center md:gap-8 md:p-7 lg:aspect-auto lg:p-9.5 xl:gap-10">
      <img
        src={photo.src}
        srcSet={photo.srcSet}
        sizes={HERO_SIZES}
        width={photo.width}
        height={photo.height}
        alt={heroImage.alt}
        fetchPriority="high"
        decoding="async"
        className="mb-6 aspect-4/5 w-full rounded-lg object-cover shadow-pop max-md:max-h-80 md:order-last md:mb-0 md:max-h-full"
      />
      <div>
        <p className="mb-4 inline-flex items-center gap-2 text-ui leading-[1.7] font-medium text-soft-foreground">
          <MountainIcon aria-hidden className="size-5 text-primary" />
          {HERO.label}
        </p>
        <h1 id="home-hero" className="max-w-[14ch] text-4xl leading-[1.04] font-semibold tracking-tight md:text-[2rem] lg:text-5xl">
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
          ? "group flex min-h-64 flex-col overflow-hidden rounded-xl bg-card p-2 shadow-card md:min-h-60 lg:min-h-0"
          : "group flex min-h-64 flex-col overflow-hidden rounded-xl bg-hero bg-radial from-hero-light to-hero to-70% p-2 md:min-h-60 lg:min-h-0"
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
 * `lg` the list of the departments, the hero and two tiles of departments in a 280 | 1fr | 304 grid; on a phone the hero
 * and the tiles under it. `departments` is the tree's: a tile whose department is not in it is left out.
 */
export function HomeBoard({ departments, heroHref }: { departments: DepartmentTile[]; heroHref: string | null }) {
  const tiles = SIDE_TILES.flatMap((tile) => {
    const department = departments.find((candidate) => candidate.slug === tile.slug);
    return department === undefined ? [] : [{ ...tile, department }];
  });
  return (
    <div className="grid gap-5 lg:h-130 lg:grid-cols-[minmax(0,1fr)_19rem] xl:grid-cols-[17.5rem_minmax(0,1fr)_19rem]">
      {/* The list of departments beside the hero from `xl`: at 1024 px three columns left the hero too narrow for its text. */}
      {departments.length > 0 ? <DepartmentList departments={departments} /> : <div className="hidden xl:block" />}
      <HeroCard href={heroHref} />
      {tiles.length > 0 && (
        <div className="grid grid-cols-2 gap-3 md:gap-5 lg:grid-cols-1 lg:grid-rows-2">
          {tiles.map((tile, index) => (
            <SideTile key={tile.slug} department={tile.department} title={tile.title} text={tile.text} tone={index === 0 ? "card" : "hero"} />
          ))}
        </div>
      )}
    </div>
  );
}
