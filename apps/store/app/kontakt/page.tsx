import { FileTextIcon, InfoIcon, LifeBuoyIcon, PackageIcon, RotateCcwIcon, ShieldCheckIcon, TruckIcon } from "lucide-react";
import type { Metadata } from "next";
import { ContactLink, ExternalLink, LegalPage, LinkCards, Section } from "@/legal/LegalPage";
import { OPERATOR, REPOSITORY_URL } from "@/legal/operator";
import { STORE_NAME } from "@/site";

export const metadata: Metadata = {
  title: "Kontakt",
  description: `Kontakt z prowadzącym ${STORE_NAME}, sklep demonstracyjny bez prawdziwej sprzedaży.`,
};

const LINKS = [
  { href: "/konto/zamowienia", title: "Moje zamówienia", text: "Stan zamówień złożonych na koncie.", icon: PackageIcon },
  { href: "/dostawa-i-platnosci", title: "Dostawa i płatności", text: "Jak działają dostawa i płatności demo.", icon: TruckIcon },
  { href: "/zwroty-i-reklamacje", title: "Zwroty i reklamacje", text: "Dlaczego w demo nie ma czego zwracać.", icon: RotateCcwIcon },
  { href: "/o-demo", title: "O demo", text: "Czym jest ten sklep i kto go prowadzi.", icon: InfoIcon },
  { href: "/regulamin", title: "Regulamin", text: "Zasady korzystania z serwisu demo.", icon: FileTextIcon },
  { href: "/polityka-prywatnosci", title: "Polityka prywatności", text: "Co dzieje się z wpisanymi danymi.", icon: ShieldCheckIcon },
];

/** The contact page (docs/features/store-design/spec.md, „Strony informacyjne”): the operator and the links to the other pages. */
export default function ContactPage() {
  return (
    <LegalPage
      icon={LifeBuoyIcon}
      label="Obsługa klienta"
      title="Kontakt"
      lead={
        <>
          {STORE_NAME} jest sklepem demonstracyjnym, więc nie ma infolinii ani biura obsługi. Pytania o projekt wyślij na adres{" "}
          <ContactLink />.
        </>
      }
      aside={<LinkCards label="Strony obsługi klienta" links={LINKS} />}
    >
      <Section title="Kto odpowiada">
        <p>
          Serwis prowadzi {OPERATOR}. Odpowiadamy na pytania o działanie demo i jego kod. Nie obsługujemy zamówień, bo żadne
          nie jest realizowane.
        </p>
      </Section>
      <Section title="Błędy w serwisie">
        <p>
          Kod serwisu jest publiczny: <ExternalLink href={REPOSITORY_URL}>{REPOSITORY_URL.replace("https://", "")}</ExternalLink>. Błąd
          możesz opisać w wiadomości e-mail.
        </p>
      </Section>
    </LegalPage>
  );
}
