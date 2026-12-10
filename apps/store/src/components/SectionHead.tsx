import { ArrowRightIcon, type LucideIcon } from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/**
 * The head of a section of the template (`.custom-kicker`, `.custom-title`): a label with an icon (15/500 in the soft
 * text), the h2 (26–34 px, 600) and, on the right, a link „… →”. `id` goes to the heading, so the section can be named by it (`aria-labelledby`).
 */
export function SectionHead({
  icon: Icon,
  label,
  title,
  id,
  link,
  aside,
  className,
}: {
  icon?: LucideIcon;
  label?: string;
  title: ReactNode;
  id?: string;
  link?: { href: string; label: string };
  aside?: ReactNode;
  className?: string;
}) {
  return (
    <div className={cn("mb-6 flex flex-wrap items-end justify-between gap-x-8 gap-y-3 md:mb-8", className)}>
      <div className="min-w-0">
        {label !== undefined && (
          <p className="mb-2.5 inline-flex items-center gap-2 text-ui leading-[1.7] font-medium text-soft-foreground">
            {Icon && <Icon aria-hidden className="size-5 text-primary" />}
            {label}
          </p>
        )}
        <h2 id={id} className="text-section font-semibold tracking-tight wrap-anywhere">
          {title}
        </h2>
      </div>
      {aside}
      {link !== undefined && (
        <Link href={link.href} prefetch={false} className="inline-flex min-h-11 items-center gap-1.5 text-base font-semibold hover:text-primary">
          {link.label}
          <ArrowRightIcon aria-hidden className="size-4" />
        </Link>
      )}
    </div>
  );
}
