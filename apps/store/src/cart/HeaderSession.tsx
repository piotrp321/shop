"use client";

import Link from "next/link";
import { ShoppingCartIcon } from "lucide-react";
import { createContext, type ReactNode, useContext, useEffect, useState, useSyncExternalStore } from "react";
import { HeaderAccount } from "@/account/header-account";
import { subscribeToSession } from "@/account/session-events";
import { type AccountSessionResult, type CartResult, type CartSummaryBody, loadAccountSession, loadCartSummary } from "@/api/client";
import { subscribeToCartChanges } from "./events";
import { startWishlist } from "@/wishlist/wishlist-store";
import { hasPresenceMarker } from "@/lib/presence-marker";
import { MERGE_TRUNCATED } from "./messages";

const CartCount = createContext<number | null>(null);

const GUEST_ACCOUNT: AccountSessionResult = { status: "ok", session: null };
const subscribeToNothing = () => () => {};

/**
 * What the header shows of the session, read once per page in the browser from `/api/cart/summary` (one request of the
 * header) when the presence marker says the browser may have a cart or a session; without it the header is the one of an
 * empty cart and nobody signed in, and no request is sent (the cart and the session are `HttpOnly`, so only the marker
 * tells the script; `src/lib/presence-marker.ts`): the number of units of the cart for `CartLink`, the account for `AccountMenu` (`HeaderAccount`) and the notice
 * of a guest cart that did not fit into the customer's at the login. The catalog HTML stays the same for everybody. The
 * number follows the cart through the change event; when it cannot be loaded it is hidden and the link stays. When the
 * summary has no account, the account is read from `/auth/session`. A session another part of the page read later
 * (`announceSession`: every read of the session by the checkout, and its 401 that ended the session) replaces it, also
 * when the header's read answers after it; it is kept here, not in `AccountMenu`, so a menu mounted later (the drawer
 * of a phone) shows it too.
 *
 * Wraps the rows of the header (`children`) and renders the notice after them, over the whole width in the flow, so the
 * notice is the last element of the header in the document, as it is the last row on the screen and never covers the page.
 */
export function HeaderSession({ children }: { children?: ReactNode }) {
  const [countRead, setItemCount] = useState<number | null>(null);
  const [notice, setNotice] = useState<CartSummaryBody["notice"]>(null);
  const [readAccount, setAccount] = useState<AccountSessionResult | null>(null);
  // Without the marker the header is what the summary of a guest without a cart says, from the first render in the browser
  // (the server HTML and the hydration still show the header before anything is known).
  const hasMarker = useSyncExternalStore(subscribeToNothing, () => hasPresenceMarker(document.cookie), () => null);
  const itemCount = countRead ?? (hasMarker === false ? 0 : null);
  const account = readAccount ?? (hasMarker === false ? GUEST_ACCOUNT : null);

  useEffect(() => {
    let active = true;
    // A change of the cart or a session announced while the summary was loading is newer than the summary.
    let changed = false;
    let announced = false;
    if (hasPresenceMarker(document.cookie)) {
      void loadCartSummary().then((result) => {
        if (!active) return;
        const read = accountOf(result);
        if (read) {
          if (!announced) setAccount(read);
        } else {
          void loadAccountSession().then((session) => {
            if (active && !announced) setAccount(session);
          });
        }
        if (result.status !== "ok") return;
        setNotice(result.data.notice);
        if (!changed) setItemCount(result.data.itemCount);
      });
    }
    const unsubscribe = subscribeToCartChanges((count) => {
      changed = true;
      setItemCount(count);
    });
    const unsubscribeSession = subscribeToSession((session) => {
      announced = true;
      setAccount({ status: "ok", session });
    });
    return () => {
      active = false;
      unsubscribe();
      unsubscribeSession();
    };
  }, []);

  // Who is signed in decides where the favourites live (the browser or the account).
  useEffect(() => {
    if (account?.status === "ok") startWishlist(account.session);
  }, [account]);

  return (
    <HeaderAccount value={account}>
      <CartCount value={itemCount}>
        {children}
        {notice === "merge_truncated" ? (
          <div className="container-page pb-3">
            <p role="status" className="rounded-md border border-input bg-card px-3.5 py-2 text-sm text-foreground">
              {MERGE_TRUNCATED}
            </p>
          </div>
        ) : null}
      </CartCount>
    </HeaderAccount>
  );
}

/**
 * The cart of the header as in the template: a blue button (48 px from `lg`, 44 px below) with the icon, the number of
 * units in a white badge over it and, from `lg`, the word „Koszyk”. The summary has no total of the cart, so the
 * template's amount is not shown (a deviation of the specification).
 */
export function CartLink() {
  const itemCount = useContext(CartCount);
  return (
    <Link
      href="/cart"
      prefetch={false}
      className="inline-flex h-11 min-w-12.5 shrink-0 items-center justify-center gap-2.5 rounded-md bg-primary px-3.5 text-ui leading-6 font-semibold text-primary-foreground hover:bg-primary-hover lg:ml-1.5 lg:h-12 lg:gap-3 lg:group-data-stuck/header:h-10.5 lg:pr-4.5 lg:pl-4 lg:font-bold"
    >
      <span className="relative inline-flex">
        <ShoppingCartIcon aria-hidden className="size-5.5 lg:size-6" />
        {itemCount === null ? null : (
          <span
            data-testid="cart-count"
            aria-hidden
            className="absolute -top-1.75 -right-2.5 inline-grid max-lg:-top-1 max-lg:-right-2 h-4.5 min-w-4.5 place-items-center rounded-full bg-card px-1.25 text-2xs leading-4.5 font-bold text-primary ring-2 ring-primary"
          >
            {itemCount}
          </span>
        )}
      </span>
      <span className="sr-only lg:not-sr-only">Koszyk</span>
      {/* The number sits on the icon, but a screen reader hears it after the name: „Koszyk 3”. */}
      {itemCount === null ? null : (
        <>
          {" "}
          <span className="sr-only">{itemCount}</span>
        </>
      )}
    </Link>
  );
}

/**
 * A 401 ended the session (the BFF cleared its cookie): nobody is signed in. Any other failure (the cart's API, the
 * network) and a summary without `session` (the account could not be read, or an older replica answered) say nothing
 * of the session: `null`, and the badge reads the account from `/auth/session`, so that a failure of the cart does not
 * take the login link or the logout away.
 */
function accountOf(result: CartResult<CartSummaryBody>): AccountSessionResult | null {
  if (result.status === "ok") return result.data.session === undefined ? null : { status: "ok", session: result.data.session };
  return result.status === "unauthorized" ? { status: "ok", session: null } : null;
}
