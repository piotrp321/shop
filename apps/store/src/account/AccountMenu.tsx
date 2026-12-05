"use client";

import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";
import { LogOutIcon, PackageIcon, UserIcon } from "lucide-react";
import { useEffect, useState } from "react";
import type { AccountSession, AccountSessionResult } from "@/api/client";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { Button } from "@/components/ui/button";
import { useHeaderAccount } from "./header-account";
import { subscribeToSession } from "./session-events";

const accountLink =
  "inline-flex min-h-11 min-w-11 items-center justify-center gap-2 px-2.5 text-ui underline-offset-4 hover:underline";

/**
 * Account box in the header. Shows the session the header read in the browser with the summary of the cart
 * (`HeaderAccount` of `CartBadge`), so the catalog HTML stays the same for everybody. Shows nothing while loading or
 * when the session cannot be checked. A store without customer
 * accounts (`customerAccounts` of `/api/site`) has no login link; the link also waits for the switches, so it never
 * shows up and disappears. A session another part of the page read later (`announceSession`: every read of the
 * session by the checkout, and its 401 that ended the session) replaces it, also when the header's read answers after it,
 * so that on the checkout the header shows the buyer the checkout shows.
 */
export function AccountMenu() {
  const pathname = usePathname();
  const searchParams = useSearchParams();
  const { customerAccounts, loaded } = useSiteSwitches();
  const read = useHeaderAccount();
  const [announced, setAnnounced] = useState<{ session: AccountSession } | null>(null);

  useEffect(() => subscribeToSession((session) => setAnnounced({ session })), []);

  const result: AccountSessionResult | null = announced ? { status: "ok", session: announced.session } : read;

  if (result?.status !== "ok") {
    return null;
  }

  if (result.session === null) {
    if (!loaded || !customerAccounts) {
      return null;
    }
    const query = searchParams.toString();
    const returnTo = query ? `${pathname}?${query}` : pathname;
    return (
      <a href={`/auth/login?returnTo=${encodeURIComponent(returnTo)}`} className={accountLink}>
        <UserIcon aria-hidden className="size-5" />
        {/* The word is shown where the row has room for it (from 90rem); below it the link is the icon. */}
        <span className="sr-only min-[90rem]:not-sr-only">Zaloguj się</span>
      </a>
    );
  }

  // Icons at every width, with the words for screen readers and as the tooltip (`title`): the three controls of a
  // customer (the name, the orders, logout) do not fit with their words into the one row of the header (the cart, the
  // search and the departments are in it), and the 44 px targets stay.
  return (
    <div className="flex items-center">
      <span className="sr-only">Zalogowany jako {result.session.name}</span>
      <Link href="/konto/zamowienia" prefetch={false} title="Moje zamówienia" className={accountLink}>
        <PackageIcon aria-hidden className="size-5" />
        <span className="sr-only">Moje zamówienia</span>
      </Link>
      <form method="post" action="/auth/logout">
        <Button type="submit" variant="ghost" size="sm" title="Wyloguj się" className="h-11 min-w-11 px-2.5">
          <LogOutIcon aria-hidden />
          <span className="sr-only">Wyloguj się</span>
        </Button>
      </form>
    </div>
  );
}
