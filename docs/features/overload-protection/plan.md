# PERF-3 (OVERLOAD-PROTECTION): plan

Specyfikacja: `docs/features/overload-protection/spec.md`. Plan opisuje wariant rekomendowany:

- D1 (a): bezpiecznik w API;
- bez kopii (D2, D3);
- miejsca panelu (D11);
- plany licznika w epiku (D13).

Inna odpowiedź właściciela albo wynik E5 (D14) zmienia zakres PR-ów.

**Warunki startu**

- Właściciel zdecydował o D1–D3 i D10–D14 oraz o realizacji epiku (zasada 13 programu).
- E5 i pomiary PR 4 przebiegają w oknie uzgodnionym z sesjami na hoście.
- Żadnych operacji na worf.pl.

| PR | Zakres | Zależy od | Stan |
|---|---|---|---|
| 0 | E5 i plany licznika listy zamówień z frazą (D13): dopisane do raportu eksperymentów i do specyfikacji; decyzja D14 i ewentualny tańszy licznik wracają do właściciela | – | |
| 1 | API i sklep, ścieżka wyszukiwarki: R1 (bezpiecznik), R2 (503 z `Retry-After`, zdarzenia zamiast Sentry, `max_wait_time` z wartością kandydującą), R3 (limit czasu katalogu, strona `unavailable`, znacznik), zdarzenie sklepu z R5. Zamyka 500 sklepu (P3 audytu) | PR 0 (tylko decyzje) | |
| 2 | API i panel, ścieżka panelu: R4 (miejsca z blokadą transakcyjną, także przeniesienie `PostgresFallbackSlots`), komunikat przeciążenia w panelu, ewentualny tańszy licznik z D13 | PR 0 | |
| 3 | chart i monitoring: alert `CatalogDegraded`, zapytania w runbooku; przy D14 osobny Deployment BFF sklepu | PR 0 | |
| 4 | pomiar K1–K8 (K1 przed zmianami na `main`), wartości wpisane do konfiguracji, raport w `docs/reports/`, skrypty `load` liczące odpowiedzi zdegradowane | PR 1, PR 2, PR 3 | |

- PR 1, PR 2 i PR 3 nie mają wspólnych plików i mogą iść równolegle.
- Niespełnione kryterium K1–K8 w PR 4 oznacza, że epik nie jest przyjęty. Raport zapisuje wynik, a sesja pyta
  właściciela przed dalszą pracą.
