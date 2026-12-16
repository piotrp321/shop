import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { POSITION_MESSAGE } from "./useBannerForm";
import { toRead, useContentForm } from "./useContentForm";

export type SectionView = components["schemas"]["HomeSectionResponse"];
export type SectionKind = SectionView["kind"];
type Body = components["schemas"]["HomeSectionRequest"];

export const KIND_LABELS: Record<SectionKind, string> = {
  new: "Najnowsze produkty",
  promotions: "Produkty w promocji",
  category: "Produkty kategorii",
};

export interface SectionFormData {
  kind: SectionKind;
  title: string;
  categoryId: string | null;
  position: string;
  active: boolean;
}

const FIELDS = new Set(["kind", "title", "categoryId", "position", "active"]);
export const CATEGORY_MESSAGE = "Wybierz kategorię sekcji.";

const empty = (): SectionFormData => ({ kind: "new", title: "", categoryId: null, position: "0", active: true });

const fromView = (view: SectionView): SectionFormData => ({
  kind: view.kind,
  title: view.title,
  categoryId: view.categoryId,
  position: String(view.position),
  active: view.active,
});

function buildBody(typed: SectionFormData, report: ((path: string, title: string) => void) | null): Body | null {
  const positionText = typed.position.trim();
  const position = /^\d+$/.test(positionText) && Number.isSafeInteger(Number(positionText)) ? Number(positionText) : null;
  if (position === null) {
    report?.("position", POSITION_MESSAGE);
  }
  if (typed.kind === "category" && typed.categoryId === null) {
    report?.("categoryId", CATEGORY_MESSAGE);
    return null;
  }
  if (position === null) {
    return null;
  }
  return { kind: typed.kind, title: typed.title, categoryId: typed.kind === "category" ? typed.categoryId : null, position, active: typed.active };
}

export interface SectionFormOptions {
  sectionId: () => string | null;
  onSaved: () => void;
  onLateSaved?: (message: string) => void;
}

/** The form of a section of the home page (docs/features/content/spec.md, „Model”). */
export function useSectionForm(options: SectionFormOptions) {
  return useContentForm<SectionView, SectionFormData, Body>({
    key: options.sectionId,
    empty,
    fromView,
    buildBody,
    isField: (path) => FIELDS.has(path),
    read: (id) => toRead(getApiClient().GET("/api/v1/admin/content/home-sections/{id}", { params: { path: { id } } })),
    create: (body) => getApiClient().POST("/api/v1/admin/content/home-sections", { body }),
    revise: (id, body, version) => getApiClient().PUT("/api/v1/admin/content/home-sections/{id}", { params: { path: { id } }, body: { ...body, version } }),
    texts: {
      saved: "Sekcja zapisana.",
      noun: "sekcji",
      notFound: "Ta sekcja nie istnieje.",
      gone: "Ta sekcja już nie istnieje.",
      unknownCreate: "Nie wiemy, czy sekcja została utworzona.",
    },
    onSaved: options.onSaved,
    onLateSaved: options.onLateSaved,
  });
}
