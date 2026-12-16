import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Badge } from "./Badge.vue"

/**
 * Labels as the `.badge` of Paces Minimal: 0.75 em of the text around (10.5 px in a 14 px cell), 500, padding
 * 0.15/0.5 em, 10 px radius, no border (only `outline` has one). The `success` … `neutral` variants are the pastel
 * status labels of the spec.
 */
export const badgeVariants = cva(
  "inline-flex items-center justify-center rounded-md px-[0.5em] py-[0.15em] text-badge font-medium w-fit whitespace-nowrap shrink-0 [&>svg]:size-3 gap-1 [&>svg]:pointer-events-none transition-colors overflow-hidden",
  {
    variants: {
      variant: {
        default:
          "bg-primary text-primary-foreground [a&]:hover:bg-primary-hover",
        secondary:
          "bg-secondary text-secondary-foreground [a&]:hover:bg-separator",
        destructive:
          "bg-destructive text-destructive-foreground [a&]:hover:bg-destructive/90",
        outline:
          "border border-input-border text-foreground [a&]:hover:bg-accent [a&]:hover:text-accent-foreground",
        success: "bg-status-success-soft text-status-success",
        warning: "bg-status-warning-soft text-status-warning",
        danger: "bg-status-danger-soft text-status-danger",
        info: "bg-status-info-soft text-status-info",
        neutral: "bg-status-neutral-soft text-status-neutral",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  },
)
export type BadgeVariants = VariantProps<typeof badgeVariants>
