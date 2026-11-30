# Scenariusze na działającym stosie przed PR: import stanów z CSV (SKU, ilość)

Nie widziałem kodu komendy. W tym worktree jej nie ma, więc zakładam, że istnieje, tak jak prosisz. Poniżej nazywam ją
roboczo `inventory:stock:import <plik>`. Scenariusze oparłem na regułach Inventory z `docs/features/inventory/spec.md`:
przyjęcie to delta z kluczem idempotencji, korekta to wartość bezwzględna, niezmiennik `0 ≤ reserved ≤ physical ≤ 1 000 000`,
zdarzenie `StockLevelChanged` idzie przez outbox. Oparłem je też na `Sku` z Catalog (trim, wielkie litery ASCII,
format `A-Z0-9-_./`, do 40 znaków) i na zasadach konsoli z `apps/api/CLAUDE.md`.

## Decyzje do rozstrzygnięcia przed testami

Od nich zależy, jaki wynik w scenariuszach jest poprawny. Jeśli specyfikacja ich nie rozstrzyga, trzeba je w niej
zapisać (`docs/features/inventory/spec.md`):

1. **„Ilość” to stan bezwzględny czy dostawa?** Bezwzględny oznacza korektę: powtórka nic nie zmienia, ale import może
   wypaść poniżej stanu zarezerwowanego. Dostawa oznacza przyjęcie: powtórka podwoi stan, chyba że każdy wiersz ma
   stały klucz przyjęcia, np. skrót pliku i numer wiersza. Moim zdaniem to najważniejsza decyzja.
2. **Wszystko albo nic czy wiersz po wierszu?** Gdy wiersz jest zły: wycofanie całego pliku, czy pominięcie wiersza
   i raport? Przy opcji „wiersz po wierszu” powtórka po poprawieniu pliku nie może zdublować wierszy, które już przeszły.
3. **Ten sam SKU dwa razy w pliku:** błąd, suma czy ostatnia wartość?
4. **Nieznany SKU:** błąd całego importu czy pominięcie z ostrzeżeniem? Do tego SKU wariantu szkicu i wariantu bez SKU.
5. **Format pliku:** separator (`,` czy `;` z polskiego Excela), wymagany nagłówek i jego nazwy, kodowanie (UTF-8 z BOM,
   Windows-1250), maksymalny rozmiar i liczba wierszy.
6. **Źródło w historii:** `staff`, `system` czy nowe `import`, z jakim aktorem, powodem korekty i notatką lub referencją
   (np. nazwą pliku). Nowa wartość w enumie trafia też do OpenAPI panelu i do widoku historii.
7. **Jak plik trafia na serwer:** kontener `api` widzi tylko `apps/api`, a w klastrze nie ma takiej drogi. Lokalne
   użycie może wystarczyć na etapie demo, ale trzeba to zapisać.
8. **Komunikaty dla operatora po polsku:** podsumowanie, błędy wierszy z numerem linii. Do tego kody wyjścia opisane
   w dokumentacji komendy.

## 0. Przygotowanie

- Najpierw `docker ps`: inne sesje pracują na tym hoście. Używaj tylko własnego stosu (`COMPOSE_PROJECT_NAME` z `.env`
  tego worktree). Pliki testowe połóż w `apps/api/var/import-test/`, bo ten katalog widzi kontener i ignoruje go git.
- Uruchom `make up` i `make seed`. Wybierz 3–4 warianty z SKU: zwykły produkt, produkt z wariantami, wariant bez
  rekordu stanu i wariant z aktywną rezerwacją (złóż zamówienie w sklepie i go nie opłacaj).
- Zapisz stan wyjściowy każdego wariantu: `physical`, `reserved`, `available`, `level`, `version`
  (`GET /api/v1/admin/stock?productId=…`) oraz ostatni wpis historii (`GET /api/v1/admin/variants/{id}/stock-history`).
- Komendę uruchamiaj przez `make -C apps/api shell` albo `docker compose exec api bin/console …`. Za każdym razem
  sprawdzaj kod wyjścia (`echo $?`), nie tylko tekst na wyjściu.

## 1. Ścieżka podstawowa

1. Plik z 3 poprawnymi wierszami. Kod wyjścia 0, a podsumowanie podaje liczbę zmienionych, niezmienionych i odrzuconych
   wierszy.
2. Stan w panelu i w API zgadza się z plikiem (albo z sumą, jeśli to dostawa). `version` wzrosła o 1 na zmienionym
   wariancie. Wariant bez rekordu ma teraz rekord.
