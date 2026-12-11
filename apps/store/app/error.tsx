"use client";

import { TriangleAlertIcon } from "lucide-react";
import { useEffect } from "react";
import { PageHero } from "@/components/PageHero";
import { Button } from "@/components/ui/button";
import { reportBrowserError } from "@/observability/lazy";

/**
 * The error page of a failed read of the catalog, in the frame of the 404 page (`app/not-found.tsx`). It reports an
 * error of the browser to Sentry once its SDK is started; an error with `digest` came from the server, which reported
 * it already (`@/observability/lazy`).
 */
export default function Error({ error, retry }: { error: unknown; retry: () => void }) {
  useEffect(() => {
    reportBrowserError(error);
  }, [error]);

  return (
    <main className="container-page pt-[clamp(1.25rem,0.75rem+1vw,1.75rem)] pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <PageHero icon={TriangleAlertIcon} label="Chwilowy błąd" title="Nie udało się wczytać katalogu" lead="Sklep jest chwilowo niedostępny. Spróbuj ponownie za chwilę.">
        <Button size="lg" onClick={() => retry()}>
          Spróbuj ponownie
        </Button>
      </PageHero>
    </main>
  );
}
