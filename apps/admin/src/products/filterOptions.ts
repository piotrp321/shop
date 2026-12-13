/** The choices of the filters that are a list of values, shared by the toolbar of the table and the panel of the grid. */
export const STATUS_FILTERS = [
  { value: "all", label: "Wszystkie" },
  { value: "draft", label: "Szkice" },
  { value: "published", label: "Opublikowane" },
];

export const AVAILABILITY_FILTERS = [
  { value: "all", label: "Wszystkie" },
  { value: "available", label: "Dostępne" },
  { value: "unavailable", label: "Niedostępne" },
];

export const IMAGES_FILTERS = [
  { value: "all", label: "Wszystkie" },
  { value: "none", label: "Bez zdjęć" },
];

export const labelOf = (options: { value: string; label: string }[], value: string | null): string => options.find((option) => option.value === (value ?? "all"))?.label ?? "";
