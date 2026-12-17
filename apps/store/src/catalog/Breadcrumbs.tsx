import Link from "next/link";
import { blockedLink } from "@/components/LockableFields";
import { cn } from "@/lib/utils";

/** A step of the path; the one without `href` is the current page (shown as text). */
export type BreadcrumbItem = { name: string; href?: string };

/** The path of the page as the template (`locked`: its links are blocked, `blockedLink`): 14/1.4 in the soft text, „›” in the muted text between the steps, the page in ink; links at least 24 px high (WCAG 2.5.8). */
export function Breadcrumbs({ items, locked = false }: { items: BreadcrumbItem[]; locked?: boolean }) {
  const blocked = blockedLink(locked);
  return (
    <nav aria-label="Ścieżka">
      <ol className="flex flex-wrap items-center gap-x-[0.35rem] text-sm leading-[1.4] text-soft-foreground">
        {items.map((item, index) => (
          <li key={`${index}-${item.name}`} className="flex min-w-0 items-center gap-x-2">
            {index > 0 && <span aria-hidden className="text-[0.95em] text-muted-foreground">›</span>}
            {item.href === undefined ? (
              <span aria-current="page" className="font-medium text-foreground wrap-anywhere">
                {item.name}
              </span>
            ) : (
              <Link href={item.href} prefetch={false} {...blocked} className={cn("inline-flex min-h-6 items-center wrap-anywhere hover:text-primary hover:underline", blocked.className)}>
                {item.name}
              </Link>
            )}
          </li>
        ))}
      </ol>
    </nav>
  );
}
