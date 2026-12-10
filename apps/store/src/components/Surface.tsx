import type { ComponentProps } from "react";
import { cn } from "@/lib/utils";

const PADDING = {
  none: "",
  sm: "p-4",
  md: "p-5 lg:p-6",
  lg: "p-6 lg:p-9",
} as const;

/**
 * The white card of the template (docs/features/store-design/spec.md, „Wspólne komponenty”): a 24 px radius and the card
 * shadow (with its hairline). `padding` picks one of its insets; `as` keeps the element of the content (`section`, `article`).
 */
export function Surface({
  as: Element = "div",
  padding = "md",
  className,
  ...props
}: ComponentProps<"div"> & { as?: "div" | "section" | "article" | "aside" | "nav"; padding?: keyof typeof PADDING }) {
  return <Element className={cn("rounded-xl bg-card shadow-card", PADDING[padding], className)} {...props} />;
}
