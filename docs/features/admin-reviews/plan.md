# Plan: ekran „Opinie” w panelu według Paces

Szkic do decyzji właściciela, bez implementacji. Polecenie właściciela: „opinie produktów trzeba zrobić jak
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
| Średnia, „na podstawie N”, opis, badge „+N w tym tygodniu” | to samo po polsku | **D1** nowy endpoint |
| Rozkład 5★…1★ z paskami i liczbami | to samo | **D1** |
| Wykres 30 dni | wykres warstwowy SVG (jak `SalesChart`, bez zależności) | **D2** |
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

## 3. Decyzje do zatwierdzenia (rekomendacja pierwsza)

| # | Decyzja | Rekomendacja | Alternatywa |
|---|---|---|---|
| D1 | Pas podsumowania | Nowy `GET /api/v1/admin/reviews/summary` (moduł Review, `admin` i `marketing`): średnia i liczba opublikowanych z sumy `review_product_rating`, rozkład 1–5 z procentem, liczba opinii wystawionych w 7 dni | bez pasa podsumowania |
| D2 | Wykres 30 dni | W tej samej odpowiedzi `days`: 30 dni (Europe/Warsaw) z liczbą opinii wystawionych danego dnia (wszystkie statusy); wykres SVG na wzór `SalesChart` | bez wykresu (prawa kolumna pusta) |
| D3 | Szukaj opinii | Bez wyszukiwarki: nowa funkcja, a szukanie w treści przy skali wymaga indeksu pełnotekstowego; po lewej paska stoi menu statusu | szukanie po nazwie produktu albo podpisie autora (nowy filtr API i indeks) |
| D4 | Zdjęcie produktu | `productImage` w pozycji listy: podpisana miniatura głównego zdjęcia z Catalog (rozszerzenie zapytania `GetProductNames`) | bez zdjęcia |
| D5 | E-mail autora | Bez e-maila (dane osobowe zbędne do moderacji); awatar z inicjałów podpisu | e-mail z konta klienta (nowe dane osobowe w panelu) |
| D6 | Zaznaczanie i akcje zbiorcze | Bez (zasada panelu: „zaznaczania nie ma”); kolumna checkboxów pominięta | zbiorcze „Opublikuj”/„Odrzuć” (nowa funkcja i endpoint) |
| D7 | Akcje wiersza | „Opublikuj”, „Odrzuć” jak dziś, wyglądem przycisków wzorca; bez podglądu i usuwania | dodatkowo „oko”: produkt w sklepie na zakładce `#opinie` (ścieżka produktu w odpowiedzi) |

Odstępstwa do akceptacji razem z planem: brak sortowania w nagłówkach, paginacja kursorowa zamiast numerów stron,
liczba wierszy 10/25/50 zamiast 5/10/15/20, eksport tylko CSV, ilustracja z ikon Lucide, brak tytułu opinii.

D1 i D2 to jedno nowe zapytanie; zbieżne z kartą „Oceny” planu produktów (średnia sklepu, opinie z 7 dni): ten sam
endpoint może ją zasilić. D1, D2 i D4 zmieniają kontrakt API, więc wymagają zgody (`CLAUDE.md`, „Autonomia”).

## 4. Implementacja po zatwierdzeniu

Jedna gałąź `epic/admin-reviews-paces` od `develop`, jeden PR do `develop` (squash).

- **API** (D1, D2, D4): zapytanie `GetReviewSummary` w Review Application, adapter DBAL (suma `stars_1..5`
  z `review_product_rating`; `COUNT` z `submitted_at >= now - 7 dni` i grupowanie po dniu w Europe/Warsaw na indeksie
  `(status, submitted_at DESC, id DESC)`), odpowiedź `BackofficeReviewSummary`; procenty i średnią liczy API. Pomiar
  zapytań na danych profilu `medium` (skill `perf`) przed oddaniem; gdy suma po agregatach jest za wolna, decyzja
  o cache wraca do właściciela. `productImage` przez rozszerzenie `GetProductNames` o klucz głównego zdjęcia
  i `SizedImage::view(…, ImageSize::Thumbnail, …)`. `make -C apps/api openapi`, `make api-client`.
- **Panel**: `ReviewsView` w jednej karcie: `ReviewSummary` (pas podsumowania, stany ładowania i błędu własnego
  zapytania, które nie blokują listy), `ReviewsChart` (SVG), pasek z menu statusu i eksportem w stylu wzorca, tabela
  na wspólnych klockach list (`DataTable`, `RowActions`, `ListPager`; wygląd klocków list ustalają sesje produktów
  i kategorii, ten ekran ich używa), komórki według §1 z wartościami z computed styles wzorca
  (`paces-computed-1280.json` w katalogu zrzutów).
- **Testy**: zapytanie podsumowania (rozkład, procenty, puste dane, 7 dni na granicy, dni w Europe/Warsaw przy zmianie
  czasu), test funkcjonalny uprawnień endpointu, test widoku: podsumowanie, błąd podsumowania nie blokuje moderacji.
- **Weryfikacja**: zrzuty porównawcze 1280/768/375 i stany (najechanie wiersza, akcji, produktu, otwarte menu statusu
  i eksportu, podpowiedź wykresu), klawiatura menu i akcji, `make check`, testy API i panelu, przegląd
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
