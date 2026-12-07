# CSV-TRANSFER: plan prac

Specyfikacja: `spec.md`. Każdy etap to osobny PR do `develop` z testami, `/code-review` i `qa`.
Etapy 3–6 dotykają pieniędzy, stanów albo danych, więc przechodzą też przez agenta `verifier`.
Po zakończeniu funkcji plan zostaje usunięty.

| Etap | Zakres | Zależy od | Stan |
|---|---|---|---|
| 1 | **Workery (W1, D1).** Podział `worker-commands` na `worker-payments`, `worker-scheduled` i `worker-jobs` w compose i chartcie (repliki, zasoby, sondy, budżet węzła), testy workloadów, `async-reliability/spec.md`. | — | do zrobienia |
| 2 | **Eksperymenty i pomiar** (założenia 1–4 i 7; 5 i 6 idą w etapie 5): Garage multipart, sumy kontrolne, CORS i `Range`, adresy podpisane przez Traefika (k3d), PIT. Wyniki w sekcji „Pomiar” specyfikacji. | — | do zrobienia |
| 3 | **Eksport asynchroniczny.**<br>- Host `files.<domena>` (S1, ingress, compose, runbook: rekord DNS i reguła cache robi użytkownik), buckety z CORS, adresy podpisane i audyt (S2–S5).<br>- Tabele i łańcuch eksportu, endpointy zadań, uprawnienia U1–U3 i purge R2–R3.<br>- Zakładka „Eksporty”.<br>- Przeniesienie czterech istniejących eksportów (produkty w formacie I5, ceny, stany, zamówienia) na zadania i usunięcie `CsvDownload` oraz synchronicznych tras.<br>- E2E na stosie. | 1, 2 | do zrobienia |
| 4 | **Eksport pozostałych gridów:** klienci, zwroty płatności, promocje, kody rabatowe, metody dostawy (kolumny dopisane do tabeli w specyfikacji) i test kompletności E1. | 3 | do zrobienia |
| 5 | **Import: wspólny mechanizm i ceny.**<br>- Wysyłanie z przeglądarki do Garage (I1, S6), tabele, dwa przebiegi łańcucha z postępem per jednostka, hamowanie W3 i raport błędów.<br>- Zakładka „Importy”, szablony i zatwierdzanie.<br>- Import cen (I7).<br>- Pomiar 5–6 i ustalenie limitów importu. | 3 | do zrobienia |
| 6a | **Kod produktu** (K1–K4): `ProductCode`, API, formularz, lista, backfill, generator. | — | do zrobienia |
| 6 | **Import produktów:** komenda `ImportProduct` w Catalog (D6), I5, I6, I9, I10, test powrotu eksport → import, pomiar 6 dla produktów. | 5, 6a | do zrobienia |
| 7 | **Import stanów** (I8) z kolumną `magazyn`. | 5, #684 w `develop` | do zrobienia |
| 8 | **Eksport magazynów** i scalenie dokumentacji: `product-csv/spec.md` usunięty, `admin-tools/spec.md` bez eksportu, plan usunięty. | 4, #684 | do zrobienia |

Etapy 1, 2 i 6a nie zależą od siebie i mogą iść równolegle. Etapy 4 i 5 też mogą iść równolegle po etapie 3, bo nie
dzielą plików poza rejestrem uprawnień w panelu.
