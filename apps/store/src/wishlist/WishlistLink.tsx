"use client";

import { HeartIcon } from "lucide-react";
import Link from "next/link";
import { useWishlist } from "./wishlist-store";

/** The heart of the header with the number of favourites, as `shop-action--wishlist` of the template; hidden until the browser knows the list. */
export function WishlistLink() {
  const { ready, ids } = useWishlist();
  return (
    <Link
      href="/ulubione"
      prefetch={false}
      className="relative inline-flex size-11 shrink-0 items-center justify-center rounded-md text-foreground hover:bg-soft max-[23rem]:size-9 lg:size-12"
    >
      <HeartIcon aria-hidden className="size-5.5 lg:size-6" />
      {ready && ids.length > 0 ? (
        <span aria-hidden data-testid="wishlist-count" className="absolute top-1.25 left-6.5 inline-grid h-4.5 min-w-4.5 place-items-center rounded-full bg-primary px-1.25 text-2xs leading-4.5 font-bold text-primary-foreground ring-2 ring-background max-[23rem]:left-5 lg:left-7">
          {ids.length}
        </span>
      ) : null}
      <span className="sr-only">{ready && ids.length > 0 ? `Ulubione, produkty: ${ids.length}` : "Ulubione"}</span>
    </Link>
  );
}
