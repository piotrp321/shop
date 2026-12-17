import { ArrowRightIcon, ChevronRightIcon } from "lucide-react";
import Link from "next/link";
import { Surface } from "@/components/Surface";
import type { DepartmentTile } from "./departments";
import { DepartmentPhoto } from "./DepartmentPhoto";
import type { Slide } from "./home-data";
import { HeroCarousel } from "./HeroCarousel";

// The tiles beside the hero are the first departments of the content: as many as the template has.
const SIDE_TILES = 2;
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

/** A tile beside the hero: a link to a department with its photo, its name and, as the short text, its first categories. */
function SideTile({ department, tone }: { department: DepartmentTile; tone: "card" | "hero" }) {
  const text = department.categories.map((category) => category.name).join(", ");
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
          <span className="block text-xl leading-[1.15] font-semibold tracking-[-0.02em] wrap-anywhere max-sm:text-[1.0625rem]">{department.name}</span>
          {/* Two lines at most: a longer list of categories would push the arrow out of the tile. */}
          {text !== "" && <span className="mt-1.5 line-clamp-2 text-ui leading-[1.45] text-soft-foreground wrap-anywhere max-sm:text-sm">{text}</span>}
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
 * list beside the hero with the tiles under it; below `lg` the hero and two tiles side by side under it. The
 * departments are the featured categories of the content; the hero is the carousel of its banners.
 */
export function HomeBoard({ slides, departments }: { slides: Slide[]; departments: DepartmentTile[] }) {
  const tiles = departments.slice(0, SIDE_TILES);
  return (
    <div className="@container grid grid-cols-2 gap-5 lg:grid-cols-[16.5rem_minmax(0,1fr)] lg:grid-rows-[clamp(30rem,calc(100svh-23.75rem),38rem)_12rem] lg:gap-4 xl:h-[clamp(30rem,calc(100svh-23.75rem),38rem)] xl:grid-cols-[17.5rem_minmax(0,1fr)_clamp(19rem,21vw,24rem)] xl:grid-rows-[minmax(0,1fr)] xl:gap-5">
      {departments.length > 0 ? <DepartmentList departments={departments} /> : <div className="hidden lg:row-span-2 lg:block xl:row-span-1" />}
      <HeroCarousel slides={slides} />
      {tiles.length > 0 && (
        <div className="contents lg:col-start-2 lg:grid lg:grid-cols-2 lg:gap-4 xl:col-start-3 xl:grid-cols-1 xl:grid-rows-2 xl:gap-5">
          {tiles.map((department, index) => (
            <SideTile key={department.id} department={department} tone={index === 0 ? "card" : "hero"} />
          ))}
        </div>
      )}
    </div>
  );
}
