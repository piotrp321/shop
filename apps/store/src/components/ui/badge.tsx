import * as React from "react"
import { cva, type VariantProps } from "class-variance-authority"
import { cn } from "@/lib/utils"
import { Slot } from "radix-ui"

const badgeVariants = cva(
  "group/badge inline-flex h-6 w-fit shrink-0 items-center justify-center gap-1 overflow-hidden rounded-md border border-transparent px-2 text-xs font-semibold whitespace-nowrap [&>svg]:pointer-events-none [&>svg]:size-3.5",
  {
    variants: {
      variant: {
        default: "bg-primary text-primary-foreground",
        secondary: "bg-secondary text-secondary-foreground",
        success: "border-success text-success",
        warning: "border-warning text-warning",
        destructive: "border-destructive text-destructive",
        outline: "border-input text-foreground",
        // The status pills of the template account (`.badge-sm.badge-fade-*`): a tint fading in from the left.
        "fade-primary": "h-auto rounded-full bg-linear-to-r from-transparent to-chip px-[0.55rem] py-[0.2rem] text-label leading-[1.1] text-chip-foreground",
        "fade-success": "h-auto rounded-full bg-linear-to-r from-transparent to-success-tint px-[0.55rem] py-[0.2rem] text-label leading-[1.1] text-success",
        "fade-dark": "h-auto rounded-full bg-linear-to-r from-transparent to-muted px-[0.55rem] py-[0.2rem] text-label leading-[1.1] text-foreground",
        // „Promocja”: the amber pill of the template.
        sale: "h-5.75 rounded-full bg-sale px-2.5 text-label leading-[1.1] font-semibold tracking-[0.1px] text-sale-foreground shadow-badge",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  }
)

function Badge({
  className,
  variant = "default",
  asChild = false,
  ...props
}: React.ComponentProps<"span"> &
  VariantProps<typeof badgeVariants> & { asChild?: boolean }) {
  const Comp = asChild ? Slot.Root : "span"

  return (
    <Comp
      data-slot="badge"
      data-variant={variant}
      className={cn(badgeVariants({ variant }), className)}
      {...props}
    />
  )
}

export { Badge, badgeVariants }
