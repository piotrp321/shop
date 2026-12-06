import Link from "next/link";
import type { ReactNode } from "react";
import { cn } from "@/lib/utils";
import { type BreadcrumbItem, Breadcrumbs } from "./Breadcrumbs";
import { refuseDegradedCachedListing } from "./cached-render";

export const CATALOG_UNAVAILABLE_MESSAGE = "Nie udało się teraz wczytać produktów. Spróbuj ponownie za chwilę.";

/**
 * A listing (`/`, `/c/<path>` or `/szukaj`) whose products cannot be loaded now (`loadCatalog` gave `unavailable`:
 * docs/features/overload-protection/spec.md, R3): the title and the path stay, the message is in a live region and the
 * link tries the same address again. No list, filters or pagination. `retryHref` is the address of the listing with
 * its parameters. `intro` is the hero of the home page, which does not need the products.
 */
export function CatalogUnavailable({ title, crumbs, retryHref, intro }: { title: string; crumbs?: BreadcrumbItem[]; retryHref: string; intro?: ReactNode }) {
  refuseDegradedCachedListing("its products cannot be loaded");
  const Title = intro === undefined ? "h1" : "h2";
  const body = (
    <div data-catalog-state="unavailable" className="flex flex-col items-start gap-1.5">
      {crumbs && <Breadcrumbs items={crumbs} />}
      <Title className={cn("mb-3 font-semibold tracking-tight", intro === undefined ? "text-4xl lg:text-6xl" : "text-2xl lg:text-4xl")}>{title}</Title>
      <p role="status" aria-live="polite" className="text-lg">
        {CATALOG_UNAVAILABLE_MESSAGE}
      </p>
      {/* A fresh request for the same address, without prefetch: the cached listing is at most 6 s old (listing-cache.ts), so a later retry renders it again. */}
      <Link href={retryHref} prefetch={false} className="inline-block py-1.5 text-ui underline underline-offset-4">
        Spróbuj ponownie
      </Link>
    </div>
  );
  const wrapper = cn("mx-auto max-w-content px-gutter", intro === undefined ? "pt-4 pb-14 lg:pt-6 lg:pb-24" : "pt-12 pb-18 lg:pt-18 lg:pb-28");
  if (intro === undefined) return <main className={wrapper}>{body}</main>;
  return (
    <main>
      {intro}
      <div className={wrapper}>{body}</div>
    </main>
  );
}
