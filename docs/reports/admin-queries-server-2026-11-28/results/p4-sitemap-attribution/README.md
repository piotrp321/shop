# Źródła obciążenia PostgreSQL w P4 i mapa strony (stos `perf-server`, 2026-11-29 13:41–13:49)

## Która mapa strony działała w P4 z 11:21–11:52 (`../resources-es8-pg5/`)

- Stos miał kod 6ca4880d, bez PERF-7-8 (cięcie granic w tle, tabela `catalog_sitemap_cut`).
- Polecenia `catalog:sitemap:cut` w tym kodzie nie ma. Pętla cięcia w `load/panel.sh` kończyła się błędem, który
  `|| true` ukrywał, więc w tamtym P4 nie biegło żadne cięcie.
- Granice brał endpoint z cache PERF-7-4: liczone w żądaniu najwyżej raz na godzinę (TTL 3600 s w Redis). Podczas
  31 minut pomiaru skan klucza mógł więc pójść najwyżej raz.
- `load/panel.sh` zapisuje teraz każde cięcie do `cuts.txt` przebiegu i kończy pomiar błędem, gdy cięcie się nie udało
  albo nie biegło.

## Pomiar z cięciem w tle

- Kod gałęzi 7513c465 (PERF-7-8 i migracja `catalog_sitemap_cut`).
- Zapytania panelu do PostgreSQL są takie jak w 6ca4880d: poza mapą strony zmieniły się tylko konfiguracja i reset katalogu.
- Zasoby jak w `../resources-es8-pg5/override.yml`.
- `load/panel.sh p4`: rozgrzewka 60 s, potem 1 przebieg bez panelu i 1 z panelem, po 180 s. Cięcie co 30 s, czyli
  120 razy częściej niż CronJob (`20 * * * *`).
- `pg_stat_statements` wyzerowane przed startem. `pgss.csv` to 40 zapytań z największym odczytem.
- Samo cięcie bez obciążenia trwa 2,6–4,9 s. Pod obciążeniem panelu trwało 15,5, 57,7 i 89,6 s (`cuts-with-run1.txt`).

Odczyt bloków spoza `shared_buffers` (z dysku albo cache systemu) i czas wykonania według grup zapytań:

| Grupa | Odczyt | Czas wykonania | Wywołania |
|---|---|---|---|
| panel, produkty z frazą (`name ILIKE`) | 40,5 GB (37,5%) | 1799 s (55,6%) | 559 |
| panel, produkty w kategorii (z kategoriami dodatkowymi) | 38,7 GB (35,9%) | 520 s (16,1%) | 1263 |
| panel, zamówienia | 15,8 GB (14,7%) | 602 s (18,6%) | 138 |
| fragmenty mapy strony: losowanie mieszanki przed przebiegami, nie obciążenie | 9,1 GB (8,4%) | 61 s (1,9%) | 129 |
| cięcie mapy strony | 1,8 GB (1,7%) | 162 s (5,0%) | 3 |
| panel, klienci | 1,8 GB (1,7%) | 83 s (2,6%) | 55 |

## Wnioski

- PostgreSQL przeciążają zapytania panelu: produkty z frazą, produkty w kategorii i zamówienia.
- Mapa strony daje 1,7% odczytu i 5% czasu wykonania, mimo cięcia 120 razy częściej niż w produkcji.
- Sam sklep w tym przebiegu był gorszy niż w `../resources-es8-pg5/`: listingi p95 3,9 s i 1,2% błędów. Prawdopodobna
  przyczyna, niesprawdzona: krótsza rozgrzewka (60 s zamiast 120 s) i API uruchomione ponownie tuż przed pomiarem. Ta para służy tylko do
  przypisania obciążenia bazy, nie do oceny W1.
