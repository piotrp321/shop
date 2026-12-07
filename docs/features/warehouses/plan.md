# WAREHOUSES: plan

Specyfikacja: `docs/features/warehouses/spec.md`. Decyzje D1–D7 przyjęte 2026-12-06 (D3: wariant B). Praca idzie na `epic/warehouses` z `develop`, PR-y do epiku po kolei
(wspólne pliki Inventory), epik wchodzi do `develop` squashem.

| # | PR do epiku | Zakres | Zależy od |
|---|---|---|---|
| 1 | API: magazyny i stan per magazyn | `Warehouse` (M1–M4), tabele, migracja i krok wyrównania w obie strony (G1–G3), `StockItem` z magazynami i strażnikiem sum (S1–S4, S7), zatwierdzenie z wyborem magazynu i plan pobrania (R1–R5), rezerwacja bez zmiany zapytań (S8), historia i stan magazynów wariantu (S5–S6), zwrot z magazynem (Z1, port Ordering), seed 3 magazynów (X1), zdanie wizji (`docs/vision.md`, punkt 5); fikstury testów stanów (S1); minimalna zmiana generatora (jeden magazyn, wiersze magazynu, S1 w `demo-data:verify`), `load.sh`, `demo-data-lib.sh`, `TEST_TABLES`, `AnalyzeCommand` (X4), żeby `make test` i dane w skali były spójne od tego PR; OpenAPI, klienci TS, wołający (`load/`, `e2e/tests/product-data.spec.ts`) i minimalne pole magazynu w oknach panelu, żeby `make check` panelu przechodził; testy C7–C8 | — |
| 2 | Panel i wysyłka z planem | wysyłka z planem pobrania w API (R6: `picking`, port Ordering, zatwierdzenie według planu, OpenAPI, klienci, wołający), ekran „Magazyny” (P1), comboboxy w przyjęciu, korekcie i zwrocie (P2, P4; korekta pokazuje stan wybranego magazynu, co naprawia B1 z QA PR 1), okno „Magazyny” wariantu i kolumna historii (P3), sekcja „Kompletacja” zamówienia z wysyłką według planu (P5); E2E | 1 |
| 3 | Generator | 100 magazynów i rozkład 60/30/10 (X2), weryfikator per magazyn (X3) | 1 |
| 4 | Weryfikacja epiku | kompletność funkcjonalna (każde wymaganie sprawdzone), współbieżność i brak regresji wydajności względem `develop` (rezerwacja, zatwierdzenie, odczyty stanów) przed mergem epiku do `develop`; `EXPLAIN` odczytu wierszy magazynów na danych `server`, QA na stosie (skill `qa`, agent `verifier` z `opus`: stany i współbieżność), `/code-review high` na `develop...epic/warehouses`, scalenie `inventory/spec.md` i usunięcie tego planu | 1–3 |

PR 2 i 3 nie dzielą plików, więc mogą iść równolegle w osobnych worktree po PR 1.

Po wejściu do `develop`: wdrożenie i odtworzenie danych worf.pl z 100 magazynami to osobne decyzje właściciela
(zgoda na `generate` z profilem `server`).
