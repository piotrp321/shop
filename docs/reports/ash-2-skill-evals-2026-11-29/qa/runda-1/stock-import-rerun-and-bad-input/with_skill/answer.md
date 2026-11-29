# Import stanów z CSV: scenariusze na stosie przed PR

**Poziom weryfikacji:** pełny, z niezależnym `verifier` (model `opus`). Komenda to masowa operacja na stanach
magazynowych i narzędzie operacyjne. Zielone testy pokazują tylko przypadki, które przewidziałeś.

Nie widziałem kodu komendy (na tej gałęzi jej nie ma, `main...HEAD` nie dotyka `apps/api/src/Inventory`). Listę
oparłem na tym, co już jest w module: `StockItem` (`MAX_PHYSICAL = 1 000 000`, `MAX_RECEIPT = 100 000`, niezmiennik
`0 ≤ reserved ≤ physical`), `ReceiveStockHandler` (klucz przyjęcia, `ReceiptKeyReused`), `CorrectStockHandler`
(`CorrectionBelowReserved`, `StockModifiedConcurrently`), `Sku` (normalizacja: trim, wielkie litery ASCII, opcjonalne
SKU) oraz zdarzenie `StockLevelChanged` w outboxie (reindeks ES, inwalidacja sklepu). Gdzie komenda robi to inaczej,
popraw oczekiwany wynik, ale zostaw sam scenariusz.

## Otwarte decyzje (ustal przed weryfikacją, bo od nich zależą oczekiwane wyniki)

1. **Co znaczy „ilość”?** Stan bezwzględny (korekta do policzonej wartości) albo dostawa (przyjęcie, które dodaje).
   Od tego zależy, czy ponowne uruchomienie jest bezpieczne samo z siebie (stan bezwzględny), czy potrzebny jest klucz
   przyjęcia z pliku albo wiersza (dostawa: bez klucza drugi przebieg podwaja towar).
2. **Atomowość:** cały plik albo nic, czy każdy wiersz osobno z raportem błędów? Kod wyjścia przy częściowym
   powodzeniu.
3. **Ilość poniżej zarezerwowanej** (tylko przy stanie bezwzględnym): odrzucić wiersz (jak `CorrectionBelowReserved`)
   czy przyciąć? Przycięcie bez komunikatu to „wynik błędny, ale sukces”.
4. **Nieznane SKU i wariant bez SKU:** błąd wiersza, ostrzeżenie czy pominięcie? Czy import zakłada stan dla wariantu,
   który go jeszcze nie ma (`lockOrCreate`)?
5. **Pochodzenie ruchu w historii:** `StockChangeSource` zna `staff`, `seed`, `system`. Pod jakim źródłem i powodem
   trafia import i czy w historii widać plik albo hurtownię?
6. **Format pliku:** nagłówek wymagany czy opcjonalny, separator (`,` czy `;`, częsty w polskim Excelu), kodowanie
   (UTF-8 z BOM, Windows-1250), zakończenia linii.

## Przygotowanie

- `docker ps` (także kontenery jednorazowe) i uzgodnione okno z innymi sesjami na tym hoście. Potem `make up`
  i `make seed` w worktree (projekt i porty z lokalnego `.env`).
- Zacommitowany stan, `git status --porcelain` pusty przed i po pracy `verifier`.
- Pliki CSV w katalogu tymczasowym. Komenda przez `make -C apps/api shell` albo `docker compose exec api bin/console`.
  Zmieniasz tylko dane, które odtwarza `make seed`.
- Do każdego scenariusza zapisz: kod wyjścia, wyjście komendy, stan przed i po (`GET /api/v1/admin/...` stanu
  i historii wariantu tokenem pracownika z pomocnika z `apps/api/CLAUDE.md`, tokenu nie wypisuj), wpisy w outboxie.
- Przy każdym scenariuszu z błędem sprawdź, że stan w bazie jest dokładnie taki, jak wynika z decyzji 2: nic albo tylko
  poprawne wiersze.

## A. Wymagania (ścieżka poprawna)

1. Plik z 3 SKU z seeda: stany zmienione zgodnie z decyzją 1, `reserved` bez zmian, ruch w historii z właściwym
   typem, źródłem i notatką (decyzja 5).