3. Historia: dokładnie jeden wpis na wiersz, z właściwym typem (`receipt` albo `correction`), deltą, stanem po zmianie,
   źródłem, aktorem i referencją lub notatką. Panel wyświetla ten wpis poprawnie, także przy nowym źródle.
4. Sklep: wariant zmieniony z 0 na >0 i z >0 na 0 pokazuje nowy poziom (Dostępny, Ostatnie sztuki, Niedostępny) na
   stronie produktu i na liście po obsłużeniu zdarzenia przez worker (outbox, purge w Varnishu, rewalidacja). Sprawdź
   też w trybie `STORE_MODE=production`, bo tam działa cache ISR.
5. Panel, lista stanów z filtrem `level=out_of_stock` i `low_stock`: wariant przechodzi do właściwego filtra.
6. Wiersz, w którym ilość równa się bieżącemu stanowi (przy korekcie): brak wpisu historii, brak zmiany wersji,
   zliczony jako „bez zmian”.

## 2. Ponowne uruchomienie

1. **Ten sam plik drugi raz zaraz po pierwszym.** Korekta: stany, wersje i historia bez zmian. Dostawa: stan nie rośnie
   drugi raz (klucz przyjęcia), kod wyjścia i podsumowanie jasno mówią „już zaimportowane”.
2. **Ten sam plik po zmianie stanu w międzyczasie** (zamówienie albo korekta z panelu). Wynik zgodny z decyzją 1: korekta
   nadpisuje stan, dostawa nie dubluje się.
3. **Plik z tymi samymi SKU, ale inną ilością** (poprawiony plik od hurtowni). Przy dostawie z kluczem z pliku
   i wiersza: czy to nowa dostawa, czy błąd `ReceiptKeyReused`? Wynik ma być zamierzony i opisany.
4. **Przerwanie w połowie** (Ctrl+C albo `docker compose restart api` w trakcie dużego pliku), potem powtórka. Bez
   zdublowanych wierszy i bez wierszy pominiętych na stałe. Stan w bazie zgodny z decyzją 2.
5. **Błąd w wierszu 3 z 5, poprawka, powtórka.** Wiersze 1–2 nie liczą się podwójnie, a 3–5 wchodzą.

## 3. Zły plik i złe wejście komendy

Każdy przypadek: kod wyjścia różny od 0 (albo zgodny z dokumentacją), czytelny komunikat po polsku z numerem linii,
brak zmian w bazie (albo tylko w wierszach poprawnych, zależnie od decyzji 2), brak 500 i brak stack trace'a jako
jedynego komunikatu. Wyjątek jest przekazany dalej, a nie połknięty (zasada konsoli w `apps/api/CLAUDE.md`), więc
widać go w logu i w Sentry.

- Brak argumentu, plik nie istnieje, ścieżka do katalogu, plik bez prawa odczytu, plik poza `apps/api` (kontener go nie
  widzi).
- Plik pusty, sam nagłówek, brak nagłówka, nagłówek w innej kolejności lub innej wielkości liter, dodatkowa kolumna,
  brak kolumny „ilość”.
- Separator `;` zamiast `,` (eksport z polskiego Excela), wartości w cudzysłowach, przecinek w cudzysłowie, CRLF, brak
  końca wiersza na końcu pliku, puste linie w środku i na końcu, wiersz z samymi białymi znakami.
- Kodowanie: UTF-8 z BOM (BOM nie może się skleić z nazwą pierwszej kolumny ani z pierwszym SKU), Windows-1250, plik
  binarny lub zip przemianowany na `.csv`.
- Bardzo długa linia (np. 1 MB w jednym polu): brak wyczerpania pamięci.

## 4. SKU

- Nieznany SKU: zachowanie zgodne z decyzją 4, a w raporcie numer linii i SKU.
- **Normalizacja jak w `Sku::optional`:** ` abc-1 ` (spacje, małe litery) musi znaleźć wariant `ABC-1`. Sprawdź, czy
  komenda normalizuje SKU tak jak Catalog przy zapisie, a nie własnym `trim()` albo `strtolower`. Do tego NBSP, U+200B
  i U+FEFF na brzegach oraz SKU z samych białych znaków.
- Znaki sterujące (NUL, U+2028) i polskie litery w SKU (`ŻÓŁW-1`): odrzucone z komunikatem, bez wyjątku z bazy.
- SKU dłuższy niż 40 znaków, SKU zaczynający się od `-` albo `.`, SKU z `/`.
- Ten sam SKU dwa razy w pliku, także w różnej pisowni (`abc-1` i `ABC-1`): zachowanie zgodne z decyzją 3, bez
  zakleszczenia i bez dwóch wpisów, gdy miał być jeden.
