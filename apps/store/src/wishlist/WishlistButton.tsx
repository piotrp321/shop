"use client";

import { HeartIcon } from "lucide-react";
import { cn } from "@/lib/utils";
import { toggleWishlist, useWishlist } from "./wishlist-store";

/**
 * The heart of a product (tile and product card): the round action button of the template (44 px, white, dark on
 * hover, the accent colour and a filled heart when pressed; on the tile as the template places it). It is a toggle (`aria-pressed`); it is only drawn once the
 * browser knows the favourites, so the HTML of a page is the same for everybody (docs/features/wishlist/spec.md, D6).
 */
export function WishlistButton({ productId, name, placement }: { productId: string; name: string; placement: "tile" | "card" }) {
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
        "absolute z-10 inline-grid place-items-center rounded-full bg-card text-foreground transition-[background-color,color,opacity,translate] duration-200 hover:bg-foreground hover:text-background aria-pressed:text-primary aria-pressed:hover:text-background",
        placement === "tile"
          ? // The actions of the template: bottom left, 44 px, shown by the hover or the focus of the card; on a touch screen and
            // below 768 px bottom right, 40 px, always there.
            "right-2.5 bottom-2.5 size-10 [@media(hover:hover)_and_(min-width:48rem)]:right-auto [@media(hover:hover)_and_(min-width:48rem)]:bottom-3 [@media(hover:hover)_and_(min-width:48rem)]:left-3 [@media(hover:hover)_and_(min-width:48rem)]:size-11 [@media(hover:hover)_and_(min-width:48rem)]:translate-y-3 [@media(hover:hover)_and_(min-width:48rem)]:opacity-0 [@media(hover:hover)_and_(min-width:48rem)]:group-focus-within/tile:translate-y-0 [@media(hover:hover)_and_(min-width:48rem)]:group-focus-within/tile:opacity-100 [@media(hover:hover)_and_(min-width:48rem)]:group-hover/tile:translate-y-0 [@media(hover:hover)_and_(min-width:48rem)]:group-hover/tile:opacity-100"
          : // Next to the round zoom sign of the gallery (template: top right, 20 px in, 44 px), 8 px apart.
            "top-5 right-18 size-11 shadow-card",
      )}
    >
      <HeartIcon aria-hidden className={cn(placement === "tile" ? "size-4 [@media(hover:hover)_and_(min-width:48rem)]:size-4.5" : "size-5", saved && "fill-current")} />
    </button>
  );
}
