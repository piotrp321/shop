import Link from "next/link";
import { type ReactNode, Suspense } from "react";
import { AccountMenu } from "@/account/AccountMenu";
import type { components } from "@/api/schema";
import { CartLink, HeaderSession } from "@/cart/HeaderSession";
import { Brand } from "@/components/Brand";
import { SERVICE_LINKS } from "@/legal/info-links";
import { DepartmentLinks } from "./DepartmentLinks";
import { DepartmentsMenu } from "./DepartmentsMenu";
import { menuDepartments } from "./menu";
import { MobileMenu } from "./MobileMenu";

type CategoryNode = components["schemas"]["CategoryNode"];

/**
 * The header of every page, as in the template (docs/features/store-design/spec.md, „Nagłówek”). From `lg` three rows:
 * the top bar (the note of the demo, the customer service links), the main row (the brand, the search, the account, the
 * cart) and the navigation row („Wszystkie działy”, the departments, „O demo”). Below `lg` one row: the brand, the search
 * button, the cart and the menu drawer. `categories` is `null` when the tree could not be read, and the header then has
 * no departments. Only the departments go to the Client Components, so the rest of the tree stays out of the HTML and
 * the RSC payload. `search` is the search box (`SearchBox`), the `@search` slot of the root layout, so that `/szukaj` can
 * put its phrase in. Nothing here depends on the session: `HeaderSession` reads it in the browser.
 *
 * The document order is the visual order at every width (WCAG 2.4.3); there are no `order` utilities or grid areas. The
 * notice of the cart (`HeaderSession`) is the last child, one more row in the flow, only when there is one.
 */
export function SiteHeader({ categories, search }: { categories: CategoryNode[] | null; search: ReactNode }) {
  const departments = categories === null ? [] : menuDepartments(categories);
  return (
    <header className="relative z-30 border-b border-border bg-background">
      <div className="hidden bg-soft lg:block">
        <div className="container-page flex min-h-8.5 items-center justify-between gap-6 text-xs text-soft-foreground">
          <p>Sklep demonstracyjny: płatności są symulowane</p>
          <ul className="flex items-center gap-6">
            {SERVICE_LINKS.map((link) => (
              <li key={link.href}>
                <Link href={link.href} prefetch={false} className="hover:text-foreground">
                  {link.label}
                </Link>
              </li>
            ))}
          </ul>
        </div>
      </div>
      <HeaderSession>
        <div className="container-page flex min-h-17 items-center gap-2 lg:min-h-21 lg:gap-6">
          <Brand />
          <div className="flex flex-1 items-center justify-end lg:justify-start lg:pl-5">{search}</div>
          <div className="hidden lg:block">
            <Suspense fallback={null}>
              <AccountMenu />
            </Suspense>
          </div>
          <CartLink />
          <MobileMenu departments={departments} />
        </div>
        <div className="hidden border-t border-border-soft lg:block">
          <nav aria-label="Działy" className="relative container-page flex min-h-14 items-center gap-6">
            {departments.length > 0 && (
              <>
                <DepartmentsMenu departments={departments} />
                <DepartmentLinks departments={departments} />
              </>
            )}
            <Link href="/o-demo" prefetch={false} className="ml-auto shrink-0 text-ui font-medium text-soft-foreground hover:text-foreground">
              O demo
            </Link>
          </nav>
        </div>
      </HeaderSession>
    </header>
  );
}
