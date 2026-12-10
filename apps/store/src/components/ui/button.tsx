import * as React from "react"
import { cva, type VariantProps } from "class-variance-authority"
import { cn } from "@/lib/utils"
import { Slot } from "radix-ui"

// The buttons of the template: 44 px, 8 px radius, 15/600. The focus ring comes from the global `:focus-visible` rule
// in tokens.css; nothing here removes it. A button blocked for a moment (`aria-disabled`, it keeps the focus) looks
// like a disabled one through its colours, never through `opacity`, so its focus ring keeps the full contrast.
const buttonVariants = cva(
  "group/button inline-flex shrink-0 items-center justify-center rounded-button border border-transparent text-ui leading-tight font-semibold tracking-body whitespace-nowrap transition-colors select-none disabled:cursor-not-allowed aria-disabled:cursor-not-allowed aria-invalid:border-destructive [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-5",
  {
    variants: {
      variant: {
        default:
          "border-primary bg-primary text-primary-foreground hover:border-primary-hover hover:bg-primary-hover disabled:border-muted disabled:bg-muted disabled:text-muted-foreground aria-disabled:border-muted aria-disabled:bg-muted aria-disabled:text-muted-foreground",
        outline:
          "border-input bg-card text-foreground hover:border-foreground aria-expanded:border-foreground disabled:border-border disabled:bg-card disabled:text-muted-foreground aria-disabled:border-border aria-disabled:bg-card aria-disabled:text-muted-foreground",
        "outline-primary":
          "border-primary bg-card text-primary hover:bg-primary-tint aria-expanded:bg-primary-tint disabled:border-border disabled:text-muted-foreground aria-disabled:border-border aria-disabled:text-muted-foreground",
        secondary:
          "bg-soft text-secondary-foreground hover:bg-muted aria-expanded:bg-muted disabled:text-muted-foreground aria-disabled:text-muted-foreground",
        ghost:
          "text-foreground hover:bg-soft aria-expanded:bg-soft disabled:text-muted-foreground aria-disabled:text-muted-foreground",
        destructive:
          "border-destructive bg-card text-destructive hover:bg-soft disabled:border-border disabled:text-muted-foreground aria-disabled:border-border aria-disabled:text-muted-foreground",
        link: "text-link underline-offset-4 hover:underline disabled:text-muted-foreground aria-disabled:text-muted-foreground",
      },
      size: {
        // 44 px: the touch target of the main controls.
        default:
          "h-11 gap-2 px-5 has-data-[icon=inline-end]:pr-3.5 has-data-[icon=inline-start]:pl-3.5",
        xs: "h-7 min-w-7 gap-1 px-2 text-xs [&_svg:not([class*='size-'])]:size-3.5",
        sm: "h-9 min-w-9 gap-1.5 px-3 [&_svg:not([class*='size-'])]:size-4",
        lg: "h-14 gap-2 px-8 text-base",
        icon: "size-11 rounded-full",
        "icon-xs": "size-7 rounded-full [&_svg:not([class*='size-'])]:size-3.5",
        "icon-sm": "size-9 rounded-full [&_svg:not([class*='size-'])]:size-4",
        "icon-lg": "size-14 rounded-full",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

function Button({
  className,
  variant = "default",
  size = "default",
  asChild = false,
  ...props
}: React.ComponentProps<"button"> &
  VariantProps<typeof buttonVariants> & {
    asChild?: boolean
  }) {
  const Comp = asChild ? Slot.Root : "button"

  return (
    <Comp
      data-slot="button"
      data-variant={variant}
      data-size={size}
      className={cn(buttonVariants({ variant, size, className }))}
      {...props}
    />
  )
}

export { Button, buttonVariants }
