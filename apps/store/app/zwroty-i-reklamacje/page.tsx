import { RotateCcwIcon } from "lucide-react";
import type { Metadata } from "next";
import { ContactLink, LegalPage, List, Section, TextLink } from "@/legal/LegalPage";
import { STORE_NAME } from "@/site";

export const metadata: Metadata = {
  title: "Zwroty i reklamacje",
  description: `Zwroty i reklamacje w ${STORE_NAME}: sklep demonstracyjny niczego nie sprzedaje, więc nie ma czego zwracać.`,
};

/** Returns and complaints of the demo (docs/features/store-design/spec.md, „Strony informacyjne”). */
export default function ReturnsPage() {
  return (
    <LegalPage
      icon={RotateCcwIcon}
      label="Obsługa klienta"
      title="Zwroty i reklamacje"
      lead={`${STORE_NAME} niczego nie sprzedaje ani nie wysyła, więc nie ma towaru do zwrotu ani reklamacji.`}
    >
      <Section title="Zwroty">
        <List>
          <li>Zamówienie w demo nie jest umową sprzedaży i nie pobiera pieniędzy, więc nie ma czego zwracać.</li>
          <li>Zamówienie złożone w demo nie zostanie wysłane, więc nie trzeba od niego odstępować.</li>
        </List>
      </Section>
      <Section title="Reklamacje i uwagi">
        <p>
          Uwagi o działaniu serwisu wyślij na adres <ContactLink />. Zasady korzystania z serwisu opisuje{" "}
          <TextLink href="/regulamin">regulamin</TextLink>.
        </p>
      </Section>
    </LegalPage>
  );
}
