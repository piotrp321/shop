import Link from "next/link";
import { Button } from "@/components/ui/button";
import { clearedFilters, hasFilters, listingHref, type ListingState } from "./listing-query";

/** What the listing shows when nothing was found: the way out is to clear the filters or to leave the search. */
export function EmptyResults({ basePath, state }: { basePath: string; state: ListingState }) {
  return (
    <div className="flex flex-col items-start gap-4 rounded-xl bg-card p-6 shadow-card lg:p-9">
      <p className="text-xl font-bold tracking-tight">Nie znaleźliśmy produktów.</p>
      {hasFilters(state) && (
        <Button asChild variant="outline">
          <Link href={listingHref(basePath, clearedFilters(state))} prefetch={false}>Wyczyść filtry</Link>
        </Button>
      )}
      {state.q !== undefined && (
        // The link of every empty state (the cart, the checkout): the link button (#422).
        <Button asChild variant="link" className="px-0 underline">
          <Link href="/" prefetch={false}>
            Zobacz wszystkie produkty
          </Link>
        </Button>
      )}
    </div>
  );
}
