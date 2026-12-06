import Link from "next/link";
import type { ComponentProps, ReactNode } from "react";
import { ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { CONTACT_EMAIL } from "./operator";

/** The frame of an information page: the frame of the store's screens, a title and the sections as prose. */
export function LegalPage({ title, children }: { title: string; children: ReactNode }) {
  return (
    <ScreenMain className="gap-8 leading-relaxed">
      <ScreenTitle>{title}</ScreenTitle>
      {children}
    </ScreenMain>
  );
}

export function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="flex flex-col gap-3">
      <h2 className="text-xl font-semibold tracking-tight">{title}</h2>
      {children}
    </section>
  );
}

export function List(props: ComponentProps<"ul">) {
  return <ul className="flex list-disc flex-col gap-1.5 pl-5" {...props} />;
}

const LINK = "text-link underline underline-offset-4";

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
