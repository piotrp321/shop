# Plan: ekran „Opinie” w panelu według Paces

Plan zatwierdzony przez właściciela 2026-12-13 ze zmianami w §3. Polecenie właściciela: „opinie produktów trzeba zrobić jak
najbardziej podobne do tego, zachowując nasze funkcjonalności”. Działanie opinii opisuje
`docs/features/reviews/spec.md`; po ukończeniu sekcja „Panel” tej specyfikacji dostaje nowy opis, a plan się usuwa.

Poza zakresem (przegląd całego panelu w osobnej sesji): logowanie, topbar, sidenav, `PageHeader` i okruszki. Admin nie
musi spełniać WCAG (decyzja właściciela z 2026-12-13); klawiatura, etykiety i fokus z listy jakości zostają.

## 1. Ekran wzorca

Paces Tailwind, skórka Minimal, `apps-ecommerce-reviews.html` (kopia lokalna:
`Tailwind CSS/HTML/Vite/Admin/src/apps-ecommerce-reviews.html`, wersja Vue `Vue/Admin/src/views/admin/apps/ecommerce/reviews/`;
online `https://themes.coderthemes.com/paces/tailwind/apps-ecommerce-reviews.html?minimal`). Jedyny ekran opinii
w sekcji eCommerce; drugi kandydat, sekcja opinii w szczegółach produktu (`ProductReviews.vue`), dotyczy jednego
produktu i należy do planu produktów.

Cały ekran to jedna karta:

1. **Pas podsumowania** (dolna ramka przerywana), od `lg` dwie kolumny rozdzielone pionową ramką przerywaną:
   - lewa (siatka 7/5): ilustracja ocen (80 px), średnia „4.92” 20 px pogrubiona z żółtą gwiazdką, „Based on 245
     verified reviews”, opis 12 px szary, badge „+12 new this week” (zielony na tle zielonym 15%); obok rozkład
     5★…1★: etykieta, pasek 8 px (tło `default-100`, wypełnienie `primary`, zaokrąglony), liczba w szarym badge’u;
   - prawa: wykres warstwowy liczby opinii z 30 dni (185 px, zielony `#1ab394`, wypełnienie 30%, gładka linia 2 px,
     etykiety osi X obrócone, podpowiedź „N Reviews” po najechaniu).
2. **Pasek karty** (`card-header`): po lewej szukaj z ikoną lupy („Search reviews...”); po prawej liczba wierszy
   (natywny select 5/10/15/20), „Export” (przycisk z ramką, ikona pobierania, strzałka; menu PDF/CSV/Excel),
   „View All” (przycisk z ramką i strzałką; menu All/Pending/Approved/Disabled). Ukryty „Delete” pojawia się po
   zaznaczeniu wierszy.
3. **Tabela** (`table-hover`, nagłówek 11 px uppercase na tle `default-100/50`, dolna ramka przerywana): zaznaczanie
   (checkbox i „zaznacz wszystko”), Produkt (zdjęcie 44 px zaokrąglone + nazwa jako link, kolor primary po najechaniu),
   Reviewer (awatar 32 px okrągły, imię i nazwisko 14 px/500, e-mail 12 px szary), Review (gwiazdki, tytuł 14 px/500,
   treść 14 px kursywą w cudzysłowie, szerokość 20 rem), Date (dzień i pod nim szara godzina 12 px), Status (badge 11 px
   „Published” zielony, „Pending” żółty), Actions (oko, edycja, kosz: kwadraty z ramką, ciemniejsza ramka po
   najechaniu). Nagłówki Product, Reviewer, Date i Status sortują (strzałki ↑↓, sortowanie po stronie przeglądarki).
4. **Stopka karty**: „Showing 1 to 5 of N reviews” i numerowana paginacja.

Stany: wzorzec nie ma stanu ładowania, pustego ani błędu (dane statyczne); na 375 px pas podsumowania układa się
w jedną kolumnę, a tabela przewija się poziomo w swoim regionie.

