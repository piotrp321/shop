import type { Metadata } from "next";
import { FavouritesPage } from "@/wishlist/FavouritesPage";
import { pageTitle } from "@/site";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: pageTitle("Ulubione"),
  robots: { index: false, follow: false },
};

export default function Favourites() {
  return <FavouritesPage />;
}
