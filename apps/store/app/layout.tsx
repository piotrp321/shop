import type { Metadata } from "next";
import { loadMenuCategories } from "@/catalog/category-tree";
import { SearchBox } from "@/catalog/SearchBox";
import { BackToTop } from "@/catalog/BackToTop";
import { SkipLink } from "@/components/SkipLink";
import { SiteFooter } from "@/catalog/SiteFooter";
import { WishlistLive } from "@/wishlist/WishlistLive";
import { SiteHeader } from "@/catalog/SiteHeader";
import { STORE_NAME } from "@/site";
import { readSiteSwitches } from "@/site-switches";
import { DemoNotice, SiteSwitchesProvider } from "@/components/SiteSwitches";
import { fontVariables } from "@/styles/fonts";
import "./globals.css";

// Every page is rendered at the request: the HTML is kept only by Varnish, never by Next.js (no ISR, no prerendering;
// docs/adr/storefront-framework.md, docs/features/frontend-cache/spec.md).
export const dynamic = "force-dynamic";

export const metadata: Metadata = {
  title: STORE_NAME,
  description: `Sklep internetowy ${STORE_NAME}`,
};

/**
 * `search` is the search box of the header (`app/@search`): on `/szukaj` with the phrase, elsewhere empty. The 404 page of
 * an address no route has gets no slot at all, so the layout puts in the empty box itself.
 */
export default async function RootLayout({ children, search }: LayoutProps<"/">) {
  // The tree is read once per request (shared with the page and its metadata) and serves the header and the footer. A
  // failure gives a header without the menu, so the pages that do not need the catalog (the cart) keep working; the
  // catalog pages read the same tree strictly (`loadCategoryTreeForRequest`), so they fail instead and Varnish keeps no
  // page without the menu.
  const categories = await loadMenuCategories();
  const switches = readSiteSwitches();
  return (
    <html lang="pl" className={fontVariables}>
      <body className="min-h-screen antialiased">
        <SkipLink />
        {/* The switches of the deployment are in the HTML: the same for every visitor, so Varnish keeps the page; the purge of a deployment refreshes them. */}
        <SiteSwitchesProvider switches={switches}>
          {/* The page grows, so the footer is at the bottom of a short page (the 404). The padding is the room for the demo bar pinned to the bottom of the window. */}
          <div className="flex min-h-screen flex-col pb-[var(--demo-notice-height,0px)]">
            <DemoNotice />
            <SiteHeader categories={categories} search={search ?? <SearchBox />} />
            {/* The target of SkipLink (its CONTENT_ID). */}
            <div id="tresc" tabIndex={-1} className="flex-1">
              {children}
            </div>
            <SiteFooter categories={categories} />
            <BackToTop />
            <WishlistLive />
          </div>
        </SiteSwitchesProvider>
      </body>
    </html>
  );
}
