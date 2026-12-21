import type { Metadata } from "next";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import { CartPage } from "@/cart/CartPage";
import { pageTitle } from "@/site";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: pageTitle("Koszyk"),
  robots: { index: false, follow: false },
};

/**
 * The shell of the cart is the same HTML for everyone (the lines come from the BFF in the browser), so Varnish keeps it
 * (`X-Shop-Page: cart`, docs/features/frontend-cache/spec.md). Like a catalog page it waits for the category tree the
 * layout draws the menu from: a failed read fails the render (Varnish keeps no shell without the menu) instead of the
 * soft read of the layout giving a 200 page without it.
 */
export default async function Cart() {
  await loadCategoryTreeForRequest();
  return <CartPage />;
}
