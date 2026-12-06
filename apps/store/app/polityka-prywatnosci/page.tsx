import type { Metadata } from "next";
import { LOGIN_COOKIE, SESSION_COOKIE } from "@/auth/cookies";
import { CART_COOKIE, NOTICE_COOKIE } from "@/cart/cookies";
import { CONFIRMATION_COOKIE } from "@/checkout/cookies";
import { ContactLink, LegalPage, List, Section, TextLink } from "@/legal/LegalPage";
import { OPERATOR } from "@/legal/operator";
import { STORE_NAME } from "@/site";

// Prerendered at build time, when no API answers: the HTML of the image has the header without the menu. The tag
// `catalog` of the tree read (purge-caches after a deployment) or, after a restart of the store, this hour at most
// brings the menu back.
export const revalidate = 3600;

export const metadata: Metadata = {
  title: "Polityka prywatności",
  description: `Jakie dane zbiera sklep demonstracyjny ${STORE_NAME}, po co, jak długo je przechowuje i komu je powierza.`,
};

// The cookies the store sets (src/auth, src/cart, src/checkout): a new one is added here in the same change.
const COOKIES = [
  { name: CART_COOKIE, purpose: "koszyk gościa", lifetime: "30 dni od ostatniej zmiany koszyka" },
  { name: NOTICE_COOKIE, purpose: "komunikat o połączeniu koszyków po zalogowaniu", lifetime: "5 minut" },
  { name: CONFIRMATION_COOKIE, purpose: "strona potwierdzenia złożonego zamówienia", lifetime: "1 godzina" },
  { name: LOGIN_COOKIE, purpose: "przebieg logowania", lifetime: "10 minut" },
  { name: SESSION_COOKIE, purpose: "sesja zalogowanego klienta", lifetime: "do zamknięcia przeglądarki albo wylogowania" },
];

/** The privacy policy of the public demo (docs/features/legal-content/spec.md, L2); its text lives in the repository. */
export default function PrivacyPolicy() {
  return (
    <LegalPage title="Polityka prywatności">
      <p>
        {STORE_NAME} jest serwisem demonstracyjnym bez prawdziwej sprzedaży (<TextLink href="/o-demo">o demo</TextLink>).
        Nie podawaj w nim prawdziwych danych: wystarczą dane zmyślone. Jeśli jednak je podasz, poniżej opisujemy, co się
        z nimi dzieje.
      </p>
      <Section title="Administrator i kontakt">
        <p>
          Administratorem danych jest {OPERATOR}. We wszystkich sprawach danych osobowych pisz na adres <ContactLink />.
        </p>
      </Section>
      <Section title="Jakie dane zbieramy">
        <List>
          <li>
            Kasa: e-mail, imię i nazwisko, telefon i adres dostawy (ulica, kod pocztowy, miejscowość) oraz treść
            zamówienia.
          </li>
          <li>Konto klienta: e-mail, imię i nazwisko oraz hasło, przechowywane wyłącznie jako skrót.</li>
          <li>
            Każde żądanie: adres IP i dane techniczne przeglądarki, potrzebne do działania i ochrony serwisu przed
            nadużyciami.
          </li>
        </List>
      </Section>
      <Section title="Cel i podstawa">
        <p>
          Dane służą wyłącznie pokazaniu działania serwisu: złożeniu zamówienia, jego potwierdzeniu i statusowi, logowaniu
          do konta oraz bezpieczeństwu serwisu. Podstawą jest prawnie uzasadniony interes administratora (art. 6 ust. 1
          lit. f RODO). Nie sprzedajemy danych, nie wysyłamy reklam i nie profilujemy.
        </p>
      </Section>
      <Section title="Jak długo przechowujemy dane">
        <List>
          <li>
            Dane osobowe z zamówienia (e-mail, imię i nazwisko, telefon, adres dostawy) usuwamy 30 dni po złożeniu
            zamówienia. Zaszyfrowane kopie zapasowe bazy przechowujemy 7 dni, więc w kopii dane mogą przetrwać do 7 dni
            dłużej.
          </li>
          <li>Konto klienta przechowujemy do jego usunięcia: usunięcie możesz zlecić pod adresem kontaktowym.</li>
          <li>
            Logi serwisu przechowujemy 14 dni, z adresami e-mail i adresami IP zamaskowanymi przed zapisem. Liczniki limitów
            nadużyć z adresem IP wygasają po upływie okna limitu.
          </li>
          <li>
            E-maile o zamówieniach nie wychodzą poza serwis: trafiają do jego wewnętrznej skrzynki testowej, która trzyma
            tylko ostatnie wiadomości.
          </li>
        </List>
      </Section>
      <Section title="Komu powierzamy dane">
        <List>
          <li>OVH: serwer, na którym działa serwis i jego baza danych.</li>
          <li>
            Cloudflare: pośredniczy w ruchu do serwisu (widzi adres IP i treść żądań) i przechowuje zaszyfrowane kopie
            zapasowe.
          </li>
          <li>Brevo: wysyła e-maile konta klienta (potwierdzenie adresu, zmiana hasła).</li>
          <li>Grafana Cloud (region UE): logi i metryki serwisu, z danymi osobowymi zamaskowanymi.</li>
          <li>Sentry (region UE): raporty błędów, z danymi osobowymi zamaskowanymi.</li>
        </List>
      </Section>
      <Section title="Ciasteczka">
        <p>
          Sklep używa wyłącznie ciasteczek niezbędnych do działania, bez analityki i reklam, więc nie prosi o zgodę:
        </p>
        <List>
          {COOKIES.map((cookie) => (
            <li key={cookie.name}>
              <code className="wrap-anywhere">{cookie.name}</code>: {cookie.purpose}, {cookie.lifetime}.
            </li>
          ))}
        </List>
        <p>
          Strony logowania i rejestracji mają własne ciasteczka sesji logowania. Kasa zapisuje w pamięci karty przeglądarki
          dane formularza zamówienia, którego wysłanie się nie powiodło, żeby można je było ponowić; znikają po zamknięciu
          karty.
        </p>
      </Section>
      <Section title="Twoje prawa">
        <p>
          Masz prawo dostępu do swoich danych, ich sprostowania, usunięcia, ograniczenia przetwarzania, przeniesienia oraz
          wniesienia sprzeciwu wobec przetwarzania. Napisz na adres <ContactLink />. Możesz też złożyć skargę do Prezesa
          Urzędu Ochrony Danych Osobowych.
        </p>
      </Section>
    </LegalPage>
  );
}
