import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import type { ImageVariants } from "@/products/useImageUpload";
import { instantToWarsaw, warsawToInstant } from "@/promotions/time";
import { toRead, useContentForm } from "./useContentForm";

export type BannerView = components["schemas"]["BannerResponse"];
type Body = components["schemas"]["BannerRequest"];

/** What the staff member edits: texts as typed, times in Polish time (`datetime-local`). */
export interface BannerFormData {
  imageKey: string;
  imageAlt: string;
  variants: ImageVariants | null;
  eyebrow: string;
  title: string;
  text: string;
  linkPath: string;
  linkLabel: string;
  position: string;
  active: boolean;
  visibleFrom: string;
  visibleUntil: string;
}

const FIELDS = new Set(["position", "imageKey", "imageAlt", "eyebrow", "title", "text", "linkPath", "linkLabel", "active", "visibleFrom", "visibleUntil"]);
export const POSITION_MESSAGE = "Kolejność musi być liczbą całkowitą od 0 do 999.";
export const TIME_MESSAGE = "Podaj poprawną datę i godzinę w czasie polskim.";
export const IMAGE_MESSAGE = "Dodaj zdjęcie baneru.";

const empty = (): BannerFormData => ({
  imageKey: "",
  imageAlt: "",
  variants: null,
  eyebrow: "",
  title: "",
  text: "",
  linkPath: "",
  linkLabel: "",
  position: "0",
  active: true,
  visibleFrom: "",
  visibleUntil: "",
});

const fromView = (view: BannerView): BannerFormData => ({
  imageKey: view.imageKey,
  imageAlt: view.imageAlt,
  variants: view.image.variants,
  eyebrow: view.eyebrow ?? "",
  title: view.title,
  text: view.text ?? "",
  linkPath: view.linkPath ?? "",
  linkLabel: view.linkLabel ?? "",
  position: String(view.position),
  active: view.active,
  visibleFrom: view.visibleFrom === null ? "" : instantToWarsaw(view.visibleFrom),
  visibleUntil: view.visibleUntil === null ? "" : instantToWarsaw(view.visibleUntil),
});

const orNull = (text: string): string | null => (text.trim() === "" ? null : text);

function buildBody(typed: BannerFormData, report: ((path: string, title: string) => void) | null): Body | null {
  let ok = true;
  const fail = (path: string, title: string) => {
    ok = false;
    report?.(path, title);
  };
  const positionText = typed.position.trim();
  const position = /^\d+$/.test(positionText) && Number.isSafeInteger(Number(positionText)) ? Number(positionText) : null;
  if (position === null) {
    fail("position", POSITION_MESSAGE);
  }
  if (typed.imageKey === "") {
    fail("imageKey", IMAGE_MESSAGE);
  }
  const instant = (path: string, text: string): string | null => {
    if (text.trim() === "") {
      return null;
    }
    const moment = warsawToInstant(text);
    if (moment === null) {
      fail(path, TIME_MESSAGE);
    }
    return moment;
  };
  const visibleFrom = instant("visibleFrom", typed.visibleFrom);
  const visibleUntil = instant("visibleUntil", typed.visibleUntil);
  if (!ok || position === null) {
    return null;
  }
  return {
    position,
    imageKey: typed.imageKey,
    imageAlt: typed.imageAlt,
    eyebrow: orNull(typed.eyebrow),
    title: typed.title,
    text: orNull(typed.text),
    linkPath: orNull(typed.linkPath),
    linkLabel: orNull(typed.linkLabel),
    active: typed.active,
    visibleFrom,
    visibleUntil,
  };
}

export interface BannerFormOptions {
  bannerId: () => string | null;
  onSaved: () => void;
  onLateSaved?: (message: string) => void;
  /** Whether a photo is being uploaded (a read that replaces the draft waits for it). */
  uploading: () => boolean;
}

/** The form of a banner (docs/features/content/spec.md, „Model”): times typed in Polish time, sent as moments. */
export function useBannerForm(options: BannerFormOptions) {
  return useContentForm<BannerView, BannerFormData, Body>({
    key: options.bannerId,
    empty,
    fromView,
    buildBody,
    isField: (path) => FIELDS.has(path),
    read: (id) => toRead(getApiClient().GET("/api/v1/admin/content/banners/{id}", { params: { path: { id } } })),
    create: (body) => getApiClient().POST("/api/v1/admin/content/banners", { body }),
    revise: (id, body, version) => getApiClient().PUT("/api/v1/admin/content/banners/{id}", { params: { path: { id } }, body: { ...body, version } }),
    compare: { instants: ["visibleFrom", "visibleUntil"] },
    hasOwnRequest: options.uploading,
    texts: {
      saved: "Baner zapisany.",
      noun: "baneru",
      notFound: "Ten baner nie istnieje.",
      gone: "Ten baner już nie istnieje.",
      unknownCreate: "Nie wiemy, czy baner został utworzony.",
    },
    onSaved: options.onSaved,
    onLateSaved: options.onLateSaved,
  });
}