2. Wariant, dla którego stan nie jest jeszcze zapisany: stan założony, wersja i historia poprawne.
3. Wiersz, który nic nie zmienia (ta sama ilość przy stanie bezwzględnym): brak zapisu, brak ruchu, brak zdarzenia
   (tak jak przy korekcie, która „nic nie liczy”).
4. Zmiana, która zmienia poziom dostępności (0 → dodatni, dodatni → 0): `StockLevelChanged` w outboxie, produkt
   w ES ma nowy poziom (`/search` albo lista kategorii), strona produktu w sklepie pokazuje dostępność po inwalidacji.
   Zmiana w obrębie jednego poziomu nie publikuje zdarzenia.
5. Komunikat podsumowania po polsku, jeśli widzi go operator: liczba wierszy przyjętych, pominiętych i błędnych.

## B. Powtórne uruchomienie

6. Ten sam plik drugi raz zaraz po pierwszym. Stan bezwzględny: wynik jak po pierwszym, bez nowych ruchów i zdarzeń.
   Dostawa: odmowa albo idempotentna odpowiedź (jak `ReceiptKeyReused` / ten sam klucz), nigdy podwojony stan.
7. Ponowne uruchomienie po przerwaniu w połowie (duży plik, `Ctrl+C` albo `docker compose kill` w trakcie): co zostało
   zapisane, czy drugi przebieg dokańcza bez podwójnych przyjęć wierszy z pierwszej połowy.
8. Ten sam plik pod inną nazwą albo z inną kolejnością wierszy: przy dostawie z kluczem z nazwy pliku to obejście
   ochrony przed podwójnym przyjęciem. Zapisz, co się dzieje.
9. Plik, w którym ten sam SKU występuje dwa razy (także `abc-1` i `ABC-1`, `ABC-1` i ` ABC-1 `): sumowanie, ostatni
   wygrywa czy błąd? Wynik zgodny z decyzją, a nie przypadkowy, i opisany w wyjściu.

## C. Brak, uszkodzenie i zły format wejścia

10. Brak pliku, ścieżka do katalogu, plik bez prawa odczytu: kod wyjścia różny od 0, czytelny komunikat, bez śladu
    stosu, nic nie zapisane.
11. Plik pusty (0 bajtów), sam nagłówek, plik bez nagłówka (jeśli wymagany).
12. Plik ucięty w połowie ostatniego wiersza (brak `\n`, ucięta liczba `12` zamiast `120` nie do wykrycia, ale ucięty
    wiersz `ABC-1,` tak) i plik ucięty w połowie znaku UTF-8.
13. Inny układ: kolumny zamienione miejscami, dodatkowa kolumna, brak kolumny ilości, separator `;`, wartości
    w cudzysłowach, BOM UTF-8 na początku (BOM sklejony z nazwą pierwszej kolumny to typowy błąd), CRLF, plik
    w Windows-1250 z polskimi znakami w nagłówku.
14. Ilość: pusta, same spacje, NBSP, `-5`, `0`, `1.5`, `1,5`, `1 000`, `1e3`, `abc`, `+10`, `007`, wartość ponad
    `MAX_PHYSICAL` (1 000 001) i ponad `MAX_RECEIPT` (100 001) przy dostawie, przekroczenie `MAX_PHYSICAL` przez sumę
    stanu i dostawy, liczba ponad `PHP_INT_MAX`. Każda daje błąd wiersza z numerem wiersza, nigdy cichy zapis
    przyciętej albo zaokrąglonej wartości i nigdy nieobsłużony wyjątek.
15. SKU: puste, same białe znaki (także NBSP), małe litery i spacje na końcach (po normalizacji `Sku` muszą trafić
    w zapisane wielkie litery: jeśli import porównuje surowy tekst, `abc-1` da „nieznane SKU” mimo że wariant istnieje),
    znaki sterujące (NUL, U+2028), polskie litery, 41 znaków, SKU nieistniejące, SKU wariantu usuniętego
    albo szkicu produktu (decyzja 4). Wartości z `apps/api/tests/Support/InputConformance/InputValues.php` pasujące do
    tekstu i liczby.
