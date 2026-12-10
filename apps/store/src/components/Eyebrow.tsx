import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/** The label over a name (the category of a product card, the brand of a product): 11 px capitals with wide tracking. */
export function Eyebrow({ children, className }: { children: ReactNode; className?: string }) {
  return <p className={cn("text-2xs font-semibold tracking-wide text-muted-foreground uppercase", className)}>{children}</p>;
}