- SKU wariantu produktu-szkicu, wariantu usuniętego oraz SKU, który niedawno przeszedł z jednego wariantu na inny.
- Produkt z wariantami: SKU jednego wariantu zmienia tylko ten wariant, a nie wariant domyślny ani sąsiedni.

## 5. Ilość

- `0`, `-1`, `+5`, `10,5`, `10.0`, `1 000`, `1e3`, `abc`, puste pole, liczba większa niż `PHP_INT_MAX`: odrzucenie
  z komunikatem, a nie rzutowanie (`(int)"10,5"` daje 10, `(int)"abc"` daje 0, co przy korekcie zeruje stan!).
- Granice domeny: korekta `1 000 000` przechodzi, `1 000 001` daje 422 lub odrzucenie. Przyjęcie `100 000` przechodzi,
  `100 001` nie. Przyjęcie, po którym stan przekroczyłby 1 000 000: `PhysicalStockLimitExceeded`.
- **Poniżej stanu zarezerwowanego:** wariant z aktywną rezerwacją, w pliku ilość mniejsza niż `reserved`. Oczekiwany
  wynik to `CorrectionBelowReserved`, komunikat z liczbą zarezerwowanych sztuk i reszta pliku zgodnie z decyzją 2.
  Stan i rezerwacja zostają bez zmian, a zamówienie da się dalej opłacić.

## 6. Współbieżność (zwykłe użycie, nie przypadek brzegowy)

- Import w trakcie składania zamówienia na ten sam wariant: brak sprzedaży ponad stan i brak naruszenia `CHECK`.
  Złożenie albo czeka, albo dostaje niedobór, ale nigdy 500.
- Dwa importy tego samego pliku równolegle, w dwóch terminalach: wynik taki jak przy jednym (zwłaszcza przy dostawie).
- Import w trakcie korekty z panelu na tym samym wariancie: panel dostaje 409 (`StockModifiedConcurrently`) i po
  odświeżeniu pokazuje stan po imporcie. Import nie nadpisuje po cichu korekty, która przyszła po nim, chyba że tak
  postanowiono.
- Długość blokad: duży plik w jednej transakcji trzyma blokady wierszy `inventory_stock_item` i blokuje checkout tych
  wariantów do końca importu. Sprawdź, że import pracuje partiami w osobnych transakcjach i blokuje w kolejności
  rosnącego `variant_id`. W trakcie importu złóż zamówienie na wariant z końca pliku i zobacz, czy czeka.

## 7. Duży plik (funkcjonalnie, bez wniosków o wydajności)

- 10 000 i 100 000 wierszy na danych `medium`, z `--no-debug`: kończy się, pamięć nie rośnie liniowo, a worker
  nadąża z outboxem (kolejka wraca do zera, sklep pokazuje nowe poziomy). Jeśli zapisujesz czasy, sprawdź najpierw
  obciążenie hosta i oznacz przebieg jako porównawczy (zasada z głównego `CLAUDE.md`).

## 8. Awarie usług (tylko na własnym stosie)

- Postgres niedostępny przy starcie i w trakcie importu: kod wyjścia różny od 0, brak częściowego zapisu poza
  zatwierdzonymi partiami, a powtórka po przywróceniu bazy działa zgodnie z punktem 2.
- RabbitMQ lub worker zatrzymany: import przechodzi (zdarzenia czekają w outboxie), a po starcie workera sklep się
  odświeża.
- `APP_ENV=prod` w kontenerze: komenda działa i nie wymaga narzędzi tylko z dev.

## 9. Przed otwarciem PR

- `make check` i `make -C apps/api test` przechodzą. Pokaż wynik. Test ścieżki błędu przez `ApplicationTester`
  (`setAutoExit(false)`), z kodem wyjścia.
- Każdy błąd znaleziony powyżej zamień najpierw w test, który nie przechodzi (TDD dla poprawek), potem napraw.
- Dokumentacja w tym samym PR: sekcja importu w `docs/features/inventory/spec.md` (z decyzjami 1–8) i wpis
  w `apps/api/CLAUDE.md` w „Narzędzia uruchamiane świadomie”, jeśli komenda jest ręczna.
- Jeśli zmienił się enum źródła albo DTO historii: `make -C apps/api openapi` i `make api-client` w tym samym commicie.
  Do tego sprawdzenie panelu (widok historii) oraz `git grep` wołających spoza klientów (`e2e/`, `load/`).
