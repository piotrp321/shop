import type { Metadata } from "next";
import { ContactLink, ExternalLink, LegalPage, List, Section, TextLink } from "@/legal/LegalPage";
import { OPERATOR, REPOSITORY_URL } from "@/legal/operator";
import { STORE_NAME } from "@/site";

// Prerendered at build time, when no API answers: the HTML of the image has the header without the menu. The tag
// `catalog` of the tree read (purge-caches after a deployment) or, after a restart of the store, this hour at most
// brings the menu back.
export const revalidate = 3600;

export const metadata: Metadata = {
  title: "O demo",
  description: `${STORE_NAME} to sklep demonstracyjny: płatności są symulowane, a zamówienia nie są realizowane.`,
};

/** The page about the demo (docs/features/legal-content/spec.md, L1); its text lives in the repository. */
export default function AboutDemo() {
  return (
    <LegalPage title="O demo">
      <p>
        {STORE_NAME} to serwis demonstracyjny: pokazuje działanie platformy e-commerce zbudowanej jako projekt pokazowy.
        To nie jest prawdziwy sklep i nic w nim nie jest sprzedawane.
      </p>
      <Section title="Jak działa demo">
        <List>
          <li>Produkty, ceny, stany magazynowe i zdjęcia są przykładowe.</li>
          <li>Płatności są symulowane: żadne pieniądze nie są pobierane, a operator płatności jest atrapą.</li>
          <li>Zamówienia nie są realizowane: nic nie zostanie spakowane, wysłane ani zafakturowane.</li>
          <li>Nie podawaj prawdziwych danych w kasie ani przy rejestracji. Wystarczą dane zmyślone.</li>
        </List>
      </Section>
      <Section title="Kto prowadzi serwis">
        <p>
          Serwis prowadzi {OPERATOR}. Kontakt: <ContactLink />. Kod serwisu jest publiczny:{" "}
          <ExternalLink href={REPOSITORY_URL}>{REPOSITORY_URL.replace("https://", "")}</ExternalLink>.
        </p>
      </Section>
      <Section title="Twoje dane">
        <p>
          Co dzieje się z danymi wpisanymi w kasie i przy rejestracji, opisuje{" "}
          <TextLink href="/polityka-prywatnosci">polityka prywatności</TextLink>.
        </p>
      </Section>
    </LegalPage>
  );
}
