"use client";

import { HeartIcon } from "lucide-react";
import Link from "next/link";
import { useEffect, useState } from "react";
import { loadWishlistProducts, type WishlistProduct } from "@/api/client";
import { ProductTile } from "@/catalog/ProductTile";
import { PageHero } from "@/components/PageHero";
import { Button } from "@/components/ui/button";
import { forgetWishlist, useWishlist } from "./wishlist-store";

const PAGE = 48;
const TILE_SIZES = "(min-width: 1024px) 25vw, 50vw";

/**
 * „Ulubione”: the favourites of a guest (from the browser) or of the signed-in customer (from the account), as the grid
 * of tiles of the template (docs/features/wishlist/spec.md). The tiles and offers (prices, promotions, availability)
 * are the API's, read 48 at a time; the page shows what the list holds, so a product removed with its heart leaves the
 * page at once. „Do koszyka” and the variant choice are those of the tile; adding to the cart keeps the favourite.
 */
export function FavouritesPage() {
  const { ready, ids, stale } = useWishlist();
  const [loaded, setLoaded] = useState<Record<string, WishlistProduct>>({});
  // The ids that came back without a product (gone from the catalog): not asked for again.
  const [missing, setMissing] = useState<ReadonlySet<string>>(new Set());
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  const wanted = ids.filter((id) => loaded[id] === undefined && !missing.has(id));
  const batch = wanted.slice(0, PAGE).join(",");

  useEffect(() => {
    if (batch === "") return;
    let active = true;
    const asked = batch.split(",");
    void loadWishlistProducts(asked).then((result) => {
      if (!active) return;
      if (result.status !== "ok") {
        setFailed(true);
        return;
      }
      setFailed(false);
      setLoaded((known) => ({ ...known, ...Object.fromEntries(result.items.map((item) => [item.product.id, item])) }));
      const found = new Set(result.items.map((item) => item.product.id));
      const gone = asked.filter((id) => !found.has(id));
      setMissing((known) => new Set([...known, ...gone]));
      forgetWishlist(gone);
    });
    return () => {
      active = false;
    };
  }, [batch, attempt]);

  const shown = ids.flatMap((id) => (loaded[id] === undefined ? [] : [loaded[id]]));
  const loading = !ready || (wanted.length > 0 && !failed);

  return (
    <main className="container-page flex flex-col gap-8 pt-[clamp(1.25rem,0.75rem+1vw,1.75rem)] pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <PageHero icon={HeartIcon} label="Twoje konto" title="Ulubione" crumbs={[{ name: "Wszystkie produkty", href: "/" }, { name: "Ulubione" }]} />
      {shown.length > 0 && (
        <ul data-testid="wishlist-grid" className="grid grid-cols-2 items-start gap-x-4 gap-y-10 md:gap-x-6 md:gap-y-12 lg:grid-cols-4">
          {shown.map(({ product, offer }, index) => (
            <li key={product.id} className="min-w-0">
              <ProductTile product={product} offer={offer} sizes={TILE_SIZES} priority={index < 4} headingLevel="h2" />
            </li>
          ))}
        </ul>
      )}
      {failed && (
        <div role="alert" className="flex flex-col items-start gap-3 rounded-xl bg-card p-panel shadow-card">
          <p>Nie udało się wczytać ulubionych produktów.</p>
          <Button type="button" onClick={() => setAttempt((count) => count + 1)}>
            Spróbuj ponownie
          </Button>
        </div>
      )}
      {loading && (
        <p role="status" className="text-soft-foreground">
          Wczytujemy ulubione…
        </p>
      )}
      {ready && !failed && !stale && wanted.length === 0 && shown.length === 0 && (
        <div data-testid="wishlist-empty" className="flex flex-col items-start gap-3 rounded-xl bg-card p-panel shadow-card">
          <p className="text-soft-foreground">Nie masz jeszcze ulubionych produktów. Kliknij serce przy produkcie, aby go tu zapisać.</p>
          <Button asChild>
            <Link href="/" prefetch={false}>
              Przeglądaj produkty
            </Link>
          </Button>
        </div>
      )}
    </main>
  );
}
