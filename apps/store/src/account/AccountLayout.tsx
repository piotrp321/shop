"use client";

import { LogOutIcon, type LucideIcon, MapPinIcon, PackageIcon, ReceiptTextIcon, UserCogIcon } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import type { ReactNode } from "react";
import { NotFoundView } from "@/components/NotFoundView";
import { Panel, ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { cn } from "@/lib/utils";
import { ADDRESSES_PATH } from "./AddressesPage";
import { BILLING_DETAILS_PATH } from "./BillingDetailsPage";
import { HISTORY_PATH } from "./order-format";

/** A link of the account menu as the template's `.account-nav a`; the current page tinted primary. */
const NAV_ITEM =
  "flex w-full items-center gap-3 rounded-lg px-3.5 py-2.5 text-ui font-medium whitespace-nowrap text-soft-foreground transition-colors hover:bg-muted hover:text-foreground aria-[current=page]:bg-chip aria-[current=page]:font-semibold aria-[current=page]:text-chip-foreground";

const PAGES: { href: string; label: string; icon: LucideIcon }[] = [
  { href: HISTORY_PATH, label: "Zamówienia", icon: PackageIcon },
  { href: ADDRESSES_PATH, label: "Adresy", icon: MapPinIcon },
  { href: BILLING_DETAILS_PATH, label: "Dane do faktury", icon: ReceiptTextIcon },
];

/**
 * The account pages as the account of the template (`demo-megastore-1-account`): the head „Moje konto”, the menu of the
 * account in a panel to the left (a scrolling row below `lg`) and the page to its right, under its own h2. A deployment
 * without customer accounts answers these addresses with the 404 view and never reads the account (#848); until the
 * switches are read the page waits, so it does not send a visitor to the login first.
 */
export function AccountLayout({ children }: { children: ReactNode }) {
  const { customerAccounts, loaded } = useSiteSwitches();
  const pathname = usePathname();

  if (loaded && !customerAccounts) {
    return <NotFoundView />;
  }

  return (
    <ScreenMain>
      <ScreenHead crumbs={[{ name: "Moje konto" }]} lead="Zamówienia, adresy, dane do faktury i dane konta w jednym miejscu.">
        <ScreenTitle>Moje konto</ScreenTitle>
      </ScreenHead>
      <ScreenBody className="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-8">
        <aside className="min-w-0 lg:col-span-3">
          <Panel className="p-2 lg:sticky lg:top-[calc(3.5rem+1.5rem)] lg:p-3">
            <nav aria-label="Konto">
              <ul className="flex gap-1 overflow-x-auto [scrollbar-width:none] lg:flex-col lg:overflow-visible">
                {PAGES.map(({ href, label, icon: Icon }) => (
                  <li key={href}>
                    <Link href={href} prefetch={false} aria-current={pathname.startsWith(href) ? "page" : undefined} className={NAV_ITEM}>
                      <Icon aria-hidden className="size-5" />
                      {label}
                    </Link>
                  </li>
                ))}
                <li>
                  {/* A full load: /auth/account sends the browser on to the account console of Keycloak. */}
                  {/* eslint-disable-next-line @next/next/no-html-link-for-pages -- route handler, not a page: the catch-all app/[...path] matches every path, and /auth/* needs a full load */}
                  <a href="/auth/account" className={NAV_ITEM}>
                    <UserCogIcon aria-hidden className="size-5" />
                    Dane konta i usunięcie konta
                  </a>
                </li>
                <li>
                  <form method="post" action="/auth/logout">
                    <button type="submit" className={cn(NAV_ITEM, "cursor-pointer")}>
                      <LogOutIcon aria-hidden className="size-5" />
                      Wyloguj się
                    </button>
                  </form>
                </li>
              </ul>
            </nav>
          </Panel>
        </aside>
        <div className="flex min-w-0 flex-col gap-6 lg:col-span-9">
          {loaded ? children : <p className="text-muted-foreground">Wczytywanie…</p>}
        </div>
      </ScreenBody>
    </ScreenMain>
  );
}
