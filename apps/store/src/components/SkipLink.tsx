"use client";

import type { MouseEvent, ReactNode } from "react";

// The id of the content in app/layout.tsx.
const CONTENT_ID = "tresc";

/**
 * The first stop of the keyboard: past the header to the content of the page. The script moves the focus without
 * `#tresc` in the address, because the fragment of the page of a guest order is its access token; without the script
 * the plain link still works.
 */
export function SkipLink(): ReactNode {
  const skip = (event: MouseEvent<HTMLAnchorElement>) => {
    const content = document.getElementById(CONTENT_ID);
    if (!content) return;
    event.preventDefault();
    content.focus();
    content.scrollIntoView();
  };
  return (
    <a
      href={`#${CONTENT_ID}`}
      onClick={skip}
      className="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-button focus:bg-card focus:px-4 focus:py-2.5 focus:text-ui focus:font-semibold focus:text-foreground focus:shadow-lg"
    >
      Przejdź do treści
    </a>
  );
}
