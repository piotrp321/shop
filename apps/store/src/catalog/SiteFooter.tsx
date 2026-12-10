import Link from "next/link";
import type { components } from "@/api/schema";
import { Brand } from "@/components/Brand";
import { ABOUT_LINKS, SERVICE_LINKS } from "@/legal/info-links";
import { STORE_NAME } from "@/site";
import { categoryHref } from "./catalog-href";

type CategoryNode = components["schemas"]["CategoryNode"];

// A department of „Wszystkie działy” shows at most this many of its categories, as the template.
const CATEGORIES_PER_DEPARTMENT = 5;

const SERVICE = [...SERVICE_LINKS, { href: "/konto/zamowienia", label: "Moje zamówienia" }] as const;

const heading = "text-base font-bold tracking-tight";
const link = "inline-flex min-h-9 items-center text-ui leading-[1.7] text-soft-foreground wrap-anywhere hover:text-primary lg:min-h-0 lg:py-1.25";

function LinkColumn({ title, links }: { title: string; links: readonly { href: string; label: string }[] }) {
  return (
    <nav aria-label={title}>
      <h2 className={`${heading} mb-2 lg:mb-2.75`}>{title}</h2>
      <ul>
        {links.map((item) => (
          <li key={item.href}>
            <Link href={item.href} prefetch={false} className={link}>
              {item.label}
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}

/**
 * The footer of every page, as in the template (docs/features/store-design/spec.md, „Stopka”): „Wszystkie działy” with
 * the departments and up to five of their categories (the tree the layout has already read for the header, so it asks
 * for nothing; six columns from `lg`, three from `md`, two on a phone, where the categories are left out), then the brand with a word on
 * the demo, „Obsługa klienta” and „Informacje”, and the bottom bar with the year and the source of the photos.
 * `categories` is `null` or empty when the tree could not be read: the footer then has no departments, and the
 * information links stay (legal-content L4).
 */
export function SiteFooter({ categories }: { categories: CategoryNode[] | null }) {
  return (
    <footer className="border-t border-border-soft bg-card">
      <div className="container-page">
        {categories !== null && categories.length > 0 && (
          <nav aria-label="Wszystkie działy" className="border-b border-border pt-14 pb-12">
            <h2 className="mb-7 text-xl leading-[1.15] font-semibold tracking-[-0.02em]">Wszystkie działy</h2>
            <ul className="grid grid-cols-2 gap-x-6 gap-y-1 md:grid-cols-3 md:gap-y-10 lg:grid-cols-6">
              {categories.map((department) => (
                <li key={department.id} className="min-w-0">
                  <Link href={categoryHref(department.path)} prefetch={false} className={`${heading} inline-flex min-h-11 items-center wrap-anywhere hover:text-primary md:mb-2 md:min-h-0`}>
                    {department.name}
                  </Link>
                  {department.children.length > 0 && (
                    <ul className="max-md:hidden">
                      {department.children.slice(0, CATEGORIES_PER_DEPARTMENT).map((category) => (
                        <li key={category.id}>
                          <Link href={categoryHref(category.path)} prefetch={false} className={link}>
                            {category.name}
                          </Link>
                        </li>
                      ))}
                    </ul>
                  )}
                </li>
              ))}
            </ul>
          </nav>
        )}
        <div className="grid gap-x-8 gap-y-10 pt-12 pb-14 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
          <div className="sm:col-span-2 lg:col-span-1">
            <Brand />
            <p className="mt-5 max-w-[36ch] text-base leading-[1.7] text-soft-foreground">
              {STORE_NAME} to sklep demonstracyjny: produkty, ceny i stany są przykładowe, a płatności symulowane.
            </p>
          </div>
          <LinkColumn title="Obsługa klienta" links={SERVICE} />
          <LinkColumn title="Informacje" links={ABOUT_LINKS} />
        </div>
      </div>
      <div className="border-t border-border">
        <p className="container-page py-6 text-base text-muted-foreground">
          © {new Date().getFullYear()} {STORE_NAME} <span aria-hidden="true">·</span> Zdjęcia: Unsplash
        </p>
      </div>
    </footer>
  );
}