16. Kontrola poprawności: każda forma pliku, której parser nie wczyta albo wczyta błędnie (np. `;` zamiast `,` daje
    jedną kolumnę, BOM psuje nagłówek), a komenda kończy się kodem 0 i „0 błędów” albo „0 wierszy”, jest błędem.
    Pusty wynik po pliku z danymi to błąd, nie sukces.

## D. Równoległość

17. Dwa uruchomienia tego samego pliku jednocześnie (dwa terminale): przy dostawie nie ma podwojenia, przy stanie
    bezwzględnym wynik jest jednym z plików, a nie mieszanką. Żadne nie kończy się 500 ani zakleszczeniem bez
    komunikatu (blokady `lockMany`/`lockOrCreate`; kolejność blokowania wariantów w dwóch plikach o odwrotnej
    kolejności wierszy to klasyczny deadlock w PostgreSQL).
18. Import w trakcie składania zamówienia na ten sam wariant (rezerwacja z koszyka, checkout): `reserved` po obu
    operacjach się zgadza, niezmiennik `reserved ≤ physical` trzyma, zamówienie nie przechodzi na towar, którego nie ma.
19. Import w trakcie korekty z panelu (`CorrectStockController`) na ten sam wariant: korekta z wersją sprzed importu
    dostaje konflikt (409), nie nadpisuje importu po cichu.
20. Stan bezwzględny poniżej `reserved` przy aktywnej rezerwacji (decyzja 3).

## E. Skutki poza transakcją i awarie usług

21. Błąd w środku pliku przy imporcie „całość albo nic”: brak zdarzeń w outboxie i brak reindeksu dla wierszy
    wycofanych.
22. Zatrzymany RabbitMQ albo Elasticsearch w trakcie importu: stan w bazie zapisany, zdarzenia czekają w outboxie
    i trafiają do ES po przywróceniu usługi; komenda nie raportuje sukcesu, którego nie było, i nie zostawia
    pół-zapisanego pliku. Jedno żądanie na wariant do ES dla dużego pliku to też ryzyko obciążenia: zapisz, ile
    wiadomości powstaje.
23. Niedostępny PostgreSQL w trakcie (przerwane połączenie): kod wyjścia różny od 0 i jasny stan „co zapisano”.

## F. Skala i zasady przekrojowe

24. Plik rzędu 50–100 tys. wierszy na danych seeda: czas, pamięć kontenera (strumieniowe czytanie, nie cały plik ani
    cały katalog w pamięci), długość transakcji i blokad (czy sklep w tym czasie może rezerwować inne warianty).
    Pomiar tylko w uzgodnionym oknie; spod obciążenia oznacz jako porównawczy.
25. Limity czasu bazy: komenda nie pada na limicie zapytań API (gałąź dodaje `DatabaseTimeoutSubscriber`), a jeśli
    jest wyłączona spod limitu, to celowo.
26. Uprawnienia: jeśli import ma też wejście HTTP albo w panelu, rola bez `warehouse`/`admin` dostaje 403 w API.
    Jeśli to tylko konsola, odnotuj, kto ją uruchamia na serwerze i czy potrzebny jest cel w `infra/k8s/Makefile`.
27. `git grep` konsumentów stanu poza diffem: `StockLevelProducts`, `QueryBusStockAvailability` (koszyk),
    `VariantStockFacts` (katalog), kolejki stanów w dashboardzie (`StockQueues`). Każdy pokazuje wartość po imporcie.

## Wynik do opisu PR

Krótko: które scenariusze sprawdzono na stosie i czym, które zostały niesprawdzone i dlaczego (np. pomiar skali bez
wolnego okna, awaria usługi na wspólnym hoście). Potwierdzony błąd: najpierw test regresji na najniższym poziomie,
który pada, potem poprawka, potem `git grep` tej samej wady (np. porównanie SKU bez normalizacji w innych miejscach).
Uruchom też `verifier` na zacommitowanej gałęzi z wymaganiami, zakresem `main...<gałąź>` i adresami stosu, bez
oczekiwanych wyników z tej listy.
