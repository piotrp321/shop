// The texts of the home page and the photo of every department. There is no CMS, so this is code; the photos are the
// images of `marketing-images.ts` (docs/features/store-design/spec.md, „Strona główna”).

export const HERO = {
  /** The id of the photo in `marketing-images.ts`. */
  imageId: "hero",
  label: "Nowy sezon na szlaku",
  heading: "Sprzęt na każdy szlak",
  text: "Bieganie, rower, góry i woda. Wszystko, czego potrzebujesz poza miastem, w jednym sklepie.",
  /** The link to a department: the slug of the root category it leads to. Left out when the tree has no such category. */
  link: { slug: "turystyka", label: "Zobacz Turystykę" },
} as const;

/**
 * The two tiles beside the hero: links to departments by the slug of the root category, with the department's photo.
 * A tile whose department is not in the tree is left out.
 */
export const SIDE_TILES = [
  { slug: "rower", title: "Rower na każdą trasę", text: "Szosa, góry i miasto: rowery, kaski i akcesoria." },
  { slug: "sporty-zimowe", title: "Gotowi na zimę", text: "Narty, kaski i odzież na stok." },
] as const;

/** The photo of a department by the slug of its root category. A root category that is not here has no photo. */
export const DEPARTMENT_IMAGE_IDS: Readonly<Record<string, string>> = {
  bieganie: "dept-bieganie",
  rower: "dept-rower",
  turystyka: "dept-turystyka",
  "sporty-zimowe": "dept-sporty-zimowe",
  fitness: "dept-fitness",
  "sporty-wodne": "dept-sporty-wodne",
  "sporty-druzynowe": "dept-sporty-druzynowe",
};
