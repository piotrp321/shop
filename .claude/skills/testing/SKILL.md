---
name: testing
description: Strategia i jakość testów. Użyj przy projektowaniu testów nietrywialnej zmiany, przy poprawce błędu, przy teście współbieżności albo integracji z usługą oraz gdy trzeba zdecydować, na jakim poziomie testować (jednostkowy, integracyjny, funkcjonalny, E2E) i których testów nie pisać.
---

# Testy

Miarą jest to, czy test pada, gdy zachowanie jest zepsute. Liczba testów nią nie jest: od 2026-11-18 przybyło tu
ponad dwa razy więcej linii testów niż kodu, a błędy i tak wychodziły w przeglądzie.

## Kolejność

- Logika domeny i aplikacji oraz poprawka błędu: najpierw test, który nie przechodzi z właściwego powodu, potem kod.
  Nie odtwarzaj tego po fakcie i nie dokumentuj przebiegu; test, który przeszedł od razu, sprawdź, psując kod na
  chwilę.
- Konfigurację i infrastrukturę weryfikują komendy, bez sztucznego testu.

## Skąd brać przypadki

- Z kontraktu, nie tylko z tabeli wymagań: każde wejście, które endpoint, komenda albo funkcja przyjmuje, ma wynik
  określony w teście albo świadomie pominięty.
- Pole wejściowe API, parametr zapytania albo identyfikator w ścieżce: wartości pasujące do typu z
  `apps/api/tests/Support/InputConformance/InputValues.php`, dopisane do testu funkcjonalnego endpointu.
- „Lista jakości” w głównym `CLAUDE.md` w części, której dotyczy zmiana; przy zmianie reguły porównania albo
  normalizacji przypadki z różnicy starej i nowej reguły.
- Poprawka błędu: test na granicy klasy błędu, nie tylko na zgłoszonym przykładzie, i ten sam test dla pozostałych
  miejsc znalezionych `git grep`.
- Reguła albo kontrola (lint, Deptrac, walidator, sonda): testy prób obejścia. Skrypt, komenda albo cel Makefile:
  także ścieżka błędu (brak pliku, błąd narzędzia, niedziałająca usługa).

## Poziom

- Scenariusz ma jeden test na najniższym poziomie, który go wiarygodnie sprawdza. Nie powtarzaj tego samego
  przypadku jako testu jednostkowego, funkcjonalnego i E2E.
- Wzorce każdej aplikacji są w sekcji „Testy” jej `CLAUDE.md` (API: adaptery in-memory dla logiki, prawdziwe usługi
  dla infrastruktury, fabryki Foundry, wzorce testów współbieżności i przeplotu; sklep i panel: Vitest, podział
  na testy bez usług i na usługach stosu). Przeczytaj ją przed pierwszym testem w aplikacji.
- E2E tylko dla krytycznych ścieżek użytkownika z `docs/vision.md` i zachowań widocznych dopiero na pełnym stosie.
  Test nie zależy od stanu zostawionego przez inny plik; wag części E2E zadanie nie zmienia (`e2e/CLAUDE.md`).
- Test na usługach stosu trafia do CI w tym samym PR co kod.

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
- Front: test wstrzymuje odpowiedź, zmienia pole i dopiero wtedy ją zwalnia.
- Czas przez fałszywe zegary albo odpytywanie z limitem, nie przez `sleep` na zapas.

## Istniejące testy

Test osłabiony, pominięty albo usunięty bez podstawy w zmienionym wymaganiu jest błędem, także przy naprawianiu
czerwonego CI. Niestabilny test naprawia się u przyczyny; ponowienie przebiegu nie jest naprawą, a test, który przeszedł po
ponowieniu, nie jest przez to nieszkodliwy (`debugging`, „CI czerwone”).

## Wiedza podsystemów

Testy kolejek i zdarzeń (kernel `test_messaging`, ponowienia): skill `messaging`. Testy planów zapytań, migracji
i generatora danych: skill `persistence`. Testy indeksu wyszukiwania: skill `search`. Testy BFF sklepu i dublery:
skill `store-bff`. Testy okien, menu i comboboxów panelu w jsdom: skill `admin-patterns`. Testy Sentry bez konta:
skille `store-sentry` i `admin-runtime`. Test, który pada albo przechodzi bez widocznego powodu: skill `debugging`.

## Uruchamianie

Lokalnie testy celowane w zmianę i `check` aplikacji. PR do `develop` ma w CI tylko `quick` (analiza statyczna, lint,
audyty, testy jednostkowe, kontrakt), więc testy integracyjne, funkcjonalne i E2E zmienianego obszaru uruchamiasz
lokalnie i opis PR podaje wynik; pełny zestaw biegnie dopiero w kandydacie do `main` (`docs/features/ci/spec.md`). Po zmianie commita usuń
`apps/api/var/cache/test*` przed testami API.
