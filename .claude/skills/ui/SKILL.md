---
name: ui
description: Projektowanie, implementacja i weryfikacja interfejsu sklepu (Next.js) i panelu administracyjnego (Vue). Użyj przy każdym nowym albo zmienianym ekranie, formularzu, liście, oknie dialogowym i komponencie oraz przy ocenie wyglądu, responsywności, obsługi klawiaturą i dostępności na działającej aplikacji.
---

# Interfejs: projekt, implementacja, weryfikacja

## Projekt i implementacja

- **Sklep:** kierunek wizualny w `docs/features/visual-design/spec.md` („Wybrany kierunek”), tokeny w
  `apps/store/src/styles/tokens.css`, zasady w `apps/store/CLAUDE.md` („Wygląd”, „Obrazy”). **Panel:** tokeny w
  `apps/admin/src/styles/tokens.css`, zasady w `apps/admin/CLAUDE.md` („Wygląd”), standardy list, formularzy i okien
  w specyfikacjach panelu w `docs/features/`.
- Najpierw istniejące komponenty (`src/components/ui` i komponenty obszaru); nowy tylko wtedy, gdy żaden nie pasuje.
  Kolory, typografia, odstępy i promienie z tokenów, bez wartości jednorazowych. Nowy rozmiar obrazu dopisuje się do
  listy rozmiarów, nie w komponencie.
- Front wyświetla to, co policzy API: żadnych cen, sum ani dostępności liczonych w przeglądarce. Dane wyłącznie
  wygenerowanym klientem.
- Każde zapytanie ma stan ładowania, pusty i błędu; każdy ekran działa przy 375 px. Komunikaty po polsku.
- Każda kontrolka ma etykietę i działa z klawiatury. Po akcji (zapis, zamknięcie okna, błąd, usunięcie elementu,
  zmiana strony listy) fokus trafia w określone miejsce, nigdy na `body`; statusy asynchroniczne są w `aria-live`.
- Formularz, który po odpowiedzi żądania nadpisuje pola albo nawiguje, na czas żądania blokuje pola albo zachowuje
  zmiany wpisane w tym czasie. Dotyczy zapisu i odczytu („Odśwież”, ponowne wczytanie po błędzie).

Wzorce ekranów panelu (menu, trasy szczegółów, okna potwierdzenia, fokus po akcji, pasek zapisu, testy komponentów
Reka UI): skill `admin-patterns`.

## Weryfikacja na działającej aplikacji

Narzędzie i jego pułapki: `e2e/CLAUDE.md`, „Skrypty agenta”. Sprawdzasz ekrany i stany, które zmiana dotyka, także
błąd, pusty stan i ładowanie; przez pozostałe tylko przechodzisz.

- **Zrzuty oglądasz** (Read pliku PNG). Drzewo dostępności i axe uzupełniają ocenę, nie zastępują jej. Ekran bez
  obejrzanego zrzutu jest niesprawdzony.
- **Rozmiary.** Sklep: 375, 768 i 1440 px. Panel: 1280, 768 i 375 px oraz reflow przy 320 × 640 px, także każde
  otwarte okno, szuflada i menu.
- **Układ.** Brak poziomego przewijania strony (`document.documentElement.scrollWidth` równe `clientWidth`); okna,
  menu, listy rozwijane i podpowiedzi mieszczą się w szerokości ekranu (w panelu
  `[data-reka-popper-content-wrapper]`: `x ≥ 0` i `x + width ≤ szerokość`); cele dotyku co najmniej 24 × 24 px.
- **Klawiatura.** Tab i Shift+Tab przez wszystkie elementy, Enter i spacja na przyciskach, Escape w oknach
  i szufladzie, strzałki w menu i listach wyboru. Kolejność zgodna z układem, fokus widoczny (zrzut po Tab), po
  zamknięciu okna wraca na wyzwalacz. Akcje, po których przycisk znika albo się wyłącza (opcja listy, filtr,
  usunięcie, strona listy), wykonaj też myszą i sprawdź, że `document.activeElement` nie jest `body`.
- **Najdłuższe wartości.** Rekord z tekstem o długości `maxlength` pola, bez spacji: przy 768, 375 i 320 px
  wymagane kolumny są widoczne bez poziomego przewijania strony, a tekst się zawija albo jest obcięty z dostępem do
  pełnej wartości.
- **Żądanie w toku.** `page.route` wstrzymuje odpowiedź zapisu i każdego odczytu, który zastępuje pola; w tym
  czasie zmień pole i sprawdź, że jest zablokowane albo że zmiana przetrwała po zwolnieniu odpowiedzi.
- **Stany.** Pusty stan danymi, błąd i ładowanie przez `page.route` (`route.fulfill({ status: 500 })`, opóźnione
  `route.continue()`). Żądań renderowania po stronie serwera Next.js `page.route` nie widzi: taki stan sprawdź testem
  jednostkowym strony albo oznacz jako niesprawdzony.
- **Obrazy sklepu.** `currentSrc` i `naturalWidth` względem wyświetlanej szerokości: nie pikselowe i nie
  wielokrotnie za duże; kadrowanie bez zniekształceń; `alt` opisowy dla treści, pusty dla ozdób.
- **Spójność.** Te same przyciski, pola, karty i komunikaty wyglądają i zachowują się tak samo między ekranami
  (`getComputedStyle` względem tokenów). Oceniasz charakter, hierarchię i układ, nie różnice o piksel; makieta
  kierunku sklepu jest ilustracją, nie wzorcem pikselowym.
- **Dostępność według wpływu.** Naruszenie axe jest dowodem, nie wyrokiem: potwierdź, że elementu nie da się
  obsłużyć klawiaturą, czytnik nie dostaje nazwy albo tekst potrzebny do zadania jest nieczytelny.

Problem jest potwierdzony, gdy test z mierzalnym oczekiwaniem (nazwa dostępna, `boundingBox`, `scrollWidth`, kolor
z `getComputedStyle`, element z fokusem) pada dwa razy od czystego stanu (`--repeat-each 2`). Wrażenie bez
mierzalnego oczekiwania to uwaga. Potwierdzony problem na zmienianym ekranie naprawiasz w tej zmianie, a jego test
trafia do testów aplikacji albo E2E, jeśli da się go tam utrzymać.

## Kto weryfikuje

Jeden ekran po drobnej zmianie sprawdza sesja sama. Kilka ekranów, nowy ekran albo zmiana wspólnej powłoki idzie do
agenta `verifier` (domyślny model wystarcza): zrzuty zostają poza kontekstem głównej sesji. W zleceniu: wymagania,
lista zmienionych plików frontu, katalog i adresy stosu; bez oczekiwanych wyników. Zlecaj na zacommitowanym
stanie i po jego pracy sprawdź, że `git status --porcelain` jest pusty.
