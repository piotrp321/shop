import { ChevronRightIcon } from "lucide-react";
import Link from "next/link";

/** A step of the path; the one without `href` is the current page (shown as text). */
export type BreadcrumbItem = { name: string; href?: string };

/** The path of the page as the template: 14 px in the soft text, a chevron between the steps, the page in ink. */
export function Breadcrumbs({ items }: { items: BreadcrumbItem[] }) {
  return (
    <nav aria-label="Ścieżka">
      <ol className="flex flex-wrap items-center gap-x-1.5 text-sm text-soft-foreground">
        {items.map((item, index) => (
          <li key={`${index}-${item.name}`} className="flex min-w-0 items-center gap-x-1.5 py-1">
            {index > 0 && <ChevronRightIcon aria-hidden className="size-3.5 shrink-0" />}
            {item.href === undefined ? (
              <span aria-current="page" className="font-medium text-foreground wrap-anywhere">
                {item.name}
              </span>
            ) : (
              <Link href={item.href} prefetch={false} className="wrap-anywhere hover:text-primary hover:underline">
                {item.name}
              </Link>
            )}
          </li>
        ))}
      </ol>
    </nav>
  );
}
