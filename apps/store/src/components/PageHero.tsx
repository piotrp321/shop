import type { LucideIcon } from "lucide-react";
import type { ReactNode } from "react";
import { Breadcrumbs } from "@/catalog/Breadcrumbs";
import { cn } from "@/lib/utils";

/**
 * The head card of an information page, of the 404 and of the error page, as the help page of the template: the path,
 * a label with an icon, the one h1 of the page, a lead and the actions. Without the photo of the template: the store has
 * no photos of its service (docs/features/store-design/spec.md, „Odstępstwa”).
 */
export function PageHero({
  icon: Icon,
  label,
  title,
  lead,
  crumbs,
  children,
  className,
}: {
  icon: LucideIcon;
  label: string;
  title: string;
  lead?: ReactNode;
  crumbs?: { name: string; href?: string }[];
  children?: ReactNode;
  className?: string;
}) {
  return (
    <section aria-labelledby="page-title" className={cn("rounded-xl bg-card p-[clamp(1.5rem,0.75rem+2.4vw,3rem)] shadow-card", className)}>
      {crumbs !== undefined && <Breadcrumbs items={crumbs} />}
      <p className={cn("inline-flex items-center gap-2 text-ui leading-[1.7] font-medium text-soft-foreground", crumbs !== undefined && "mt-10")}>
        <Icon aria-hidden className="size-5 text-primary" />
        {label}
      </p>
      <h1 id="page-title" className="mt-4 text-page font-semibold tracking-tight text-balance wrap-anywhere">
        {title}
      </h1>
      {lead !== undefined && <div className="mt-4 max-w-[40rem] text-lg text-soft-foreground">{lead}</div>}
      {children !== undefined && <div className="mt-6 flex flex-wrap items-center gap-x-6 gap-y-3">{children}</div>}
    </section>
  );
}
