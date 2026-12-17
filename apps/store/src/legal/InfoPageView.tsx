import type { LucideIcon } from "lucide-react";
import type { Metadata } from "next";
import { notFound } from "next/navigation";
import type { ReactNode } from "react";
import { FormattedText, paragraphs } from "@/content/FormattedText";
import { type InfoSlug, loadInfoPageForRequest } from "@/content/load-content";
import { pageTitle } from "@/site";
import { LegalPage, Section } from "./LegalPage";

const DESCRIPTION_LENGTH = 200;

/**
 * The information page of the store (docs/features/content/spec.md): the text is read from the API at every request
 * (the slug is the page, the same one `generateMetadata` reads through the request cache) and the frame, the icon, the
 * label and the link cards of the page stay in the code. A page the API does not have is a 404, any other failure
 * of the read an error of the page.
 */
export async function InfoPageView({ slug, icon, label, aside }: { slug: InfoSlug; icon: LucideIcon; label: string; aside?: ReactNode }) {
  const page = await loadInfoPageForRequest(slug);
  if (page === null) notFound();
  return (
    <LegalPage icon={icon} label={label} title={page.title} lead={page.lead.trim() === "" ? undefined : <FormattedText text={page.lead} />} aside={aside}>
      {page.sections.map((section, index) => (
        <Section key={index} title={section.heading}>
          <FormattedText text={section.body} />
        </Section>
      ))}
    </LegalPage>
  );
}

/** The title and the description from the content: the lead, or the first paragraph of the page, up to 200 characters. */
export async function infoPageMetadata(slug: InfoSlug): Promise<Metadata> {
  const page = await loadInfoPageForRequest(slug);
  if (page === null) return {};
  const text = [page.lead, ...page.sections.map((section) => section.body)].flatMap(paragraphs)[0];
  const characters = text === undefined ? [] : Array.from(text.replace(/\s+/g, " "));
  const description = characters.length > DESCRIPTION_LENGTH ? `${characters.slice(0, DESCRIPTION_LENGTH - 1).join("").trimEnd()}…` : characters.join("");
  return { title: pageTitle(page.title), ...(description === "" ? {} : { description }) };
}
