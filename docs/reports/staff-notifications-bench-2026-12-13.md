# Powiadomienia panelu: licznik i „Oznacz wszystkie” przy 500 pracownikach (2026-12-13)

Eksperyment na samym PostgreSQL (szczebel 2 skilla `perf`), bez kodu aplikacji. Zapytania są takie jak w
`DbalStaffNotifications`. Skrypt jest w `staff-notifications-bench-2026-12-13/bench.sql`.

## Warunki

- **Maszyna i baza:** MacBook (M4 Max), PostgreSQL 19 w Dockerze stosu deweloperskiego, `shared_buffers` 128 MB,
  `work_mem` 4 MB.
- **Obciążenie hosta:** w tym czasie działało około 9 innych stosów, więc czasy są porównawcze, nie bezwzględne.
- **Dane syntetyczne:** generator nie tworzy powiadomień. N powiadomień jest równomiernie rozłożonych na 30 dni:
  - 50% `review_pending`, 15% `return_request_submitted`, 15% `refund_required` (grupowe);
  - 20% własnych eksportów i importów losowego z 500 pracowników.
- **Najgorszy przypadek przeczytania:** każdy z 500 pracowników widzi wszystkie typy grupowe (jak administrator)
  i przeczytał wszystko, co widzi.
- **Pomiar:** `EXPLAIN (ANALYZE, BUFFERS)`, mediana z 7 powtórzeń (z 5 dla „Oznacz wszystkie”, każde wycofane).

## Rozmiary

| N | wiersze przeczytań | `backoffice_notification` (dane + indeksy) | `backoffice_notification_read` (dane + PK) |
|---|---|---|---|
| 10 tys. | 3,96 mln | 0,9 MB + 2,4 MB | 228 MB + 312 MB |
| 100 tys. | 40,0 mln | 8,8 MB + 22 MB | 2300 MB + 3149 MB |

## Czasy (mediana, ms)

| Zapytanie | 10 tys. | 100 tys. |
|---|---|---|
| licznik, administrator, wszystko przeczytane | 18,3 | 389,9 |
| licznik, support (2 typy), wszystko przeczytane | 7,3 | 143,3 |
| licznik, administrator, nic nieprzeczytane (limit 100) | 0,17 | 0,18 |
| 10 ostatnich (dzwonek), administrator | 0,03 | 0,03 |
| „Oznacz wszystkie”, wszystko już przeczytane | 19,8 | 380,7 |
| „Oznacz wszystkie”, nic nieprzeczytane (wstawia ok. 80 tys. wierszy przy 100 tys.) | 50,1 | 947,3 |

Przy 100 tys. indeks przeczytań (3,1 GB) nie mieści się w `shared_buffers`. Licznik czyta wtedy około 81 tys. bloków
spoza bufora (`shared read`) na zapytanie.

## Koszt pollingu

500 pracowników, każdy z jedną widoczną kartą, odpytuje co 60 s, czyli 8,3 zapytania licznika na sekundę.
Najgorszy przypadek (wszyscy jako administrator, wszystko przeczytane):

- **10 tys.:** 8,3 × 18 ms, czyli około 0,15 rdzenia CPU bazy stale.
- **100 tys.:** 8,3 × 390 ms, czyli około 3,2 rdzenia stale, plus odczyt 3,1 GB indeksu przeczytań poza buforem.

Koszt rośnie liniowo z liczbą powiadomień w oknie 30 dni pomnożoną przez liczbę pracowników. Tabela przeczytań ma
po jednym wierszu na powiadomienie i pracownika.

## Wniosek

- **Do około 10 tys. powiadomień w oknie 30 dni:** obecny model jest tani.
- **Przy 100 tys.:** licznik w przypadku „wszystko przeczytane” jest za drogi dla 500 aktywnych pracowników, a tabela
  przeczytań ma 5,4 GB.

Właściciel zdecydował o zmianie modelu na jeden znacznik „przeczytane do” na pracownika (migawka transakcji,
`docs/features/staff-profile/spec.md`). Tabela przeczytań zniknęła, a licznik czyta tylko powiadomienia zapisane po
znaczniku. Nowego pomiaru z decyzji właściciela nie wykonano.
