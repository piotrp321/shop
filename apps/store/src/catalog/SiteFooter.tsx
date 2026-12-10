import Link from "next/link";
import type { components } from "@/api/schema";
import { LogoMark } from "@/components/LogoMark";
import { STORE_NAME } from "@/site";
import { categoryHref } from "./catalog-href";

type CategoryNode = components["schemas"]["CategoryNode"];

// The information pages (docs/features/legal-content/spec.md, L4): shown even when the tree could not be read.
const INFO_LINKS = [
  { href: "/o-demo", label: "O demo" },
  { href: "/polityka-prywatnosci", label: "Polityka prywatności" },
] as const;

/**
 * The footer of every page: the small wordmark, the links of the departments (the top categories of the tree the
 * layout has already read for the header, so it asks for nothing) in two columns, and under a thin line one row with the
 * year, the name of the store and the source of the photos, next to the links of the information pages. `categories`
 * is `null` or empty when the tree could not be read (or is empty): the footer then has no links of departments. A wide
 * screen has the wordmark on the left and the links on the right; a phone has the wordmark above the links, which are
 * 44 px tall, as are the links of the information pages.
 */
export function SiteFooter({ categories }: { categories: CategoryNode[] | null }) {
  return (
    <footer data-surface="inverse" className="bg-inverse pt-7 pb-4 text-inverse-foreground lg:pt-9 lg:pb-4.5">
      <div className="mx-auto flex max-w-content flex-col gap-2 px-gutter pb-4 lg:flex-row lg:items-start lg:justify-between lg:pb-5">
        <Link href="/" prefetch={false} className="inline-flex items-center gap-2 self-start text-brand-sm leading-none font-bold tracking-brand lg:text-2xl">
          <LogoMark inverted className="h-5 w-auto shrink-0 lg:h-6" />
          {STORE_NAME}
        </Link>
        {categories !== null && categories.length > 0 && (
          <nav aria-label="Linki w stopce">
            <ul className="columns-2 gap-x-6 lg:gap-x-16">
              {categories.map((category) => (
                <li key={category.id} className="break-inside-avoid">
                  <Link href={categoryHref(category.path)} prefetch={false} className="inline-block py-2.5 underline-offset-4 hover:underline lg:py-1.25">
                    {category.name}
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
        )}
      </div>
      <div className="mx-auto max-w-content px-gutter">
        <div className="flex flex-col gap-1 border-t border-inverse-border pt-2 text-xs leading-snug text-inverse-muted lg:flex-row lg:items-center lg:justify-between lg:gap-6">
          <p className="py-1.5">
            © {new Date().getFullYear()} {STORE_NAME} <span aria-hidden="true">·</span> Zdjęcia: Unsplash
          </p>
          <nav aria-label="Informacje">
            <ul className="flex flex-wrap gap-x-5">
              {INFO_LINKS.map((link) => (
                <li key={link.href}>
                  <Link href={link.href} prefetch={false} className="inline-block py-3.5 underline-offset-4 hover:underline lg:py-1.5">
                    {link.label}
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
        </div>
      </div>
    </footer>
  );
}
