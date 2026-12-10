"use client";

import { PlusIcon } from "lucide-react";
import { type ReactNode, useId, useState } from "react";

/**
 * A column of the footer as in the template: from `md` a heading over its links; on a phone a section that a button with a
 * plus opens (the plus turns to a cross) while its list slides open, between thin separators. Closed only with
 * JavaScript: without it the button does nothing, so every list is open.
 */
export function FooterSection({ label, heading, children }: { label: string; heading: ReactNode; children: ReactNode }) {
  const [open, setOpen] = useState(false);
  const bodyId = useId();
  return (
    <nav aria-label={label} data-state={open ? "open" : "closed"} className="group/section min-w-0 max-md:border-b max-md:border-border max-md:first:border-t">
      <button
        type="button"
        aria-expanded={open}
        aria-controls={bodyId}
        onClick={() => setOpen((value) => !value)}
        className="flex w-full items-center justify-between gap-4 py-[1.1rem] text-left text-base font-bold tracking-tight md:hidden"
      >
        {label}
        <PlusIcon aria-hidden className="size-4 shrink-0 transition-[rotate] duration-500 group-data-[state=open]/section:rotate-45" />
      </button>
      <div className="max-md:hidden">{heading}</div>
      <div
        id={bodyId}
        className="grid grid-rows-[1fr] transition-[grid-template-rows] duration-500 max-md:[@media(scripting:enabled)]:group-data-[state=closed]/section:grid-rows-[0fr]"
      >
        <div className="min-h-0 overflow-y-clip max-md:pb-5 max-md:[@media(scripting:enabled)]:group-data-[state=closed]/section:invisible max-md:[@media(scripting:enabled)]:group-data-[state=closed]/section:pb-0">
          {children}
        </div>
      </div>
    </nav>
  );
}
