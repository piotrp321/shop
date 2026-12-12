"use client";

import { useWishlist } from "./wishlist-store";

/** The announcement of the last change of the favourites for screen readers (one per page, in the layout of the page). */
export function WishlistLive() {
  const { message, seq } = useWishlist();
  return (
    <p role="status" aria-live="polite" className="sr-only">
      {message}
      {seq % 2 === 0 ? "" : " "}
    </p>
  );
}
