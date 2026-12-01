import type { Metadata } from "next";
import { CartPage } from "@/cart/CartPage";

// Prerendered at build time, when no API answers: the HTML of the image has the header without the menu. On store the
// tag `catalog` of the tree read (purge-caches after a deployment) brings it back. store-checkout, which serves /cart,
// gets no revalidation from the API, so the age of the page does: a stale page is still served at once and rendered
// again in the background, so the cart never waits for the API (docs/features/overload-protection/spec.md, R6).
export const revalidate = 60;

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: "Koszyk",
  robots: { index: false, follow: false },
};

export default function Cart() {
  return <CartPage />;
}
