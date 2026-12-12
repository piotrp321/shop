import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { toRead, useContentForm } from "./useContentForm";

export type PageView = components["schemas"]["InfoPageResponse"];
type Body = Omit<components["schemas"]["ReviseInfoPageRequest"], "version">;

/** The most sections a page holds; the API refuses more. */
export const PAGE_SECTION_LIMIT = 20;

/** A section of the form; `uid` only keys the rows while they are moved and is no part of the content. */
export interface PageSectionData {
  uid: number;
  heading: string;
  body: string;
}

export interface PageFormData {
  title: string;
  lead: string;
  sections: PageSectionData[];
}

let nextUid = 1;
export const newSection = (heading = "", body = ""): PageSectionData => ({ uid: nextUid++, heading, body });

const fromView = (view: PageView): PageFormData => ({
  title: view.title,
  lead: view.lead,
  sections: view.sections.map((section) => newSection(section.heading, section.body)),
});

const snapshot = (typed: PageFormData): string =>
  JSON.stringify({ title: typed.title, lead: typed.lead, sections: typed.sections.map(({ heading, body }) => ({ heading, body })) });

/**
 * The form of an information page (docs/features/content/spec.md, „Model”): the pages are a fixed set, so it only revises.
 * The violations are at `title`, `lead` and `sections[i].heading` / `.body`.
 */
export function usePageForm(options: { slug: () => string | null; onSaved: () => void; onLateSaved?: (message: string) => void }) {
  return useContentForm<PageView, PageFormData, Body>({
    key: options.slug,
    empty: () => ({ title: "", lead: "", sections: [] }),
    fromView,
    snapshot,
    buildBody: (typed) => ({ title: typed.title, lead: typed.lead, sections: typed.sections.map(({ heading, body }) => ({ heading, body })) }),
    isField: (path) => path === "title" || path === "lead" || /^sections(\[\d+\](\.(heading|body))?)?$/.test(path),
    read: (slug) => toRead(getApiClient().GET("/api/v1/admin/content/pages/{slug}", { params: { path: { slug: slug as PageView["slug"] } } })),
    revise: (slug, body, version) =>
      getApiClient().PUT("/api/v1/admin/content/pages/{slug}", { params: { path: { slug: slug as PageView["slug"] } }, body: { ...body, version } }),
    texts: {
      saved: "Strona zapisana.",
      noun: "strony",
      notFound: "Ta strona nie istnieje.",
      gone: "Ta strona już nie istnieje.",
      unknownCreate: "Nie wiemy, czy strona została zapisana.",
    },
    onSaved: options.onSaved,
    onLateSaved: options.onLateSaved,
  });
}
