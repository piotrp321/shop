import type { Metadata } from "next";
import { FavouritesPage } from "@/wishlist/FavouritesPage";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: "Ulubione",
  robots: { index: false, follow: false },
};

export default function Favourites() {
  return <FavouritesPage />;
}
