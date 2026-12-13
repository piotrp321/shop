---
name: admin-patterns
description: "Wzorce i pułapki ekranów panelu administracyjnego (Vue, Reka UI): menu i trasy szczegółów, ConfirmDialog, PageHeader i okruszki, fokus po akcji, region tabeli i RowActions, perPage list cen i stanów, kwoty i czas Europe/Warsaw, dodawanie komponentu shadcn-vue, testy okien, menu i comboboxów w jsdom. Użyj przy nowym albo zmienianym ekranie, liście, formularzu lub oknie w apps/admin/src i przy ich testach Vitest."
---

# Panel: wzorce ekranów, okien i list

Zasady (standard listy i formularza, ochrona szkicu, tokeny, reguły ESLint) są w `apps/admin/CLAUDE.md`, „Wygląd”;
ogólna weryfikacja interfejsu w skillu `qa`. Tu jest to, jak istniejące elementy panelu są zbudowane i co przy nich
łatwo zepsuć.

## Menu, trasy i `aria-current`

- `AppMenu` i `AppMenuItem` renderują `src/layout/menu.ts`: tylko bieżąca pozycja ma `aria-current="page"` (zwykły
  `<a>`, nie `aria-current` z RouterLink). Region grupy ma `id` z `useId()` instancji menu (sidebar i szuflada są
  razem w DOM).
- RouterLink oznacza `aria-current` każdy link do bieżącej trasy, dlatego okruszki `PageHeader`, `RowActions`
  i pozycje menu to zwykłe `<a>`.
- Lista i jej szczegóły albo formularz to trasy jednej ścieżki, więc pozycja menu zostaje aktywna na szczegółach:
  zamówienia (`OrdersView` pod `/orders` i `OrderDetailView` pod `/orders/:orderId`, ścieżka `orders`), klienci
  (`/customers` i `/customers/:customerId`, ścieżka `customers`, menu Sklep › Klienci), promocje (`/promotions`,
  `/promotions/new`, `/promotions/:id`, ścieżka `promotions`) i kody rabatowe (`/discount-codes`,
  `/discount-codes/new`, `/discount-codes/:id`, ścieżka `discount-codes`).

## `ConfirmDialog` i fokus po akcji

- `ConfirmDialog` (na `AlertDialog`): tytuł z nazwą obiektu, opis skutku, przycisk skutku (`destructive`: czerwony,
  inaczej niebieski) i „Wróć” z domyślnym fokusem; zamknięcie (`Escape`, „Wróć”, akcja) oddaje fokus elementowi,
  który go miał przy otwarciu, a gdy ten zniknął, wskazanemu nagłówkowi (`fallback-focus`); zdarzenie `confirm`.
- Akcja, której odmowę API ma powiedzieć okno, wyłącza `close-on-confirm`: potwierdzenie zostawia okno otwarte
  (zamyka je widok przez `open`), `busy` blokuje przycisk na czas żądania przez `aria-disabled` (nie `disabled`,
  który oddałby fokus `body`), a `error` jest w oknie (`role="alert"`, `tabindex="-1"`) i dostaje fokus, gdy się
  pojawi.
- `focusAfterAction(wyzwalacz, nagłówek)` z `src/lib/focus.ts` to ta sama reguła dla akcji, które zmieniają zestaw
  przycisków (po odpowiedzi API ekran woła ją sam, gdy dialog zamknął się wcześniej).

## `PageHeader`

- H1 (`tabindex="-1"`, udostępnia `focus()` i element `heading`, np. na `fallback-focus` okna; slot `status` stoi
  tuż za H1, np. `Badge` statusu zamówienia) i okruszki (`<nav aria-label="Okruszki">` zaczynają się od „Pulpit”,
  ostatnia pozycja bez linku z `aria-current="page"`; zwykłe `<a>`, patrz wyżej).

## Listy

- Tabela (`src/components/list/`) przewija się w swoim regionie (`role="region"` z nazwą z prop `label`,
  `tabindex="0"`) z cieniem przy krawędzi, za którą jest dalsza treść.
- `RowActions`: kwadratowe przyciski 34 px z ikoną i nazwą dostępną „Czasownik: nazwa obiektu” (zewnętrzny adres
  dopisuje „ (otwiera się w nowej karcie)”, `target="_blank"` `rel="noopener"`) oraz podpowiedzią z tą samą nazwą;
  zwykły link, nie `RouterLink` (router nie oznacza go `aria-current`), klik z modyfikatorem zostaje przeglądarce.
- Strona cen (`src/prices/pricePage.ts`, wybór wariantów promocji) i lista stanów (`src/inventory/stockPage.ts`, żądanie
  `GET /stock`) wysyłają `perPage` do API zawsze, bo domyślne API to 25, a te listy zaczynają od 10.
- Listy produktów, stanów i wybór wariantów promocji dostają z API `degraded: true`, gdy strona przyszła z bazy
  zamiast z indeksu. Źródło strony przekazuje je w `PageResult` (`useCursorPager` zwraca `degraded`), a widok pokazuje
  `DegradedNotice` (`src/components/list/`): region `role="status"` jest zawsze w stronie, zmienia się tylko tekst.
- Czekanie listy produktów na własny zapis: akcja zmieniająca produkt woła `ownWrites.record(id, version)` z wersją
  z odpowiedzi; `ProductsView` używa `useIndexingConfirmation(refresh)`, które pyta
  `GET /products/{id}/search-status?version=` co `CHECK_INTERVAL_MS`, odświeża listę raz i po `GIVE_UP_AFTER_MS` albo
  błędzie pokazuje przycisk ręcznego odświeżenia. Testy podmieniają zegar (`vi.useFakeTimers`) i czyszczą
  `ownWrites.clear()` przed każdym testem (wzór: `tests/ProductsViewIndexing.test.ts`).

## Formularze

- `SaveBar` ma ujemne marginesy równe paddingowi `<main>`.

## Kwoty i czas

- `src/prices/format.ts`: kwoty z groszy i stawki z punktów bazowych przez `Intl`, `formatDateTime` (czas polski
  niezależnie od strefy przeglądarki) i `sourceLabel` (etykiety źródeł zmiany: Pracownik, Dane demo, Uzgodnienie
  podatkowe).
- `src/prices/parseGross.ts`: tekst kwoty w złotych na grosze na cyfrach tekstu.
- `src/promotions/time.ts` zamienia wartość pola `datetime-local` (czas `Europe/Warsaw`) z i na moment RFC 3339
  przez `Intl`: godzina z przejścia na czas letni, która nie istnieje, jest błędem pola, a godzina
  powtórzona jesienią daje pierwsze wystąpienie.

## Nowy komponent shadcn-vue

- Dodaje się go CLI w kontenerze i poprawia (klasy palety na tokeny, polskie teksty); `components.json` jest
  w `apps/admin`.

## Testy komponentów

- Komponenty z Reka UI (okna, menu, combobox) testuje się w jsdom z atrapami `ResizeObserver`, `scrollIntoView`
  i przechwytywania wskaźnika w `tests/setup/jsdom-mocks.ts` (konfiguracja Vitest `setupFiles`); zawartość okien
  i list rozwijanych trafia do `document.body`, więc testy montują z `attachTo: document.body` i czyszczą je po
  teście.
- Testy `useCursorPager` i `useListUrlState` używają routera w pamięci.
