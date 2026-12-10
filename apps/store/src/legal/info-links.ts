/**
 * The information pages of the store (docs/features/store-design/spec.md, „Strony informacyjne”; legal-content L4): the
 * one list the header, the menu drawer and the footer link to. `service` pages are the customer service of the template
 * (the top bar and the „Obsługa klienta” column), the others the „Informacje” column.
 */
export const SERVICE_LINKS = [
  { href: "/kontakt", label: "Kontakt" },
  { href: "/dostawa-i-platnosci", label: "Dostawa i płatności" },
  { href: "/zwroty-i-reklamacje", label: "Zwroty i reklamacje" },
] as const;

export const ABOUT_LINKS = [
  { href: "/o-demo", label: "O demo" },
  { href: "/regulamin", label: "Regulamin" },
  { href: "/polityka-prywatnosci", label: "Polityka prywatności" },
] as const;

export const INFO_LINKS = [...SERVICE_LINKS, ...ABOUT_LINKS] as const;