## 2. Nasze funkcje i mapowanie

Dziś (`ReviewsView`, `GET /admin/reviews?status=&after=&perPage=`, `POST …/approval|rejection` z `expectedVersion`):
filtr statusu (Do moderacji domyślnie, Opublikowane, Odrzucone, Wszystkie) w adresie, 10/25/50 na stronę, eksport CSV
(`reviews`), kolumny Produkt (link do edycji, „Produkt usunięty”), Autor, Opinia (gwiazdki, treść), Data, Status,
akcje „Opublikuj” i „Odrzuć” w wierszu (tylko decyzja zmieniająca opinię), toast i `aria-live`, fokus po decyzji, 409
i 404 z komunikatem nad listą, stany ładowania, pusty, błąd, brak dostępu, paginacja kursorowa z `total`.

| Element wzorca | U nas po zmianie | Dane |
|---|---|---|
| Średnia, „na podstawie N”, opis, badge „+N w tym tygodniu” | średnia, „na podstawie N”, opis; bez badge’a (D2) | **D1** nowy endpoint |
| Rozkład 5★…1★ z paskami i liczbami | to samo | **D1** |
| Wykres 30 dni | brak (**D2**) | – |
| Ilustracja ocen | kompozycja z ikon Lucide (koło z „ptaszkiem” i pięć gwiazdek) | grafika wzorca nie może trafić do repo (licencja) |
| Szukaj opinii | **D3** | nowy filtr API |
| Liczba wierszy | select w stylu wzorca, wartości 10/25/50 (wspólne dla list panelu) | – |
| „Export” z menu | przycisk „Eksportuj” w stylu wzorca z menu z jedną pozycją „CSV” | – |
| „View All” z menu statusów | przycisk z menu: Do moderacji, Opublikowane, Odrzucone, Wszystkie | – |
| Zaznaczanie, „Delete” | **D6** | – |
| Zdjęcie produktu | **D4** | pole odpowiedzi |
| Awatar, nazwa, e-mail autora | awatar z inicjałami (wzorzec awatara Paces), podpis „Jan K.”, bez e-maila (**D5**) | – |
| Gwiazdki, tytuł, treść | gwiazdki i treść kursywą w cudzysłowie; tytułu nie ma (poza zakresem opinii) | – |
| Data z godziną pod spodem | dzień i szara godzina, czas polski | – |
| Status | badge: Do moderacji (żółty), Opublikowana (zielony), Odrzucona (czerwony) | – |
| Oko, edycja, kosz | „Opublikuj” i „Odrzuć” w kwadratach z ramką wzorca (**D7**) | – |
| Sortowanie w nagłówkach | brak: API sortuje tylko od najnowszej (odstępstwo) | – |
| „Showing 1 to 5 of N” + numery stron | „Pokazano 1–25 z N” + poprzednia/następna (`ListPager`, kursor przy skali; odstępstwo) | – |

## 3. Decyzje właściciela (2026-12-13)

| # | Decyzja |
|---|---|
| D1 | Pas podsumowania: średnia, liczba opublikowanych opinii i rozkład 1–5, pod warunkiem wydajnego odczytu, z istniejących mechanizmów: suma istniejącej tabeli `review_product_rating` i istniejący `RatingSummaryView` (ten sam kształt co podsumowanie produktu w sklepie), `GET /api/v1/admin/reviews/summary`. Bez nowych tabel agregacyjnych, workerów i analityki. Pomiar: około 0,1 s na 2 mln produktów z ocenami. |
| D2 | Bez wykresu 30 dni i bez liczby nowych opinii w tygodniu: lewa część pasa (ocena i rozkład) zajmuje całą szerokość karty. |
| D3 | Bez wyszukiwarki. |
| D4 | Miniatura produktu w pozycji listy (`productImage`) z istniejącego wsadowego odczytu katalogu: `GetProductNames` staje się `GetProductLabels` (nazwa i miniatura), `VariantSource::ofProducts` czyta też pierwsze zdjęcie produktu, jedno zapytanie na stronę (bez N+1). |
| D5 | Awatar z inicjałów podpisu, bez e-maila. |
| D6 | Bez zaznaczania i akcji zbiorczych. |
| D7 | Akcje „Opublikuj” i „Odrzuć” w przyciskach wzorca, bez podglądu i usuwania. |

