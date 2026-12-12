"use client";

import { useEffect, useState } from "react";
import { Alert } from "@/components/ui/alert";
import { useWishlist } from "./wishlist-store";

const SHOWN_MS = 8000;

/**
 * The last change of the favourites (one per page, in the layout of the page): a screen reader hears every one, and a
 * refusal (the limit, a write that failed) is also shown to everybody for a few seconds.
 */
export function WishlistLive() {
  const { message, error, seq } = useWishlist();
  const [hiddenSeq, setHiddenSeq] = useState(0);
  const shown = error && message !== "" && hiddenSeq !== seq;

  useEffect(() => {
    if (!shown) return;
    const timer = window.setTimeout(() => setHiddenSeq(seq), SHOWN_MS);
    return () => window.clearTimeout(timer);
  }, [shown, seq]);

  return (
    <>
      <p role="status" aria-live="polite" className="sr-only">
        {error ? "" : message}
        {seq % 2 === 0 ? "" : " "}
      </p>
      {shown ? (
        <Alert variant="destructive" className="fixed inset-x-4 bottom-4 z-50 w-auto shadow-lg sm:left-auto sm:max-w-sm">
          {message}
        </Alert>
      ) : null}
    </>
  );
}
