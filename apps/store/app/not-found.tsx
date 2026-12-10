import { ArrowRightIcon, CompassIcon } from "lucide-react";
import Link from "next/link";
import { PageHero } from "@/components/PageHero";
import { Button } from "@/components/ui/button";

/**
 * The 404 page of an address no route has and of every `notFound()` (a product that does not exist): inside the layout
 * of the store, so with the header and the footer, in the head card of the information pages. Next.js adds `noindex` to
 * a 404 itself.
 */
export default function NotFound() {
  return (
    <main className="container-page pt-[clamp(1.25rem,0.75rem+1vw,1.75rem)] pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <PageHero icon={CompassIcon} label="Błąd 404" title="Nie znaleźliśmy tej strony." lead="Adres mógł się zmienić albo produkt nie jest już dostępny.">
        <Button asChild size="lg">
          <Link href="/" prefetch={false}>Wróć do sklepu</Link>
        </Button>
        <Link href="/#wszystkie-produkty" prefetch={false} className="inline-flex min-h-11 items-center gap-2 text-ui font-semibold hover:text-primary">
          Wszystkie produkty
          <ArrowRightIcon aria-hidden className="size-4" />
        </Link>
      </PageHero>
    </main>
  );
}