Odstępstwa zaakceptowane: brak sortowania w nagłówkach, paginacja kursorowa, 10/25/50 wierszy, eksport tylko CSV,
ilustracja z ikon Lucide, brak tytułu opinii, brak wykresu i wyszukiwarki (D2, D3).

Koordynacja z planem produktów: karta „Oceny” planu produktów, jeśli zostanie zatwierdzona, czyta ten sam endpoint
podsumowania; filtr `productId` i rozkład ocen jednego produktu zostają w planie produktów.

## 4. Implementacja

Jedna gałąź `epic/admin-reviews-paces` od `develop`, jeden PR do `develop` (squash, merguje właściciel).

- **API**: `ProductRatings::total()` (jedno `SUM` po agregatach produktów), `GetReviewSummary`, endpoint
  podsumowania (role `admin`, `marketing`), `productImage` w `BackofficeReview`; `make -C apps/api openapi`,
  `make api-client`.
- **Panel**: `ReviewsView` w jednej karcie: pas podsumowania (własne stany ładowania i błędu, które nie blokują
  listy), pasek z menu statusu „View All ▾” i „Eksportuj ▾” w stylu wzorca, tabela na wspólnych klockach list,
  komórki według §1 z wartościami z computed styles wzorca.
- **Testy**: test funkcjonalny podsumowania (suma kilku produktów, puste dane, uprawnienia) i miniatury, test widoku
  (podsumowanie, błąd podsumowania nie blokuje moderacji, menu statusu).
- **Weryfikacja**: zrzuty porównawcze 1280/768/375 i stany, klawiatura menu i akcji, `make check`, testy API i panelu,
  `/code-review medium` przez niezależnego subagenta.

## 5. Zrzuty

`~/Development/claude/reviews-ui-agent/shots/before/` (poza repo): `page-<szerokość>-sbs-before.png` i
`<stan>-<szerokość>-sbs-before.png`, po lewej Paces, po prawej nasz ekran (lokalne dane profilu `small`); wartości
computed styles wzorca w `paces-computed-1280.json`.

Różnice widoczne na zrzutach „przed” (poza pasem podsumowania i decyzjami D1–D7):

- Pasek: u nas `ListSelect` „Status: …”, „Wyczyść filtry”, „Na stronie: 25” i „Eksportuj CSV” w jednym rzędzie od
  lewej; wzorzec: szukaj po lewej, po prawej liczba wierszy, „Export ▾”, „View All ▾” (menu przyklejone do prawej
  krawędzi przycisku, pozycje bez znacznika wyboru). „Wyczyść filtry” znika: menu statusu ma pozycję „Wszystkie”.
- Gwiazdki u nas ciemnożółte, we wzorcu pomarańczowe `warning`; pusta gwiazdka we wzorcu konturowa w tym samym
  kolorze.
- Komórka akcji: u nas okrągła ikona bez ramki, we wzorcu kwadrat z ramką 1 px i zaokrągleniem.
- Data: u nas „13.12.2026, 00:00:00” w jednej linii; wzorzec: dzień i szara godzina bez sekund.
- 375 px: wzorzec zostawia wszystkie kolumny i przewija tabelę poziomo w jej regionie, pasek zawija się w dwa rzędy;
  u nas kolumny Autor i Data chowają się do komórki produktu. Po zmianie jak we wzorcu (przewijanie regionu tabeli,
  strona bez przewijania poziomego).
- Powłoka (sidenav, topbar, okruszki) różni się, ale należy do przeglądu całego panelu.
