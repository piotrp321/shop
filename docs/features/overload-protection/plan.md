# PERF-3 (OVERLOAD-PROTECTION): plan

Specyfikacja: `docs/features/overload-protection/spec.md`. Plan opisuje wariant rekomendowany:

- D1: miejsca wykonań wyszukiwania w podzie (R1), bez czekania na miejsce (D18);
- bez kopii (D2, D3);
- miejsca panelu na tym samym mechanizmie (D11, R4);
- osobny Deployment BFF sklepu (D14, R6);
- limit Redisa limiterów (D15, R2a);
- przepustowość renderów w PERF-5 (D16), licznik zamówień bez zmiany (D17).

Inna odpowiedź właściciela zmienia zakres PR-ów.

**Warunki startu**

- Właściciel przyjął D1–D17 (2026-11-30); zostaje D18 i decyzja o realizacji epiku (zasada 13 programu).
- K1 i stan przed zmianą (K2–K10) zmierzone na `main` przed scaleniem PR 1, w oknie uzgodnionym z sesjami na hoście.
- Żadnych operacji na worf.pl.

E5, E10 i plany licznika (dawny PR 0) są zrobione w PR specyfikacji.

| PR | Zakres | Zależy od | Stan |
|---|---|---|---|
| 1 | API i sklep, ścieżka wyszukiwarki: R1 (miejsca `flock` bez czekania dla listingów i listy produktów panelu, wartości w zmiennych środowiska compose i chartu), R2 (503 z `Retry-After`, zdarzenia zamiast Sentry), R2a (limit Redisa limiterów), R3 (limit czasu katalogu, strona `unavailable`, znacznik), zdarzenie sklepu z R5. Zamyka 500 sklepu (P3 audytu) | pomiar przed zmianą | |
| 2 | API i panel, ścieżka panelu: R4 (miejsca `flock` dla list z frazą), komunikat przeciążenia w panelu | PR 1 (wspólna klasa miejsc) | |
| 3 | chart, compose i monitoring: R6 (`store-checkout` w chartcie i compose, reguły Traefika, `/_next/static` z `store-checkout`, żądania pamięci z R6, adres kasy w `load/lib/config.js`), alert `CatalogDegraded`, zapytania w runbooku | PR 1 (`values.yaml`) | |
| 4 | pomiar K1–K10 po zmianach, wartości S, A i zasoby `store-checkout` wpisane do konfiguracji, raport w `docs/reports/`, skrypty `load` liczące odpowiedzi zdegradowane i rozkład w przedziałach | PR 1, PR 2, PR 3 | |

- PR 2 używa klasy miejsc z PR 1. PR 1 i PR 3 zmieniają `values.yaml` chartu, więc PR 3 idzie po PR 1; PR 2 i PR 3
  mogą iść równolegle.
- Cztery PR-y wynikają z rozłącznych ścieżek (wyszukiwarka, panel, infrastruktura sklepu) i z pomiaru, który wymaga
  wszystkich trzech.
- Niespełnione kryterium K1–K10 w PR 4 oznacza, że epik nie jest przyjęty. Raport zapisuje wynik, a sesja pyta
  właściciela przed dalszą pracą.
