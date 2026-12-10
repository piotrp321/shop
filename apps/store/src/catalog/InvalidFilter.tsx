import Link from "next/link";

/**
 * What the listing pages show for a filter the URL does not allow or the API rejected (a price with a comma, a malformed
 * category id or page number). `exit` is the way back to the results (`invalidFilterExit`): the listing without the
 * malformed price, or without its filters and sort.
 */
export function InvalidFilter({ exit }: { exit?: { href: string; label: string } }) {
  return (
    <main className="container-page pt-[clamp(1.25rem,0.75rem+1vw,1.75rem)] pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <div className="flex flex-col items-start gap-2">
        <h1 className="mb-3 text-page font-bold tracking-tight">Nieprawidłowy filtr</h1>
        {exit !== undefined && (
          <Link href={exit.href} prefetch={false} className="inline-block py-1.5 text-ui underline underline-offset-4">
            {exit.label}
          </Link>
        )}
        <Link href="/" prefetch={false} className="inline-block py-1.5 text-ui underline underline-offset-4">
          Zobacz cały katalog
        </Link>
      </div>
    </main>
  );
}
