"use client";

import type { MouseEvent } from "react";
import type { MenuPanels } from "./use-menu-panels";

/** The text of the live region of a menu: what a screen reader announces while the levels load or after a failure. */
export function menuStatusText(panels: MenuPanels): string {
  if (panels.status === "loading") return "Wczytywanie kategorii…";
  if (panels.status === "failed") return "Nie udało się wczytać kategorii.";
  return "";
}

/**
 * The state of the levels 2 and 3 while they are not ready: „Wczytywanie kategorii…” or the error with „Spróbuj
 * ponownie”. The retry moves the focus to the first link of the panel (`data-menu-panel`: the flyout of the department,
 * whose first link is „Wszystko z działu”, or the list of the drawer), because the button goes away.
 */
export function MenuStatus({ panels, onRetry }: { panels: MenuPanels; onRetry: () => void }) {
  const retry = (event: MouseEvent<HTMLButtonElement>) => {
    event.currentTarget.closest("[data-menu-panel]")?.querySelector<HTMLElement>("a")?.focus();
    onRetry();
  };
  if (panels.status === "loading") return <p className="py-2 text-ui text-soft-foreground">Wczytywanie kategorii…</p>;
  if (panels.status !== "failed") return null;
  return (
    <p className="flex flex-wrap items-center gap-x-3 py-2 text-ui">
      Nie udało się wczytać kategorii.
      <button type="button" onClick={retry} className="min-h-9 font-semibold text-link underline underline-offset-4">
        Spróbuj ponownie
      </button>
    </p>
  );
}
