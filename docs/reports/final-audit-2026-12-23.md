# Końcowy audyt funkcjonalny i techniczny (2026-12-23)

Rewizja: `develop` `a38d3dd67` (czysty klon i ścieżki lokalne), poprawki z tego audytu na gałęzi
`fix/final-audit-2026-12-23`. Demo publiczne `https://store.worf.pl` działa na starszym wydaniu `19d36a196` (`main`,
promocja 2026-12-22): `develop` wyprzedza je o 5 commitów i nie był promowany, więc poprawki z tego audytu na demo
jeszcze nie ma.

Wymagania: kryteria z rozdziału 11 raportu
[functional-audit-recruitment-2026-12-10](functional-audit-recruitment-2026-12-10.md), zakres z `docs/vision.md`,
specyfikacje `docs/features/*/spec.md` i lista jakości z `CLAUDE.md`. PERF (`docs/vision.md`, wymagania
niefunkcjonalne; #781) jest w toku w osobnej sesji i ten audyt go nie mierzy.

## Werdykt

Funkcjonalnie projekt jest gotowy do pokazania: pięć ścieżek przechodzi na czystym stosie zgodnie z dokumentacją, a
trzy widoczne błędy znalezione w audycie są naprawione na gałęzi audytu. Formalnie otwarte zostają: wydajność (PERF),
kandydat do `main` z zielonym pełnym CI i decyzje właściciela o zgłoszeniach z etykietą `bug`.

## Kryteria (rozdział 11)

| # | Kryterium | Stan | Dowód |
|---|---|---|---|
| 1 | 13 funkcji z rozdziału 7 dostarczonych w przyjętym zakresie | spełnione | wszystkie 13 przeszło ręcznie na czystym stosie (ścieżki niżej); specyfikacje `post-sale`, `legal-content`, `checkout-delivery`, `reviews`, `sales-reports`, `search`, `content`, `product-page`, `wishlist`, `promotions`, `stock-transfers`, `delivery`; #779 i #1349 zamknięte |
| 2 | Każdy ekran sklepu i panelu w docelowym wyglądzie, odstępstwa zapisane | spełnione dla ekranów przejrzanych w audycie | sklep: strona główna, listing, wyszukiwarka, karta produktu, ulubione, koszyk, kasa, konto, status zamówienia gościa, zgłoszenie zwrotu, strony informacyjne, `/o-demo`; panel: pulpit, zamówienia, zwroty, magazyn, przesunięcia, opinie, raport sprzedaży, treści. Strona „o nas” to `/o-demo` (`docs/features/store-design/spec.md`). Błędy sklepu widoczne dla rekrutera naprawione (Z1–Z3), drobne niżej |
| 3 | Pięć ścieżek bez przerw na danych demo, każda z testem na najniższym wiarygodnym poziomie | spełnione | ścieżki niżej; testy: Playwright `checkout-guest`, `checkout-customer`, `checkout-pickup-point`, `search`, `listing-filters`, `wishlist`, `promotions`, `invoicing`, `post-sale-store`, `order-management`, `stock-receipt`, `legal-content`, `home`; przesunięcia, moderacja, raport i treści panelu mają testy funkcjonalne API (`StockTransfersEndpointTest`, `ReviewEndpointTest`, `SalesReportEndpointTest`) i widoków panelu (`StockTransfer*View`, `ReviewsView`, `ReportsSalesView`, `Content*FormView`), bez testu Playwright. Testy funkcjonalne API `Ordering|Review|StockTransfers` w czystym klonie: 933 testy, zielone |
| 4a | #779 i #1349 zamknięte | spełnione | oba zamknięte 2026-12-12 |
| 4b | Brak otwartego potwierdzonego błędu gwarancji | niespełnione formalnie | otwarte z etykietą `bug`: #1567 (64 zamówienia generatora na worf.pl z dostawą niezgodną z metodą i statusem) i #1566 (35 wiadomości KSeF w `failed` na worf.pl). Według opisu zgłoszeń oba dotyczą danych generatora na serwerze, nie ścieżek użytkownika (audyt nie sprawdzał serwera); czekają na decyzję właściciela z BACKLOG-ZERO (#1616) |
| 4c | `quick` i pełne CI zielone bez ponowień przez kolejne przebiegi kandydata do `main` | nie do sprawdzenia | pełne CI na `develop` `a38d3dd67` zielone (run 51286388996); kandydata `promote/*` z tą rewizją nie ma. Otwartych zgłoszeń `flaky`: 6 (#1578, #1573, #1542, #1530, #1516, #1510) |
| 4d | Lista jakości w nowych ekranach | spełnione z uwagami | klawiatura i widoczny fokus (link „Przejdź do treści”, obrys 2 px), 375 px bez poziomego przewijania (strona główna, listing, wyszukiwarka, `/kontakt`, koszyk, konto), polskie komunikaty walidacji w panelu („Podaj liczbę sztuk”), stany pustej listy; uwagi Z5–Z8 |
| 5 | Generator wypełnia dane każdej nowej funkcji | spełnione według kodu | kroki `demo-data:*` obejmują opinie, promocje, adresy, faktury i korekty, zwroty (`ReturnRequestSpec`), ulubione (`WishlistLoader`), przesunięcia (krok stanów), role pracowników (`docs/features/demo-data/spec.md`); generatora nie uruchamiano (operacja na serwerze poza zakresem). Lokalny `make seed` nie tworzy opinii, więc kolejka moderacji lokalnie jest pusta |
| 6 | Każda funkcja ma `spec.md` zgodny z kodem, plany usunięte | spełnione z wyjątkami w toku | 78 katalogów w `docs/features/`, wszystkie poza `admin-list-counters` (tylko `research.md`, research bez funkcji) mają `spec.md`. Zostają trzy plany prac otwartych: `csv-transfer/plan.md` (etap 6b czeka na odtworzenie danych), `performance-program/plan.md` i `overload-protection/plan.md` (PR 4 to pomiar PERF). Zgodności każdej specyfikacji z kodem audyt nie sprawdzał zdanie po zdaniu |
| 7 | Zamknięcie backlogu | w toku u właściciela | 21 otwartych zgłoszeń: 6 `flaky`, 8 `bug` (#1567, #1566, #1489, #1488, #980, #979, #954 i #1490, którego treść poprawił #1493: polityka prywatności w kodzie i na `store.worf.pl` podaje BelgiumVM), epik PERF #781, brak pamięci `demo-data:verify` na serwerze (#1607), dług techniczny (#1023, #749), kroki i runbook właściciela (#566, #565), #290 (Lighthouse). Rekomendacje zamknięć są w opisie BACKLOG-ZERO (#1616) |
| — | Demo działa publicznie na nowym serwerze | spełnione | `store.worf.pl` (BelgiumVM): strona główna, kategorie, wyszukiwarka (także literówka „plecka”), strony informacyjne, `/o-demo`, `/ulubione`, `/cart`, `sitemap.xml`, `robots.txt` dają 200; nieznana ścieżka i `/o-nas` dają 404; brak 5xx; nagłówki `noindex`, `X-Frame-Options: DENY`, `nosniff`; brak błędów konsoli na stronie głównej |

Kryteria mówią „na `develop` i na `main`”: `main` (`19d36a196`) nie ma 5 ostatnich commitów `develop` (dokumentacja,
serwer MCP ASH, BACKLOG-ZERO, autofix) ani poprawek tego audytu.

## Czysty start według README

Klon `develop` do katalogu tymczasowego poza worktree, własny `COMPOSE_PROJECT_NAME` i porty, wyłącznie
`README.md` i `docs/development.md`. Host: 16 CPU, ok. 94 GB pamięci dla Dockera, obciążenie 6–7 od 74 kontenerów
innych sesji, więc czasy są porównawcze.

| Krok | Czas | Wynik |
|---|---|---|
| `git clone --branch develop` | 15 s | `a38d3dd6` |
| `cp .env.example .env`, własna nazwa projektu i porty (`docs/development.md`, „Kilka stosów”) | ręcznie | zgodnie z dokumentacją |
| `make up` | 47 s | 22 kontenery `healthy`, `.env.local` wygenerowany; cache BuildKit innych stosów był ciepły, więc czasu zimnego budowania audyt nie zmierzył |
| `make seed` | 21 s | 44 kategorie, 191 produktów w indeksie, banery, sekcje, strony, 1012 cen i stanów, 8 promocji, 6 kodów, 5 metod dostawy, 2135 punktów odbioru, 7 ról, mapa strony |
| logowanie do sklepu kontem demo `jan.kowalski@example.com` | — | działa |
| logowanie do panelu `admin` z TOTP z `docs/development.md` | — | działa |
| testy funkcjonalne API (próbka) | 40 s | 933 testy zielone |
| testy sklepu (`make -C apps/store test`) | 10 s | 2681 testów zielonych (z poprawkami Z1–Z3) |

Niezgodności z dokumentacją: brak. Drobne uwagi: częściowe uruchomienie E2E dla człowieka nie jest opisane (jest tylko
`make e2e`), `make seed` wypisuje ok. 8100 linii logów JSON i 3 ostrzeżenia Doctrine o kierunku sortowania i
`nullable`, wolumen cache Composera jest wspólny dla stosów (ostrzeżenie Compose o innym projekcie, zamierzone).

## Ścieżki na lokalnym stosie

1. **Zakup:** wyszukiwanie „buty”, faseta marki (6 wyników), karta produktu, ulubione (licznik 1), koszyk; promocja
   −20% z informacją Omnibus na listingu „namiot”; darmowa dostawa od 250 zł; kasa gościa z punktem odbioru (Kraków,
   20 punktów), dane do faktury, symulator płatności, potwierdzenie R-100001 na 908,20 zł; e-maile potwierdzenia i
   płatności w Mailpit; w panelu wysyłka i doręczenie, faktura FV/1/12/2026 z PDF w e-mailu. Logowanie klienta i
   historia zamówień działają.
2. **Po zakupie:** link statusu z e-maila gościa, zgłoszenie zwrotu jednej pary butów (R-100001/1 „Zgłoszone”),
   akceptacja w panelu (notatka wymagana), korekta KOR/1/12/2026 utworzona automatycznie z PDF w e-mailu, przyjęcie na
   stan GLOWNY (23 → 24), zwrot płatności oznaczony, zamówienie „Częściowo zwrócone”, e-maile do klienta.
3. **Operator:** zamówienia obsłużone w ścieżkach 1–2; przesunięcie MM-000001 GLOWNY → KRAKOW (2 szt.) z walidacją
   ilości, wydanie i przyjęcie (GLOWNY 22, KRAKOW 2, rezerwacje 0); moderacja opinii: kolejka pusta, bo seed nie tworzy
   opinii (pokrycie testami w kryterium 3).
4. **Raport sprzedaży:** ostatnie 30 dni 908,20 zł brutto i 738,37 zł netto, eksport CSV „Gotowy” (30 wierszy),
   podpisany adres Garage zwraca plik z polskim nagłówkiem.
5. **Treści:** zmiana wstępu strony Kontakt na tekst z polskimi znakami, zapis w panelu, tekst widoczny w HTML sklepu.

## Znaleziska

Priorytety: **blokuje** (błąd widoczny dla rekrutera, start niezgodny z dokumentacją, naruszenie gwarancji), **do
poprawy**, **kosmetyka**. Każde znalezisko jest potwierdzone na ekranie działającej aplikacji i w kodzie `origin/develop` (miejsce w
nawiasie), chyba że wiersz mówi inaczej.

| # | Znalezisko | Priorytet | Stan | Zgłoszenie |
|---|---|---|---|---|
| Z1 | Liczby produktów bez separatora tysięcy na demo: „1310992 produkty”, „Wyniki 1–24 z 2026407”, liczniki faset „337031” | blokuje (widoczne na pierwszym ekranie katalogu) | naprawione: wspólny `formatCount` (`pl-PL`) w nagłówku, wynikach i fasetach, testy w `product-count.test.ts` i `CatalogListing.test.tsx` | brak |
| Z2 | Menu konta przy 1024–1200 px: ikona pozycji „Dane konta i usunięcie konta” ściśnięta do zera, tekst wychodzi poza kartę | blokuje (widoczne po zalogowaniu na laptopie) | naprawione: ikony bez kurczenia, zawijanie etykiet od `lg`; sprawdzone przy 1100 i 375 px | brak |
| Z3 | Gość na każdej karcie produktu dostaje w konsoli błąd 401 z `/api/reviews/<id>` (odczyt własnej opinii bez sesji; `reviews-bff.ts`, `withSession`) | blokuje (widoczne w devtools na każdej karcie produktu) | naprawione: BFF bez ciasteczka sesji odpowiada 204 bez wywołania API, klient traktuje 204 jak gościa; testy trasy i klienta, specyfikacja `reviews`; konsola gościa na karcie produktu bez błędów, sekcja opinii z zaproszeniem do logowania | brak |
| Z4 | Listing: 503 z API i 500 w sklepie dla głębokich stron przy kilku równoległych wejściach | do poprawy | według zgłoszenia; audyt nie odtwarzał (wymaga obciążenia), zakres PERF | #954 |
| Z5 | Kolor „pomarańczowy” zawija się w środku słowa w szybkim wyborze wariantu na wąskim kafelku listingu (`TileOffer.tsx`, `break-words` w etykiecie) | kosmetyka | otwarte | brak |
| Z6 | Nazwy produktów w koszyku łamią się w środku słowa w wąskiej kolumnie przy ok. 1024 px (`CartPage.tsx`, `wrap-anywhere` w nazwie) | kosmetyka | otwarte | brak |
| Z7 | Tytuł logowania panelu w Keycloaku „Zaloguj się do Panel sklepu” (forma gramatyczna; `displayName` realmu `backoffice` w domyślnym komunikacie Keycloaka, bez nadpisania) | kosmetyka | otwarte | brak |
| Z8 | Korzeń okruszków różni się: „Strona główna” w koszyku, kasie i koncie, „Wszystkie produkty” w katalogu (`ScreenLayout.tsx` wobec `catalog/breadcrumb.ts`) | kosmetyka | otwarte | brak |
| Z9 | `make seed`: ok. 8100 linii logów debug i 3 ostrzeżenia Doctrine (`ASC` w `ProductRecord::variants` i `PromotionRecord::variants`, `nullable` w `PromotionVariantRecord::$promotion`) | kosmetyka | otwarte | brak |
| Z10 | Lokalna pula zdjęć: zdjęcia piłek przy kategorii „Buty piłkarskie” | kosmetyka | otwarte | brak |
| Z11 | Brak opisu częściowego uruchomienia E2E dla człowieka w `docs/development.md` | kosmetyka | otwarte | brak |

Czego audyt nie sprawdził: pomiarów wydajności (PERF, osobna sesja), zimnego budowania obrazów, pełnego E2E w czystym
klonie (pełne CI na tej rewizji jest zielone), działania generatora na profilu serwera, zgodności każdej specyfikacji z
kodem zdanie po zdaniu, zamówienia na demo publicznym (tylko odczyt).
