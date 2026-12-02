# PERF-2B: Z2 i W9 na worf.pl, 2026-12-01 (niedomknięte)

Rewizja: gałąź `perf-writes/z1-z2`, commit `a2354a12`. Dane: worf.pl, profil `server`, sklep zamknięty. Surowe wyniki
leżą poza repo, w `~/Development/claude/perf-results/perf-writes-2026-12-01/` (`z2-a`, `z2-b`…`z2-b4`, `w9-*`).

## Wyniki

| Przebieg | Wynik |
|---|---|
| Z2 A: 5 zapisów/s, 60 s, próba 100 | zaliczony; przywrócenie zaliczone |
| Z2 B, próba 1 | snapshot przekroczył 900 s (odczyty serwera) |
| Z2 B, próba 2 | Job kontroli kolejek usunięty przez GC CronJoba po uśpieniu Maca; od tej próby `caffeinate -i` |
| Z2 B, próba 3 | weryfikacja próby ok. 1 wariantu/s, przekroczony czas setupu |
| Z2 B, próba 4: 50 zapisów/s, 300 s, próba 1000, setup 30 min (zgoda właściciela) | **brak pomiaru**: 39,8 zapisu/s, 3055 zapisów odrzuconych, 11 432 spóźnionych; 15 „rozbieżności”; przywrócenie zaliczone (1000/1000, baza i indeks) |
| W9 (diagnostyczny, nie powtarzać) | przy 30 listingach/s 10 × 503 na 78 żądań w 7,4 s, przebieg przerwany |

Odstępstwo od procedury: przed W9 request cache Elasticsearcha wyczyszczono przez `kubectl exec` zamiast przez
`search-cache-clear`, bo SSH do worf.pl odmówił (`publickey`). Zakres był ten sam: indeks
`products_20261130074951694_a80440`, odpowiedź 200, `failed` 0. Systemowego page cache nie czyszczono.

## Przyczyny Z2 B (próba 4)

**Tempo zapisów: dwa nakładające się ograniczenia. Generatora nie da się wykluczyć.**

- Zaplanowane 300 s zapisów trwało 418 s. Opóźnienie wysłania względem planu (`send_lag`) wyniosło p50 25 s, p95 64 s,
  max 69 s.
- Czas jest mierzony po `await authorization()`, ale przed żądaniem HTTP, więc to opóźnienie powstaje po stronie
  generatora. Odpowiedź API go nie wydłuża.
- Wniosek: pętla modelu otwartego w k6 nie wysyłała zapisów na czas. To ograniczenie generatora, a jego mechanizm
  nie jest ustalony.
- Kandydaci do sprawdzenia:
  - synchroniczne `http.batch` w tej samej pętli zdarzeń VU (`lib/variant-query.js`, `findAll`), które ją blokuje;
  - oczekiwanie wielu zapisów na wspólne odnowienie tokenu.
- CPU poda k6 (najwyżej 0,4 rdzenia) nie wyklucza blokowania, bo pętla zdarzeń jest jednowątkowa i blokuje ją
  czekanie na sieć.
- Odrzuceń było 3055. Licznik łączy dwa powody: osiągnięty limit `WRITE_MAX_IN_FLIGHT` = 100 albo brak wolnego
  wariantu. Podziału nie zapisano.
- Jeżeli przeważał limit, odpowiedź API trwała dłużej niż ok. 2 s (100 / 50/s).
- Pod obciążeniem: węzeł zwykle 2–5 z 8 rdzeni, API najwyżej 2,6, Elasticsearch 2,9, Postgres 1,7. CPU węzła nie było
  wąskim gardłem.
- **Brakuje danych, żeby rozstrzygnąć:**
  - podziału `writes_dropped` po tagu `reason` (k6 zapisał tylko sumę);
  - czasów odpowiedzi zapisów (`http_req_duration` z tagiem zapisu);
  - czasu blokowania pętli zdarzeń (np. różnicy `wait()` względem planu poza wysyłką);
  - z Grafany za 13:13–13:20: wykorzystania workerów API, połączeń i oczekiwań na blokady w Postgresie.

**15 rozbieżności spójności: zaległość indeksowania i mylący komunikat, nie błąd danych.**

- Kolejka `events` urosła do ok. 4900 wiadomości (13:08–13:10). Świeżość indeksu wyniosła p95 131 s dla ceny i 126 s
  dla dostępności; było 71 przekroczeń limitu 120 s.
- Kontrola (`check`) po 120 s uznaje za rozbieżność wariant, który jeszcze nie pokazuje oczekiwanego stanu.
- Komunikat wypisuje jednak wynik nowego zapytania (`shown`), wykonanego później. Do tego czasu indeks zdążył się
  zgodzić, stąd „oczekiwano X, indeks pokazuje X”.
- Wniosek: indeks był niezgodny dłużej niż 120 s i później się zgodził.
- Wada narzędzia: komunikat nie pokazuje stanu z chwili porażki.
- Hipoteza do sprawdzenia: przepustowość workerów `events` jest mniejsza niż 2 zdarzenia na zapis przy 40/s.

## Niespełnione kryteria i otwarte sprawy

- Z2 B: brak pomiaru przy 50 zapisach/s. Z1 nie uruchomiono (wymaga oceny Z2 i nowej zgody).
- W9: 503 przy 30 listingach/s, przyczyna nieustalona.
- Do późniejszej diagnozy:
  - powtarzające się błędy `sitemap-cut`;
  - błędy `cart-purge`;
  - „Connection refused” do postgres w starych podach CronJobów.
