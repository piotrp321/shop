import { Check } from "lucide-react";
import Link from "next/link";
import type { ComponentProps, ReactNode } from "react";
import { type BreadcrumbItem, Breadcrumbs } from "@/catalog/Breadcrumbs";
import { blockedLink } from "@/components/LockableFields";
import { cn } from "@/lib/utils";

/** The page of the cart, checkout, confirmation and account screens: the head (`ScreenHead`) and the body (`ScreenBody`). */
export function ScreenMain({ className, ...props }: ComponentProps<"main">) {
  return <main className={className} {...props} />;
}

/**
 * The head of those screens as the „shop” page header of the template (`.custom-ph--shop`): the path, the h1 with the
 * lead to its right from `lg`, and the checkout steps under them. The h1 is the child (`ScreenTitle`), so the screen
 * keeps its id and focus.
 */
export function ScreenHead({
  crumbs,
  lead,
  step,
  locked = false,
  children,
}: {
  crumbs: BreadcrumbItem[];
  lead?: ReactNode;
  step?: CheckoutStep;
  /** The links of the path and of the steps are blocked (`blockedLink`): the order of the screen is on its way. */
  locked?: boolean;
  children: ReactNode;
}) {
  return (
    <div className="container-page pt-[clamp(1.25rem,0.75rem+1vw,1.75rem)] pb-[clamp(2rem,1.25rem+1.6vw,2.75rem)]">
      <Breadcrumbs items={[{ name: "Strona główna", href: "/" }, ...crumbs]} locked={locked} />
      <div className="mt-5 grid gap-x-16 gap-y-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,32rem)] lg:items-end">
        {children}
        {lead !== undefined && <div className="max-w-[40rem] text-lg text-pretty text-soft-foreground">{lead}</div>}
      </div>
      {step !== undefined && <CheckoutSteps current={step} locked={locked} />}
    </div>
  );
}

/** The h1 of those screens, as the one of a listing (`text-page`, 600, −0.03em). */
export function ScreenTitle({ className, ...props }: ComponentProps<"h1">) {
  return <h1 className={cn("text-page font-semibold tracking-[-0.03em] text-balance wrap-anywhere", className)} {...props} />;
}

/** The body of those screens: the page container with the bottom space of the template section. */
export function ScreenBody({ className, ...props }: ComponentProps<"div">) {
  return (
    <div className="container-page pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <div className={className} {...props} />
    </div>
  );
}

/**
 * The white panel of those screens (`.custom-panel`): the card with the inset of a content card (`p-panel`).
 */
export function Panel({ as: Element = "div", className, ...props }: ComponentProps<"div"> & { as?: "div" | "section" | "aside" }) {
  return <Element className={cn("rounded-xl bg-card p-panel shadow-card", className)} {...props} />;
}

/** The title of a panel (22/600, −0.02em). */
export function PanelTitle({ className, ...props }: ComponentProps<"h2">) {
  return <h2 className={cn("text-[1.375rem] leading-[1.25] font-semibold tracking-[-0.02em]", className)} {...props} />;
}

export type CheckoutStep = 1 | 2 | 3;

const STEPS = [
  { label: "Koszyk", href: "/cart" },
  { label: "Dostawa i płatność", href: "/checkout" },
  { label: "Potwierdzenie", href: undefined },
] as const;

/**
 * The checkout steps of the template (`.shop-steps .stepper`): a marker and a label per step with a chevron between
 * them; the current step is filled primary, a done step tinted with a check and a link back. A later step is text: going forward
 * belongs to the buttons of the screen. Below 640 px only the label of the current step shows.
 */
export function CheckoutSteps({ current, locked = false }: { current: CheckoutStep; locked?: boolean }) {
  const blocked = blockedLink(locked);
  return (
    <nav aria-label="Etapy zamówienia" className="mt-8">
      <ol className="flex flex-wrap items-center justify-center gap-y-3">
        {STEPS.map((step, index) => {
          const number = (index + 1) as CheckoutStep;
          const state = number === current ? "active" : number < current ? "done" : "next";
          const content = (
            <>
              <span
                className={cn(
                  "inline-flex size-7 shrink-0 items-center justify-center rounded-full text-xs leading-none font-bold transition-[background-color,color,box-shadow] duration-300",
                  state === "active" && "bg-primary text-primary-foreground ring-4 ring-chip-border",
                  state === "done" && "bg-chip-border text-chip-foreground group-hover:bg-chip",
                  state === "next" && "bg-muted text-soft-foreground",
                )}
              >
                {state === "done" ? <Check aria-hidden strokeWidth={3} className="size-3.5" /> : number}
              </span>
              <span
                className={cn(
                  "text-ui leading-[1.35] font-semibold",
                  state === "active" ? "text-chip-foreground" : "max-sm:sr-only text-foreground",
                )}
              >
                {step.label}
              </span>
            </>
          );
          return (
            <li
              key={step.label}
              className="flex items-center before:mx-3.5 before:size-2 before:shrink-0 before:rotate-45 before:border-t-2 before:border-r-2 before:border-muted-foreground before:opacity-60 first:before:hidden sm:before:mx-7"
            >
              {state === "done" && step.href !== undefined ? (
                <Link href={step.href} prefetch={false} {...blocked} className={cn("group inline-flex items-center gap-3.5", blocked.className)}>
                  {content}
                </Link>
              ) : (
                <span aria-current={state === "active" ? "step" : undefined} className="inline-flex items-center gap-3.5">
                  {content}
                </span>
              )}
            </li>
          );
        })}
      </ol>
    </nav>
  );
}
