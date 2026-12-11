import { ProductGrid } from "@/catalog/ProductGrid";
import { SectionHead } from "@/components/SectionHead";
import type { ProductSection } from "./home-data";

/**
 * The product sections of the home page under the board, the sections of the template (`SectionHead` and a grid of
 * the product cards of the listing): the title is the h2 and the names of the products h3. Every section has products
 * (`loadHomeIntro` leaves the empty ones out) and, when there is a listing of the same products, a link „Zobacz wszystkie”.
 */
export function HomeSections({ sections }: { sections: ProductSection[] }) {
  return sections.map((section) => (
    <section key={section.id} aria-labelledby={`home-section-${section.id}`} className="anim-fade-up">
      <SectionHead id={`home-section-${section.id}`} title={section.title} link={section.href === null ? undefined : { href: section.href, label: "Zobacz wszystkie" }} />
      <ProductGrid products={section.products} offers={section.offers} home testId="home-section-grid" />
    </section>
  ));
}
