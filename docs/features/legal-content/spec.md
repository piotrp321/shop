# LEGAL-CONTENT: strony informacyjne i polityka prywatności publicznego demo

Odwiedzający publiczne demo wie, że to serwis demonstracyjny bez sprzedaży, kto go prowadzi i co dzieje się z danymi
wpisanymi w kasie i przy rejestracji. To minimum wobec danych odwiedzających (`docs/vision.md`, sklep jest
demonstracją bez sprzedaży), nie treść od prawnika.

Issue: #770
Zakres: `apps/store/app/o-demo`, `apps/store/app/polityka-prywatnosci`, `apps/store/src/legal`,
`apps/store/src/catalog/SiteFooter.tsx`, `apps/store/src/checkout/CheckoutPage.tsx`, `infra/keycloak/realms/shop.json`,
`infra/k8s/charts/shop` (Job `keycloak-config`), `e2e/tests/legal-content.spec.ts`, `e2e/tests/registration.spec.ts`

## Poza zakresem

Regulamin sprzedaży i zgoda na niego, pouczenie i formularz odstąpienia, dane sprzedawcy w e-mailach, prawdziwa
wysyłka e-maili zamówień (Brevo zamiast Mailpita), baner zgód cookies (sklep używa tylko ciasteczek niezbędnych),
edycja treści w panelu i wersjonowanie treści, własny motyw Keycloaka.

## Wymagania

| Id | Wymaganie | Sprawdzenie |
|---|---|---|
| L1 | Strona `/o-demo` („O demo”): serwis demonstracyjny, płatności symulowane, zamówienia nie są realizowane ani wysyłane, kto prowadzi serwis i jak się skontaktować, link do polityki prywatności. | `legal-content.spec.ts` |
| L2 | Strona `/polityka-prywatnosci`: administrator i kontakt, jakie dane zbiera kasa i konto klienta, cel, okres przechowywania (30 dni dla zamówień rzeczywistych, kopie zapasowe do 7 dni dłużej, konto do usunięcia przez klienta), odbiorcy (hosting, Cloudflare, Brevo dla e-maili Keycloaka, Grafana Cloud i Sentry z maskowaniem), tylko ciasteczka niezbędne (z listą), prawa osoby i kontakt. | `legal-content.spec.ts` |
| L3 | Obie strony są w layoucie sklepu (nagłówek, stopka), z własnym tytułem, jednym `h1`, renderowane przy żądaniu jak inne strony sklepu (menu z drzewa kategorii). Treść czyta sklep z API (`content/pages/{slug}`, `docs/features/content/spec.md`), ramka (`InfoPageView`, `LegalPage`) jest w `src/legal/`. | `InfoPageView.test.tsx` |
| L4 | Stopka ma nawigację „Informacje” z linkami stron informacyjnych, w tym „O demo”, „Regulamin” i „Polityka prywatności” (`prefetch={false}`), także gdy drzewa kategorii nie da się wczytać. | `SiteFooter.test.tsx` |
| L5 | Kasa nad polami danych osobowych (gość i zalogowany klient) pokazuje „To demo: nie podawaj prawdziwych danych.” z linkiem „Polityka prywatności” otwieranym w nowej karcie (wpisane dane zostają w kasie), z informacją o nowej karcie w nazwie dostępnej. | `CheckoutPage.test.tsx`, `legal-content.spec.ts` |
| L6 | Strony Keycloaka realmu `shop` (także rejestracja i uzupełnienie profilu) pokazują informację „To demo: nie podawaj prawdziwych danych.” (tekst realmu `localizationTexts.pl.requiredFields`) i w stopce formularza link do polityki prywatności sklepu (`footer.ftl` motywu `worf-store`, adres z tekstu realmu `storeUrl`). | `registration.spec.ts` |
| L7 | Job `keycloak-config` ustawia teksty realmu (`localizationTexts`) przy każdym uruchomieniu, także w istniejącym realmie (import go nie nadpisuje), adres polityki z domeny środowiska. | `infra/k8s/tests/test_keycloak_config.py` |

## Działanie

- Treść obu stron jest w bazie (edytuje ją panel, dane demo wgrywa `content:seed-demo` z `apps/api/fixtures/content.yaml`).
  Zmiana faktu (odbiorca, okres, ciasteczko) wymaga zmiany treści w tej samej zmianie co kod, który ten fakt zmienia
  (w fixture, a na działającym demo w panelu).
- Tekst Keycloaka to klucz `requiredFields` (szablon `keycloak.v2` wyświetla go pod nagłówkiem formularza rejestracji
  i uzupełnienia profilu, po gwiazdce): „Pola wymagane. To demo: nie podawaj prawdziwych danych.”. Szablon escapuje
  teksty, więc link do polityki prywatności jest w stopce formularza każdej strony realmu: `footer.ftl` motywu
  `worf-store` (szablon, który Keycloak zostawia pusty na stopkę motywu) z linkami „Wróć do sklepu” i „Polityka
  prywatności”. Adres sklepu to tekst realmu `storeUrl` z `${STORE_URL}` pliku realmu (compose i chart podstawiają go
  jak w adresach klientów).
- W klastrze import istniejącego realmu (`partialImport`) nie zmienia tekstów, więc Job po ustawieniach realmu wysyła
  `<realm>.localization.<język>.json` do `POST /admin/realms/<realm>/localization/<język>` (dodaje albo zastępuje
  podane klucze, innych nie usuwa). Lokalnie realm importuje się przy starcie Keycloaka tylko, gdy go nie ma:
  istniejący lokalny realm dostaje tekst po `make keycloak-reset`.
