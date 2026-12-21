import { Pagination, PaginationContent, PaginationEllipsis, PaginationItem, PaginationLink, PaginationNext, PaginationPrevious } from "@/components/ui/pagination";

/**
 * The page numbers the pagination shows, as the template: the first, the last and the neighbours of the current page,
 * with `null` for a gap (an ellipsis). A gap of a single page shows that page instead.
 */
export function pageWindow(page: number, pageCount: number): (number | null)[] {
  const shown = [...new Set([1, page - 1, page, page + 1, pageCount])].filter((n) => n >= 1 && n <= pageCount).sort((a, b) => a - b);
  const result: (number | null)[] = [];
  shown.forEach((n, index) => {
    const before = shown[index - 1];
    if (before !== undefined && n - before === 2) result.push(before + 1);
    else if (before !== undefined && n - before > 2) result.push(null);
    result.push(n);
  });
  return result;
}

const edgeClass =
  "h-11 rounded-full border border-border px-3.5 text-sm font-semibold text-soft-foreground transition-colors duration-500 hover:border-foreground hover:bg-foreground hover:text-background max-sm:size-10 max-sm:px-0 [&>span]:max-sm:sr-only";

/**
 * The pagination of the template: „Poprzednia”, the numbers of pages (the current one in an ink circle) and
 * „Następna”, in the addresses `hrefFor` builds for a page number (it carries the other parameters of the listing).
 * `pageCount` is the number of pages that can be read: the API counts them for a list, and for a listing
 * (`loadListingForRequest`) the store divides the results the facets say can be reached by the page size. Renders nothing when there is a single page or when the answer has no numeric `pageCount` (an older API
 * from the cache). From a page past the end, "previous" leads to the last real page and no number is current.
 */
export function CatalogPagination({ page, pageCount, hrefFor }: { page: number; pageCount: number | undefined; hrefFor: (page: number) => string }) {
  if (typeof pageCount !== "number" || !Number.isInteger(pageCount) || pageCount <= 1) return null;

  return (
    <Pagination>
      <p className="sr-only">
        Strona {page} z {pageCount}
      </p>
      <PaginationContent className="gap-1 sm:gap-1.5">
        {page > 1 && (
          <PaginationItem>
            <PaginationPrevious href={hrefFor(Math.min(page - 1, pageCount))} className={edgeClass} />
          </PaginationItem>
        )}
        {pageWindow(Math.min(page, pageCount + 1), pageCount).map((n, index) => (
          <PaginationItem key={n ?? `gap-${index}`}>
            {n === null ? (
              <PaginationEllipsis className="text-muted-foreground" />
            ) : (
              <PaginationLink
                href={hrefFor(n)}
                isActive={n === page}
                variant="ghost"
                aria-label={`Strona ${n}`}
                className="size-11 rounded-full text-sm font-semibold text-soft-foreground transition-colors duration-500 hover:bg-muted hover:text-foreground max-sm:size-10 aria-[current=page]:bg-foreground aria-[current=page]:text-background"
              >
                {n}
              </PaginationLink>
            )}
          </PaginationItem>
        ))}
        {page < pageCount && (
          <PaginationItem>
            <PaginationNext href={hrefFor(page + 1)} className={edgeClass} />
          </PaginationItem>
        )}
      </PaginationContent>
    </Pagination>
  );
}
