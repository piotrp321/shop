# KASA-FIXES: odroczone uwagi kasy i koszyka

Mały epik ze zgłoszeń #865, #887, #898, #899, #902, #910. Zakres: sklep (koszyk, kasa) i test współbieżności API.
Poza zakresem: nagłówek sklepu (sesja naprawy #1397), Elasticsearch, panel, limit BFF → API (PR #1398, OPS-GUARDS).
Ceny, sumy i wynik zamówienia liczy wyłącznie API; wygląd według Framo Megastore 1. Zakres i decyzje zaakceptował
właściciel 2026-12-13.

## Działanie

| Nr | Zgłoszenie | Działanie |
|----|------------|-----------|
| K1 | #865a: żądania przeglądarki → BFF bez limitu | Każde wywołanie BFF z przeglądarki (`src/api/client.ts`, `fetchBff`) kończy się po 20 s (`BROWSER_TIMEOUT_MS`, powyżej 15 s limitu BFF → API z #1398) wynikiem `failed`. Kasa traktuje go jak wynik niepewny: próba zostaje z tym samym `Idempotency-Key` i treścią (także po odświeżeniu strony, `sessionStorage`). Koszyk nie wysyła zapisu drugi raz: kolejka się zwalnia, koszyk jest odczytywany od nowa i zmiana już widoczna w odczycie (zapis wykonany po limicie przeglądarki) liczy się jako zapisana; inaczej linia pokazuje ogólny błąd zapisu. Wartość pola zostaje |
| K2 | #865b: linki wyjścia z kasy aktywne w trakcie składania | W trakcie składania (i odczytu po odrzuceniu) linki kasy: ścieżka, etapy zamówienia, „Zaloguj się”, „Edytuj koszyk” mają `aria-disabled` i nie nawigują (`blockedLink`, ten sam mechanizm `aria-disabled` co pola). Nagłówek bez zmian |
| K3 | #887: „Usuń” trafia w pozycję, która podjechała pod kursor | Gdy usunięcie jest w drodze, wszystkie „Usuń” są nieaktywne. Po przesunięciu wierszy (zmiana liczby linii) naciśnięcie myszy, która od tego czasu się nie ruszyła (mniej niż 4 px, `pointer-release.ts`), jest ignorowane: celowało w wiersz, który odjechał. Klawiatura (`detail` 0), dotyk i mysz po ruchu działają normalnie. Bez zaślepek i „Cofnij” |
| K4 | #898: stan próby zamówienia jako jeden jawny stan | `useOrderAttempt` (`src/checkout/order-attempt.ts`, `useReducer`): faza (`idle`, `reading-buyer`, `checking-code`, `placing`, `reading-changes`, `refreshing`), klucz, niepewna próba z notą i nieaktualne podsumowanie. Żądanie zaczyna `begin`, które zajmuje próbę od razu (drugi Enter w tym samym renderze nic nie wysyła); zajęcie kończy dopiero zatwierdzony render z fazą `idle`, więc klik między odpowiedzią API a jej renderem też nic nie wysyła |
| K5 | #899: testy współbieżności wykonują jedną gałąź | `PlaceOrderConcurrencyTest`: O5, O8–O10, O12 wymuszają kolejność blokady koszyka (`docs/features/checkout/spec.md`, „Współbieżność”) i sprawdzają wynik obu gałęzi; bez czekania na czas i bez zmian kodu produkcyjnego |
| K6, K7, K9 | #902.1, 902.2, 902.4 | Działały już przed epikiem (STORE-DESIGN część 2, #1377; `docs/features/store-design/spec.md`): po 401 kasa pokazuje sam komunikat z logowaniem wracającym do kasy, lista zmian po 409 ma teksty podsumowania, a odczyt bez różnicy mówi, że nic się nie zmieniło. Testy w `CheckoutPage.test.tsx` |
| K8 | #902.3: podsumowanie po nieudanym odczycie bez oznaczenia | Gdy odczyt podsumowania po odrzuceniu (kod rabatowy, niedostępna metoda dostawy, brak towaru i inne 409 do poprawienia w koszyku) się nie uda, kasa pokazuje notę o możliwej nieaktualności z przyciskiem „Odśwież podsumowanie”, a przycisk zamówienia ma `aria-disabled` (klik przenosi fokus na odświeżenie). Nieudane odświeżenie mówi o tym w regionie `role="status"` przy przycisku. Udany odczyt (odświeżenie, kod, usunięcie kodu) zdejmuje notę; jeśli podsumowanie się zmieniło, kasa pokazuje zmiany, a zamówienie idzie dopiero kolejnym kliknięciem z nowym kluczem; bez zmian mówi „Podsumowanie jest aktualne.” i przenosi fokus na przycisk zamówienia |
| K12 | #902.7: ostrzeżenie zostaje po próbie, która nic nie złożyła | Ponowienie niepewnej próby z tym samym kluczem rozstrzyga ją także odpowiedzią 409 API, której API udziela dopiero po sprawdzeniu klucza (koszyk zmieniony, kwota, kod, dostawa, stan, limit nieopłaconych i inne). Próba znika, formularz wraca z jej danymi, a odrzucenie jest obsłużone jak przy nowym zamówieniu. Nie rozstrzygają: 409 `cart_empty` i `buyer_changed` (BFF daje je sam), 404 (API szuka koszyka przed kluczem), 401, 422, 429, 503 i brak odpowiedzi |
| K13 | #910.1: brakujące przypadki | Testy zachowania kasy: zmiana dostawy i kodu po niepewnym wyniku, pole po dwóch niepewnych wynikach, kod w kasie z nieaktualnym podsumowaniem |
| K14 | #910.2: „Nie udało się złożyć zamówienia” dla odpowiedzi bez `detail` | `placeOrder` rozróżnia po semantyce: 404 i 422 są odrzuceniem tylko jako problem RFC 9457 (`detail` albo `violations`), 409 tylko ze znanym `type`; każda inna odpowiedź (strona proxy, nieznany `type`) to wynik niepewny. Tekst „Nie udało się złożyć zamówienia” zostaje dla jednoznacznego odrzucenia bez `detail` |
| — | #910.3: test dymny drukuje koszyk | Już naprawione: `infra/k8s/smoke/checks.py` nie odpytuje koszyka |

## Wycięte

- **K10** (#902.5, zmiana tekstu niepewnej próby bez ogłoszenia): nie odtwarza się. Komunikat niepewnej próby to
  `role="alert"` z fokusem po każdej odpowiedzi ponowienia, a formularz jest zablokowany, dopóki próba zostaje, więc
  opisanej edycji nie da się wykonać.
- **K11** (#902.6, koszyk po zamówieniu z innej karty): koszyk nie zna potwierdzonego zamówienia bez nowego zapytania
  API albo synchronizacji kart (ciasteczko potwierdzenia czyta tylko serwer stron kasy), czego właściciel nie chce.
  Komunikat „Pozycja została już usunięta” zostaje.
- **#910.4** (dodatkowy odczyt Redisa w `GET /auth/session`): poza zakresem do czasu pomiarów wydajności.
