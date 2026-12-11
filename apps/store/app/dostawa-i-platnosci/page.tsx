import { TruckIcon } from "lucide-react";
import type { Metadata } from "next";
import { LegalPage, List, Section, TextLink } from "@/legal/LegalPage";
import { STORE_NAME } from "@/site";

export const metadata: Metadata = {
  title: "Dostawa i płatności",
  description: `Dostawa i płatności w ${STORE_NAME}: płatności są symulowane, a zamówienia nie są wysyłane.`,
};

/** Delivery and payments of the demo (docs/features/store-design/spec.md, „Strony informacyjne”): no invented prices. */
export default function DeliveryAndPaymentsPage() {
  return (
    <LegalPage
      icon={TruckIcon}
      label="Obsługa klienta"
      title="Dostawa i płatności"
      lead="Kasa działa jak w prawdziwym sklepie, ale nic nie jest wysyłane, a żadne pieniądze nie są pobierane."
    >
      <Section title="Dostawa">
        <List>
          <li>Sposoby dostawy, ich koszt i czas widzisz w kasie przy wyborze dostawy. Koszt dostawy jest doliczany do sumy zamówienia.</li>
          <li>Zamówienia nie są pakowane ani wysyłane: zmiany stanu zamówienia są pokazowe.</li>
          <li>Stan zamówienia sprawdzisz na stronie zamówienia albo w zakładce „Moje zamówienia” na koncie.</li>
        </List>
      </Section>
      <Section title="Płatności">
        <List>
          <li>Metody płatności w kasie są atrapami: płatność jest symulowana i nie pobiera pieniędzy.</li>
          <li>Nie podawaj prawdziwych danych karty ani konta bankowego. Symulator nie potrzebuje żadnych danych płatniczych.</li>
          <li>Ceny i sumy liczy sklep na serwerze; to, co widzisz w kasie, jest kwotą zamówienia.</li>
        </List>
      </Section>
      <Section title="Więcej">
        <p>
          Jak działa demo, opisuje strona <TextLink href="/o-demo">O demo</TextLink>.
        </p>
      </Section>
    </LegalPage>
  );
}
