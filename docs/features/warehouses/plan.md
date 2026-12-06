# WAREHOUSES: plan

Specyfikacja: `docs/features/warehouses/spec.md`. Plan obowiązuje po decyzjach D1–D7 właściciela; przy innej
decyzji zmienia się razem ze specyfikacją. Praca idzie na `epic/warehouses` z `develop`, PR-y do epiku po kolei
(wspólne pliki Inventory), epik wchodzi do `develop` squashem.

| # | PR do epiku | Zakres | Zależy od |
|---|---|---|---|
| 1 | API: magazyny i stan per magazyn | `Warehouse` (M1–M4), tabele i migracja (G1–G2), `StockItem` z magazynami (S1–S4, S7), rezerwacja z przydziałami (R1–R5), historia i stan magazynów wariantu (S5–S6), zwrot z magazynem (Z1, port Ordering), seed 3 magazynów (X1); OpenAPI, klienci TS, wołający (`load/`, `e2e/tests/product-data.spec.ts`) i minimalne pole magazynu w oknach panelu, żeby `make check` panelu przechodził; testy C7–C8 | — |
| 2 | Panel | ekran „Magazyny” (P1), comboboxy w przyjęciu, korekcie i zwrocie (P2, P4), okno „Magazyny” wariantu i kolumna historii (P3); E2E | 1 |
| 3 | Generator i pomiar | 100 magazynów i rozkład (X2), weryfikator (X3), `load.sh` i `demo-data-lib.sh` (X4); `make -C infra/k8s check` | 1 |
| 4 | Weryfikacja epiku | pomiar czasu migracji na danych `server` (G3), `EXPLAIN` odczytu wierszy magazynów na 42 mln, QA na stosie (skill `qa`, agent `verifier` z `opus`: stany i współbieżność), `/code-review high` na `develop...epic/warehouses`, scalenie `inventory/spec.md` i usunięcie tego planu | 1–3 |

PR 2 i 3 nie dzielą plików, więc mogą iść równolegle w osobnych worktree po PR 1.

Po wejściu do `develop`: wdrożenie i odtworzenie danych worf.pl z 100 magazynami to osobne decyzje właściciela
(zgoda na `generate` z profilem `server`).
