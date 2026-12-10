"use client";

import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";
import { LogOutIcon, PackageIcon, UserIcon } from "lucide-react";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { useHeaderAccount } from "./header-account";

// The header (from `lg`): the 24 px icon and the word, 48 px, 15/600, the soft grey under the pointer, as „Sign In” of
// the template. The drawer of a phone: rows
// over its width.
const LINK = {
  header: "inline-flex h-12 items-center gap-2.5 rounded-md pr-4 pl-3.5 text-ui leading-6 font-semibold hover:bg-soft max-[90rem]:w-12 max-[90rem]:justify-center max-[90rem]:px-0 group-data-stuck/header:w-12 group-data-stuck/header:justify-center group-data-stuck/header:px-0",
  drawer: "flex min-h-11 w-full items-center gap-3 text-ui font-medium hover:text-primary",
} as const;
// The label of a link of the header: only for screen readers below 1440 px and when the header is stuck (an icon then).
const HEADER_LABEL = "max-[90rem]:sr-only group-data-stuck/header:sr-only";

/**
 * Account box in the header (from `lg`) and in the menu drawer of a phone (`variant="drawer"`). Shows the session the header read in the browser with the summary of the cart
 * (`HeaderAccount` of `HeaderSession`), so the catalog HTML stays the same for everybody. Shows nothing while loading or
 * when the session cannot be checked (`HeaderSession` also keeps a session another part of the page announced). A store
 * without customer accounts (`customerAccounts` of `/api/site`) has no login link; the link also waits for the switches,
 * so it never shows up and disappears. `onNavigate` closes the drawer when „Moje zamówienia” is followed.
 */
export function AccountMenu({ variant = "header", onNavigate }: { variant?: "header" | "drawer"; onNavigate?: () => void }) {
  const pathname = usePathname();
  const searchParams = useSearchParams();
  const { customerAccounts, loaded } = useSiteSwitches();
  const result = useHeaderAccount();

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
        <UserIcon aria-hidden className={variant === "header" ? "size-6" : "size-5.5"} />
        <span className={variant === "header" ? HEADER_LABEL : undefined}>Zaloguj się</span>
      </a>
    );
  }

  return (
    <div className={variant === "header" ? "flex items-center gap-1" : "flex flex-col"}>
      <span className="sr-only">Zalogowany jako {result.session.name}</span>
      <Link href="/konto/zamowienia" prefetch={false} onClick={onNavigate} className={LINK[variant]}>
        <PackageIcon aria-hidden className={variant === "header" ? "size-6" : "size-5.5"} />
        <span className={variant === "header" ? HEADER_LABEL : undefined}>Moje zamówienia</span>
      </Link>
      <form method="post" action="/auth/logout">
        <button type="submit" title={variant === "header" ? "Wyloguj się" : undefined} className={variant === "header" ? "inline-grid size-12 place-items-center rounded-md hover:bg-soft" : LINK.drawer}>
          <LogOutIcon aria-hidden className={variant === "header" ? "size-6" : "size-5"} />
          <span className={variant === "header" ? "sr-only" : undefined}>Wyloguj się</span>
        </button>
      </form>
    </div>
  );
}
