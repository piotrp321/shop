import { ArrowRightIcon, type LucideIcon } from "lucide-react";
import Link from "next/link";
import type { ComponentProps, ReactNode } from "react";
import { PageHero } from "@/components/PageHero";
import { CONTACT_EMAIL } from "./operator";

/**
 * The frame of an information page (docs/features/store-design/spec.md, „Strony informacyjne”): the head card
 * (`PageHero`) with the path, then the text as prose in a card. Only static text of the repository, no read of the API.
 */
export function LegalPage({ icon, label, title, lead, aside, children }: { icon: LucideIcon; label: string; title: string; lead?: ReactNode; aside?: ReactNode; children: ReactNode }) {
  return (
    <main className="container-page flex flex-col gap-6 pt-6 pb-16 lg:gap-8 lg:pt-8 lg:pb-24">
      <PageHero icon={icon} label={label} title={title} lead={lead} crumbs={[{ name: "Wszystkie produkty", href: "/" }, { name: title }]} />
      {aside}
      <div className="flex flex-col gap-8 rounded-xl bg-card p-6 leading-relaxed text-soft-foreground shadow-card sm:p-9 lg:px-12 lg:py-11 [&>*]:max-w-3xl">{children}</div>
    </main>
  );
}

export function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="flex flex-col gap-3">
      <h2 className="text-xl font-bold tracking-tight text-foreground">{title}</h2>
      {children}
    </section>
  );
}

export function List(props: ComponentProps<"ul">) {
  return <ul className="flex list-disc flex-col gap-1.5 pl-5 marker:text-primary" {...props} />;
}

const LINK = "font-medium text-link underline underline-offset-4";

export function TextLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <Link href={href} prefetch={false} className={LINK}>
      {children}
    </Link>
  );
}

export function ContactLink() {
  return (
    <a href={`mailto:${CONTACT_EMAIL}`} className={`${LINK} wrap-anywhere`}>
      {CONTACT_EMAIL}
    </a>
  );
}

export function ExternalLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <a href={href} className={`${LINK} wrap-anywhere`}>
      {children}
    </a>
  );
}

/** The link cards of the help page of the template: an icon in a circle, a title, a short text and an arrow. */
export function LinkCards({ label, links }: { label: string; links: { href: string; title: string; text: string; icon: LucideIcon }[] }) {
  return (
    <nav aria-label={label}>
      <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {links.map(({ href, title, text, icon: Icon }) => (
          <li key={href}>
            <Link href={href} prefetch={false} className="group flex h-full items-center gap-4 rounded-xl bg-card p-5 shadow-card hover:text-primary">
              <span aria-hidden="true" className="grid size-11 shrink-0 place-items-center rounded-full bg-soft text-primary">
                <Icon className="size-5" />
              </span>
              <span className="min-w-0 flex-1">
                <span className="block font-semibold">{title}</span>
                <span className="mt-0.5 block text-sm text-soft-foreground">{text}</span>
              </span>
              <ArrowRightIcon aria-hidden className="size-4 shrink-0 text-soft-foreground group-hover:text-primary" />
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
