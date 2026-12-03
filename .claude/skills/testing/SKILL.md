---
name: testing
description: Strategia i jakość testów. Użyj przy projektowaniu testów nietrywialnej zmiany, przy poprawce błędu, przy teście współbieżności albo integracji z usługą oraz gdy trzeba zdecydować, na jakim poziomie testować (jednostkowy, integracyjny, funkcjonalny, E2E) i których testów nie pisać.
---

# Testy

Miarą jest to, czy test pada, gdy zachowanie jest zepsute, nie liczba testów. Zakres jest proporcjonalny do ryzyka:
gwarancje (pieniądze, zamówienia, płatności, stany, uprawnienia, bezpieczeństwo, współbieżność, spójność danych)
testuje się w pełni, resztę jednym testem na przypadek.

## Kolejność

- Logika domeny i aplikacji oraz poprawka błędu: najpierw test, który nie przechodzi z właściwego powodu, potem kod.
  Nie odtwarzaj tego po fakcie i nie dokumentuj przebiegu; test, który przeszedł od razu, sprawdź, psując kod na
  chwilę.

## Skąd brać przypadki

- Z kontraktu, nie tylko z tabeli wymagań: każde wejście, które endpoint, komenda albo funkcja przyjmuje, ma wynik
  określony w teście albo świadomie pominięty.
- Pole wejściowe API, parametr zapytania albo identyfikator w ścieżce: wartości pasujące do typu z
  `apps/api/tests/Support/InputConformance/InputValues.php`, dopisane do testu funkcjonalnego endpointu.
- „Lista jakości” w głównym `CLAUDE.md` w części, której dotyczy zmiana; przy zmianie reguły porównania albo
  normalizacji przypadki z różnicy starej i nowej reguły.
- Poprawka błędu: test na granicy klasy błędu, nie tylko na zgłoszonym przykładzie. Gdy `git grep` znajduje tę samą
  wadę w kilku miejscach, poprawka i jej test trafiają do wspólnego mechanizmu, nie do każdego miejsca osobno.
- Reguła bezpieczeństwa (uprawnienia, wejście, sekrety, limity, bramka pochodzenia): testy prób obejścia. Skrypt,
  komenda albo cel Makefile uruchamiany w CI, przy wdrożeniu albo na danych produkcji: także ścieżka błędu (brak
  pliku, błąd narzędzia, niedziałająca usługa).

## Poziom

- Przypadek ma jeden test na najniższym poziomie, który go wiarygodnie sprawdza. Nie powtarzaj go jako testu
  jednostkowego, funkcjonalnego i E2E; przed dopisaniem testu sprawdź (`git grep` po zachowaniu), czy już go nie ma.
- Wspólny mechanizm (composable, trait, middleware, subskrybent, pomocnik) ma swoje scenariusze raz, przy
  mechanizmie. Miejsce, które go używa, ma jeden test podłączenia na rodzaj użycia.
- Wzorce każdej aplikacji są w sekcji „Testy” jej `CLAUDE.md` (API: który poziom dla domeny, handlera i endpointu,
  prawdziwe usługi dla infrastruktury, fabryki Foundry, wzorce testów współbieżności i przeplotu; sklep i panel:
  Vitest, podział na testy bez usług i na usługach stosu). Przeczytaj ją przed pierwszym testem w aplikacji.
- E2E tylko dla krytycznych ścieżek użytkownika z `docs/vision.md` i zachowań widocznych dopiero w przeglądarce na
  pełnym stosie (nawigacja między stronami, axe, reflow). Kryterium akceptacji nie jest poleceniem napisania testu
  E2E, a plik nazywa się od ścieżki użytkownika, nie od epiku. Test nie zależy od stanu zostawionego przez inny
  plik; wag części E2E zadanie nie zmienia (`e2e/CLAUDE.md`).

## Czego nie pisać

- Testów szczegółów implementacji: kolejności wywołań prywatnych metod, struktury klas, tekstu, którego nikt nie
  czyta. Zmiana wewnętrzna bez zmiany zachowania nie powinna łamać testów.
- Atrap tego, co jest przedmiotem testu. Atrapa portu zewnętrznego jest w porządku; atrapa repozytorium w teście,
  który ma sprawdzić zapytanie, niczego nie sprawdza.
- Asercji „coś zostało zgłoszone” tam, gdzie da się sprawdzić, co dokładnie (identyfikator reguły, liczba błędów,
  pole naruszenia, kod HTTP, skutek uboczny albo jego brak).
- Testów, które przechodzą dla zepsutego kodu: sam kod 200, sama obecność elementu, snapshot całej strony.

## Współbieżność i czas

- Wyścig testuje się deterministycznie: uczestnik zatrzymany w znanym punkcie, konkurent zatwierdza, pierwszy rusza
  dalej. Wzorce: `apps/api/CLAUDE.md`, „Testy”.
- Handler wołający port zewnętrzny po sprawdzeniu: asercja na wywołaniach fałszywego portu, nie tylko na stanie bazy.
- Czas przez fałszywe zegary albo odpytywanie z limitem, nie przez `sleep` na zapas.

## Istniejące testy

Test osłabiony albo pominięty po to, żeby przeszła zmiana, jest błędem, także przy naprawianiu czerwonego CI.
Usunąć wolno test, którego wymaganie się zmieniło, test z listy „Czego nie pisać” i test przypadku, który sprawdza
już inny test na poziomie z sekcji „Poziom”; opis PR podaje, co zostaje w zamian. Testy gwarancji zostają.
Niestabilny test naprawia się u przyczyny; ponowienie przebiegu nie jest naprawą, a test, który przeszedł po
ponowieniu, nie jest przez to nieszkodliwy (`debugging`, „CI czerwone”).

## Wiedza podsystemów

Testy kolejek i zdarzeń (kernel `test_messaging`, ponowienia): skill `messaging`. Testy planów zapytań, migracji
i generatora danych: skill `persistence`. Testy indeksu wyszukiwania: skill `search`. Testy BFF sklepu i dublery:
skill `store-bff`. Testy okien, menu i comboboxów panelu w jsdom: skill `admin-patterns`. Testy Sentry bez konta:
skille `store-sentry` i `admin-runtime`. Test, który pada albo przechodzi bez widocznego powodu: skill `debugging`.

## Uruchamianie

Lokalnie testy celowane w zmianę i `check` aplikacji; testy integracyjne, funkcjonalne i E2E zmienianego obszaru
też lokalnie, bo PR do `develop` ma w CI tylko `quick`. Po zmianie commita usuń `apps/api/var/cache/test*` przed
testami API.
