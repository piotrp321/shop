import { FileTextIcon } from "lucide-react";
import type { Metadata } from "next";
import { ContactLink, LegalPage, List, Section, TextLink } from "@/legal/LegalPage";
import { OPERATOR } from "@/legal/operator";
import { STORE_NAME } from "@/site";

export const metadata: Metadata = {
  title: "Regulamin",
  description: `Regulamin serwisu demonstracyjnego ${STORE_NAME}.`,
};

/** The terms of the demo service (docs/features/store-design/spec.md, „Strony informacyjne”): not terms of sale. */
export default function TermsPage() {
  return (
    <LegalPage icon={FileTextIcon} label="Informacje" title="Regulamin" lead="Zasady korzystania z serwisu demonstracyjnego. To nie jest regulamin sprzedaży.">
      <Section title="Serwis">
        <List>
          <li>
            {STORE_NAME} jest serwisem demonstracyjnym prowadzonym przez {OPERATOR}. Pokazuje działanie platformy e-commerce i nic
            w nim nie jest sprzedawane.
          </li>
          <li>Produkty, ceny, stany magazynowe i zdjęcia są przykładowe. Złożenie zamówienia nie zawiera umowy sprzedaży.</li>
          <li>Płatności są symulowane, a zamówienia nie są realizowane ani wysyłane.</li>
        </List>
      </Section>
      <Section title="Korzystanie z serwisu">
        <List>
          <li>Nie podawaj prawdziwych danych w kasie ani przy rejestracji: wystarczą dane zmyślone.</li>
          <li>Dane demo mogą zostać w każdej chwili usunięte albo wygenerowane od nowa, także konta i zamówienia.</li>
          <li>Serwis może być chwilowo niedostępny bez uprzedzenia.</li>
        </List>
      </Section>
      <Section title="Dane i kontakt">
        <p>
          Co dzieje się z wpisanymi danymi, opisuje <TextLink href="/polityka-prywatnosci">polityka prywatności</TextLink>.
          Kontakt: <ContactLink />.
        </p>
      </Section>
    </LegalPage>
  );
}
