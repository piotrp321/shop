# PERF-3 (OVERLOAD-PROTECTION): plan

Specyfikacja: `docs/features/overload-protection/spec.md`. Plan opisuje wariant przyjęty przez właściciela:

- D1 i D18: miejsca wykonań wyszukiwania w podzie bez czekania na miejsce (R1); W8 przechodzi do PERF-5;
- bez kopii (D2, D3);
- miejsca panelu na tym samym mechanizmie (D11, R4);
- osobny Deployment BFF sklepu (D14, R6);
- limit Redisa limiterów (D15, R2a);
- przepustowość renderów w PERF-5 (D16), licznik zamówień bez zmiany (D17).

**Warunki startu**

- Właściciel przyjął D1–D18 (2026-11-30).
- Stan przed zmianą to wyniki E1–E10 z raportu `docs/reports/overload-protection-experiments-2026-11-30.md`: właściciel
  przyjął PR 1 bez osobnego pomiaru K1–K10 na `main` (2026-11-30, „wykorzystuj istniejące wyniki pomiarów”).
- Żadnych operacji na worf.pl.

E5, E10 i plany licznika (dawny PR 0) są zrobione w PR specyfikacji.

| PR | Zakres | Zależy od | Stan |
|---|---|---|---|
| 1 | API i sklep, ścieżka wyszukiwarki: R1 (miejsca `flock` bez czekania dla listingów i listy produktów panelu, wartości w zmiennych środowiska compose i chartu), R2 (503 z `Retry-After`, zdarzenia zamiast Sentry), R2a (limit Redisa limiterów), R3 (limit czasu katalogu, strona `unavailable`, znacznik), zdarzenie sklepu z R5. Zamyka 500 sklepu (P3 audytu) | E1–E10 | scalony (#1024) |
| 2 | API i panel, ścieżka panelu: R4 (miejsca `flock` dla list z frazą), komunikat przeciążenia w panelu | PR 1 (wspólna klasa miejsc) | scalony (#1029) |
| 3 | chart, compose i monitoring: R6 (`store-checkout` w chartcie i compose, reguły Traefika, `/_next/static` z `store-checkout`, requesty i limity pamięci z R6 i `store-checkout` w teście budżetu węzła, adres kasy w `load/lib/config.js`), zapytania w runbooku; alert `CatalogDegraded` wydzielony do #1034 (decyzja właściciela 2026-11-30) | PR 1 (`values.yaml`) | scalony (#1033) |
| 4 | pomiar K1–K10 po zmianach, wartości S, A i zasoby `store-checkout` wpisane do konfiguracji, raport w `docs/reports/`, skrypty `load` liczące odpowiedzi zdegradowane i rozkład w przedziałach (`overload.sh`, `overload_report.py`, sonda K10 `deploy_probe.py`) | PR 1, PR 2, PR 3 | skrypty gotowe, pomiar po oknie PERF-4 |

- PR 2 używa klasy miejsc z PR 1. PR 1 i PR 3 zmieniają `values.yaml` chartu, więc PR 3 idzie po PR 1; PR 2 i PR 3
  mogą iść równolegle.
- Cztery PR-y wynikają z rozłącznych ścieżek (wyszukiwarka, panel, infrastruktura sklepu) i z pomiaru, który wymaga
  wszystkich trzech.
- Niespełnione kryterium K1–K10 w PR 4 oznacza, że epik nie jest przyjęty. Raport zapisuje wynik, a sesja pyta
  właściciela przed dalszą pracą.
