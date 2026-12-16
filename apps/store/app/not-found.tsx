import { NotFoundView } from "@/components/NotFoundView";

/**
 * The 404 page of an address no route has and of every `notFound()` (a product that does not exist): inside the layout
 * of the store, so with the header and the footer. Next.js adds `noindex` to a 404 itself.
 */
export default function NotFound() {
  return <NotFoundView />;
}
