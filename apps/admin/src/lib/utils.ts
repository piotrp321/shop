import type { ClassValue } from "clsx";
import { clsx } from "clsx";
import { extendTailwindMerge } from "tailwind-merge";

// The font sizes of tokens.css that are not t-shirt sizes: without them tailwind-merge takes `text-badge` for a colour
// and drops it next to a colour class (`text-status-success`).
const twMerge = extendTailwindMerge({ extend: { theme: { text: ["menu-title", "badge", "small"] } } });

/** Joins class names and resolves conflicting Tailwind utilities (the last one wins). */
export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}
