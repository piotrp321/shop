import { clsx, type ClassValue } from "clsx";
import { extendTailwindMerge } from "tailwind-merge";

// The scales of tokens.css that Tailwind does not have, so that a class of a component replaces the one of its base
// class instead of being kept beside it, and a size is never taken for a colour (`text-ui` with `text-primary`).
const twMerge = extendTailwindMerge({
  extend: {
    theme: {
      text: ["2xs", "label", "ui", "section", "product-title", "search-title", "search", "page"],
      tracking: ["body"],
      radius: ["button", "inset"],
      shadow: ["card", "pop", "badge"],
    },
  },
});

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}
