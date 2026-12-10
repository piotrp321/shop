"use client";

import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";
import { LogOutIcon, PackageIcon, UserIcon } from "lucide-react";
import { useEffect, useState } from "react";
import type { AccountSession, AccountSessionResult } from "@/api/client";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { useHeaderAccount } from "./header-account";
import { subscribeToSession } from "./session-events";

// The header (from `lg`): the icon and the word, 48 px, 15/600 as „Sign In” of the template. The drawer of a phone: rows
// over its width.
const LINK = {
  header: "inline-flex min-h-12 items-center gap-2 rounded-md px-2.5 text-ui font-semibold hover:text-primary",
  drawer: "flex min-h-11 w-full items-center gap-3 text-ui font-medium hover:text-primary",
} as const;

/**
 * Account box in the header (from `lg`) and in the menu drawer of a phone (`variant="drawer"`). Shows the session the header read in the browser with the summary of the cart
 * (`HeaderAccount` of `HeaderSession`), so the catalog HTML stays the same for everybody. Shows nothing while loading or
 * when the session cannot be checked. A store without customer
 * accounts (`customerAccounts` of `/api/site`) has no login link; the link also waits for the switches, so it never
 * shows up and disappears. A session another part of the page read later (`announceSession`: every read of the
 * session by the checkout, and its 401 that ended the session) replaces it, also when the header's read answers after it,
 * so that on the checkout the header shows the buyer the checkout shows.
 */
export function AccountMenu({ variant = "header" }: { variant?: "header" | "drawer" }) {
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
      <a href={`/auth/login?returnTo=${encodeURIComponent(returnTo)}`} className={LINK[variant]}>
        <UserIcon aria-hidden className="size-5.5" />
        Zaloguj się
      </a>
    );
  }

  return (
    <div className={variant === "header" ? "flex items-center gap-1" : "flex flex-col"}>
      <span className="sr-only">Zalogowany jako {result.session.name}</span>
      <Link href="/konto/zamowienia" prefetch={false} className={LINK[variant]}>
        <PackageIcon aria-hidden className="size-5.5" />
        Moje zamówienia
      </Link>
      <form method="post" action="/auth/logout">
        <button type="submit" title={variant === "header" ? "Wyloguj się" : undefined} className={variant === "header" ? "inline-grid size-11 place-items-center rounded-full hover:bg-soft" : LINK.drawer}>
          <LogOutIcon aria-hidden className="size-5" />
          <span className={variant === "header" ? "sr-only" : undefined}>Wyloguj się</span>
        </button>
      </form>
    </div>
  );
}
