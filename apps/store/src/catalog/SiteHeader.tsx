import Link from "next/link";
import { InfoIcon, StoreIcon } from "lucide-react";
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
import { WishlistLink } from "@/wishlist/WishlistLink";
import { StickyHeader } from "./StickyHeader";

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
    <StickyHeader>
      <div className="hidden h-8.5 border-b border-border-soft bg-soft lg:block">
        <div className="container-page flex h-full items-center justify-between gap-6 text-xs text-soft-foreground">
          <p className="flex items-center gap-2">
            <StoreIcon aria-hidden className="size-3.5" />
            Sklep demonstracyjny: płatności są symulowane
          </p>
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
        <div className="container-page flex min-h-17 items-center gap-2 lg:relative lg:min-h-21 lg:gap-4">
          <div className="shrink-0 lg:mr-4 lg:w-46">
            <Brand />
          </div>
          <div className="flex flex-1 items-center justify-end lg:mr-2 lg:justify-start">{search}</div>
          {/* z-10: the cart must stay above the relative navigation row that follows (#1397). When the header is stuck, from `lg` the account (its icon only) and the cart fade in at the end of the row of the departments, as the template; „O demo” gives them its place. */}
          <div className="flex items-center gap-3 max-[23rem]:gap-1 lg:gap-1.5 lg:group-data-stuck/header:absolute lg:group-data-stuck/header:top-full lg:group-data-stuck/header:right-(--gutter) lg:group-data-stuck/header:z-10 lg:group-data-stuck/header:h-14 lg:group-data-stuck/header:animate-[fade-in_240ms_var(--ease-out)]">
            <div className="hidden lg:block">
              <Suspense fallback={null}>
                <AccountMenu />
              </Suspense>
            </div>
            <WishlistLink />
            <CartLink />
            <MobileMenu departments={departments} />
          </div>
        </div>
        <div className="hidden border-y border-border-soft lg:block">
          <nav aria-label="Działy" className="relative container-page flex min-h-13.5 items-center">
            {departments.length > 0 && (
              <>
                <DepartmentsMenu departments={departments} />
                <DepartmentLinks departments={departments} />
              </>
            )}
            <Link href="/o-demo" prefetch={false} className="-mr-3.5 ml-auto inline-flex group-data-stuck/header:invisible h-10 shrink-0 items-center gap-2 rounded-sm px-3.5 text-ui leading-6 font-medium text-soft-foreground hover:bg-soft hover:text-foreground">
              <InfoIcon aria-hidden className="size-5 text-primary" />
              O demo
            </Link>
          </nav>
        </div>
      </HeaderSession>
    </StickyHeader>
  );
}
