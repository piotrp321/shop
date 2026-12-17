import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

/**
 * Buttons of the panel (docs/features/admin-design/spec.md, „Wzorzec wyglądu”): `default` is the main Worf action
 * (navy with white text), `interface` the action of the interface (e.g. „Zapisz” in a dialog; the same navy),
 * `outline` the secondary one (a light border, as the label names it), `destructive` the red one (`destructive-outline` its outline, for a cancelling action next to the main one), `success` the green one („Opublikuj”). The focus ring is the global :focus-visible outline of tokens.css.
 */
export const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium transition-colors disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 shrink-0 [&_svg]:shrink-0 aria-invalid:border-destructive",
  {
    variants: {
      variant: {
        default:
          "bg-primary text-primary-foreground hover:bg-primary-hover",
        interface:
          "bg-interface text-interface-foreground hover:bg-interface-hover",
        destructive:
          "bg-destructive text-destructive-foreground hover:bg-destructive-hover",
        "destructive-outline":
          "border border-destructive bg-card text-destructive hover:bg-destructive hover:text-destructive-foreground",
        success:
          "bg-status-success text-primary-foreground hover:bg-status-success/90",
        outline:
          "border border-input bg-card text-foreground hover:border-input-border-hover hover:bg-background hover:text-heading",
        secondary:
          "bg-secondary text-secondary-foreground hover:bg-separator",
        ghost:
          "text-foreground hover:bg-background hover:text-heading",
        link: "text-interface underline-offset-4 hover:underline",
      },
      size: {
        "default": "h-9.25 px-4 py-2 has-[>svg]:px-3",
        "xs": "h-6 gap-1 rounded-md px-2 text-xs has-[>svg]:px-1.5 [&_svg:not([class*='size-'])]:size-3",
        "sm": "h-7.5 rounded-md gap-1.5 px-3 has-[>svg]:px-2.5",
        "lg": "h-11 rounded-md px-6 has-[>svg]:px-4",
        "icon": "size-9.25",
        "icon-xs": "size-6 rounded-md [&_svg:not([class*='size-'])]:size-3",
        "icon-sm": "size-7.5 border border-input bg-card",
        "icon-lg": "size-11",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
