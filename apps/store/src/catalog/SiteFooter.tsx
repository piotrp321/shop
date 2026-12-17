import Link from "next/link";
import type { components } from "@/api/schema";
import { Brand } from "@/components/Brand";
import { ABOUT_LINKS, SERVICE_LINKS } from "@/legal/info-links";
import { STORE_NAME } from "@/site";
import { categoryHref } from "./catalog-href";
import { FooterSection } from "./FooterSection";

type CategoryNode = components["schemas"]["CategoryNode"];

// A department of „Wszystkie działy” shows at most this many of its categories, as the template.
const CATEGORIES_PER_DEPARTMENT = 5;

const SERVICE = [...SERVICE_LINKS, { href: "/konto/zamowienia", label: "Moje zamówienia" }] as const;

const heading = "text-base font-bold tracking-tight";
// The links of the template: 15/24, 10 px apart.
const list = "flex flex-col gap-2.5";
const link = "inline-block text-ui leading-6 text-soft-foreground wrap-anywhere hover:text-primary";

function Links({ links }: { links: readonly { href: string; label: string; phoneOnly?: boolean }[] }) {
  return (
    <ul className={list}>
      {links.map((item) => (
        <li key={item.href} className={item.phoneOnly ? "md:hidden" : undefined}>
          <Link href={item.href} prefetch={false} className={link}>
            {item.label}
          </Link>
        </li>
      ))}
    </ul>
  );
}

/**
 * The footer of every page, as in the template (docs/features/store-design/spec.md, „Stopka”): „Wszystkie działy” with
 * the departments and up to five of their categories (the tree the layout has already read for the header, so it asks
 * for nothing; seven columns from `xl`, so the seven departments of the demo make one row, four from `md`), then the brand with a word on the demo, „Obsługa klienta” and
 * „Informacje”, and the bottom bar with the year and the source of the photos. On a phone every column is a section
 * that opens (`FooterSection`). `categories` is `null` or empty when the tree could not be read: the footer then has no
 * departments, and the information links stay (legal-content L4).
 */
export function SiteFooter({ categories }: { categories: CategoryNode[] | null }) {
  return (
    <footer className="border-t border-border-soft bg-card">
      <div className="container-page">
        {categories !== null && categories.length > 0 && (
          <section aria-labelledby="footer-departments" className="border-b border-border pt-14 pb-12">
            <h2 id="footer-departments" className="mb-7 text-xl leading-[1.15] font-semibold tracking-[-0.02em]">
              Wszystkie działy
            </h2>
            <div className="grid md:grid-cols-4 md:gap-x-8 md:gap-y-10 xl:grid-cols-7 xl:gap-x-6">
              {categories.map((department) => (
                <FooterSection
                  key={department.id}
                  label={department.name}
                  heading={
                    <Link href={categoryHref(department.path)} prefetch={false} className={`${heading} mb-4 inline-block wrap-anywhere hover:text-primary`}>
                      {department.name}
                    </Link>
                  }
                >
                  <Links
                    links={[
                      // On a phone the name opens the section, so the department itself is its first link.
                      { href: categoryHref(department.path), label: "Wszystko z działu", phoneOnly: true },
                      ...department.children.slice(0, CATEGORIES_PER_DEPARTMENT).map((category) => ({ href: categoryHref(category.path), label: category.name })),
                    ]}
                  />
                </FooterSection>
              ))}
            </div>
          </section>
        )}
        <div className="grid gap-x-8 gap-y-10 pt-12 pb-14 lg:grid-cols-[minmax(0,2fr)_minmax(0,2fr)]">
          <div>
            <Brand />
            <p className="mt-5 max-w-[36ch] text-base leading-[1.7] text-soft-foreground">
              {STORE_NAME} to sklep demonstracyjny: produkty, ceny i stany są przykładowe, a płatności symulowane.
            </p>
          </div>
          <div className="grid md:grid-cols-2 md:gap-x-8">
            {[
              { title: "Obsługa klienta", links: SERVICE },
              { title: "Informacje", links: ABOUT_LINKS },
            ].map((column) => (
              <FooterSection key={column.title} label={column.title} heading={<h2 className={`${heading} mb-4`}>{column.title}</h2>}>
                <Links links={column.links} />
              </FooterSection>
            ))}
          </div>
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
