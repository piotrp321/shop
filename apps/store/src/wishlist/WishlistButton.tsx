"use client";

import { HeartIcon } from "lucide-react";
import { cn } from "@/lib/utils";
import { toggleWishlist, useWishlist } from "./wishlist-store";

/**
 * The heart of a product (tile and product card): the round action button of the template (44 px, white, dark on
 * hover, the accent colour and a filled heart when pressed). It is a toggle (`aria-pressed`); it is only drawn once the
 * browser knows the favourites, so the HTML of a page is the same for everybody (docs/features/wishlist/spec.md, D6).
 */
export function WishlistButton({ productId, name, className }: { productId: string; name: string; className?: string }) {
  const { ready, ids } = useWishlist();
  if (!ready) return null;
  const saved = ids.includes(productId.toLowerCase());
  return (
    <button
      type="button"
      aria-pressed={saved}
      aria-label={`Ulubione: ${name}`}
      title={saved ? "Usuń z ulubionych" : "Dodaj do ulubionych"}
      onClick={() => toggleWishlist(productId, name)}
      className={cn(
        "inline-grid size-11 place-items-center rounded-full bg-card text-foreground shadow-card transition-colors hover:bg-foreground hover:text-background aria-pressed:text-primary aria-pressed:hover:text-background",
        className,
      )}
    >
      <HeartIcon aria-hidden className={cn("size-5", saved && "fill-current")} />
    </button>
  );
}
