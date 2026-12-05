"use client";

import Link from "next/link";
import { ShoppingCartIcon } from "lucide-react";
import { type ReactNode, useEffect, useState } from "react";
import { HeaderAccount } from "@/account/header-account";
import { type AccountSessionResult, type CartResult, type CartSummaryBody, loadAccountSession, loadCartSummary } from "@/api/client";
import { subscribeToCartChanges } from "./events";
import { MERGE_TRUNCATED } from "./messages";

/**
 * "Koszyk" link of the header with the number of units. The number is loaded in the browser from `/api/cart/summary`,
 * so the catalog HTML stays the same for everybody, and follows the cart through the change event. When it cannot be
 * loaded the number is hidden and the link stays. The summary carries the account of the session too, which the badge
 * gives its children (`HeaderAccount`, read by `AccountMenu`): one request of the header per page. The summary carries
 * the notice of a guest cart that did not fit into the customer's at the login once; the badge shows it as a row of the header under the others (full width, in
 * the flow, so it never covers the page).
 *
 * Renders the link of the cart, then `children` (what the header puts after the cart in the row: the account and the
 * search), then, when there is a notice, the row of the notice, so the notice is the last element of the header in the
 * document, as it is the last row on the screen. They are all children of the header grid.
 */
export function CartBadge({ children }: { children?: ReactNode }) {
  const [itemCount, setItemCount] = useState<number | null>(null);
  const [notice, setNotice] = useState<CartSummaryBody["notice"]>(null);
  const [account, setAccount] = useState<AccountSessionResult | null>(null);

  useEffect(() => {
    let active = true;
    // A change announced while the summary was loading is newer than the summary.
    let changed = false;
    void loadCartSummary().then((result) => {
      if (!active) return;
      const read = accountOf(result);
      if (read) {
        setAccount(read);
      } else {
        void loadAccountSession().then((session) => {
          if (active) setAccount(session);
        });
      }
      if (result.status !== "ok") return;
      setNotice(result.data.notice);
      if (!changed) setItemCount(result.data.itemCount);
    });
    const unsubscribe = subscribeToCartChanges((count) => {
      changed = true;
      setItemCount(count);
    });
    return () => {
      active = false;
      unsubscribe();
    };
  }, []);

  return (
    <HeaderAccount value={account}>
      <Link
        href="/cart"
        prefetch={false}
        className="relative inline-flex min-h-11 min-w-11 items-center justify-center gap-2 px-2.5 text-ui underline-offset-4 [grid-area:cart] hover:underline"
      >
        <ShoppingCartIcon aria-hidden className="size-5" />
        {/* The word is shown where the row has room for it (from 90rem); below it the cart is the icon (and the count over it). */}
        <span className="sr-only min-[90rem]:not-sr-only">Koszyk</span>
        {itemCount === null ? null : (
          <span
            data-testid="cart-count"
            className="absolute top-0.5 right-0 inline-grid h-5.5 min-w-5.5 place-items-center rounded-full bg-primary px-1.5 text-xs font-bold text-primary-foreground min-[90rem]:static"
          >
            {itemCount}
          </span>
        )}
      </Link>
      {children}
      {notice === "merge_truncated" ? (
        // The row under the others (the third on a phone, the second on a wide screen), over the whole width.
        <p role="status" className="col-span-full row-start-3 border border-input bg-card px-3.5 py-2 text-sm text-foreground lg:row-start-2">
          {MERGE_TRUNCATED}
        </p>
      ) : null}
    </HeaderAccount>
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
