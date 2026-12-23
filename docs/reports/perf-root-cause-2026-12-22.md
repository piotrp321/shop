# PERF – audyt przyczyn (worf.pl, noc 2026-12-21/22)

Niezależny audyt przyczyn, dla których wydanie `4449ed1f` nie spełnia poziomu podstawowego. Wszystkie pomiary
pochodzą z worf.pl: 8 vCPU KVM na współdzielonym Ryzen 9 9900X, 32 GB RAM, k3s z jednym węzłem, 4 repliki `store`,
2 repliki `store-checkout`, 1 `api` z 32 workerami FrankenPHP, Elasticsearch 9.6 z jednym shardem i bez replik.
Okno pomiarowe trwało od 23:00 do 04:57; kontynuacja z 22.12 w dzień (1 i 4 shardy, strona produktu) jest w sekcji 7. Przez cały ten czas symulator ruchu demo był wyłączony, a CronJoby
`sitemap-generate`, `cart-purge-expired` i `transfers-purge` zawieszone. Godziny w raporcie są w czasie polskim. Dane
surowe, skrypty i plan z hipotezami zapisanymi przed przebiegami leżą poza repozytorium
(`~/perf-out/root-cause-2026-12-21/`).

**Ustalenie** oznacza wynik pomiaru albo eksperymentu, w którym zmieniał się jeden czynnik. **Hipoteza** oznacza
wniosek bez takiego dowodu.

## 1. Wynik

**Wynik końcowy (okno 22/23.12, sekcja 9):** wydanie `19d36a196` (4 shardy z `dfs_query_then_fetch` i `shard_size`
marek, PR #1610) utrzymuje na tym serwerze stabilnie **0,3 poziomu podstawowego** (3 z 3 przebiegów w bramce) i **0,4
na cichym hoście** (3 z 4 przebiegów w bramce). Skala 0,6 nie przechodzi: węzeł zajęty w 89%, 2,5% błędów przeglądania.
Poprzedniej nocy wydanie z 1 shardem przeszło 0,6 przy 4,22 vCPU. Przy tym samym ruchu Elasticsearch na 4 shardach
zużywa ok. 1,8 raza więcej CPU, a koszt pozostałych usług się nie zmienił (9.3). Porównanie na tym samym wydaniu
i w jednym oknie (23.12, sekcja 10) tego nie potwierdziło. 1 shard oszczędza ok. 0,6 rdzenia ES, ale CPU węzła jest
równe, a czasy stron gorsze. Według kryterium zapisanego przed oknem 1 shard nie ma przewagi i 4 shardy zostają.

**Przy obecnym koszcie żądania poziom podstawowy nie przeszedł na tym serwerze w żadnym zmierzonym przebiegu, a poziom
ambitny jest od niego trzy razy cięższy.** To wynik pomiarów wydania `4449ed1f`, a nie dowód, że celu nie da się
osiągnąć na tym sprzęcie: niezmierzone zmiany kodu mogą obniżyć koszt żądania, a wydajność hosta zmienia się w ciągu
nocy o 25–40% (P3).
Na cichym hoście (04:20–04:54) wszystkie scenariusze naraz dały takie wyniki:

| Skala poziomu podstawowego | Węzeł zajęty | PSI cpu | Wynik k6 |
|---|---|---|---|
| 0,6 (30 stron/s, 9 listingów, 3 zamówienia/s, 30 zmian/s) | 52,8% (4,22 vCPU) | 25% | **wszystkie progi spełnione**, 0 błędów, świeżość p95 7,1 s |
| 0,8 | 66,6% (5,32 vCPU) | 37% | nie przechodzi: wyszukiwanie z filtrem p95 548 ms (próg 500), mediana strony produktu 82 ms (próg 80) |
| 1,0 (poziom podstawowy) | 87,4% (6,99 vCPU) | 67% | nie przechodzi: błędy 0,4–2,7% odczytów katalogu, p95 stron 0,9–1,4 s, odrzucone iteracje zamówień |

Koszt rośnie liniowo ze skalą: 4,22 / 0,6 = 7,0 vCPU dla pełnego poziomu, tyle samo, ile zmierzono przy 1,0. Progi
łamią się, zanim węzeł się zapełni, z dwóch powodów. Pierwszy to koszt pojedynczego zapytania o fasety (P1). Drugi to
spowolnienie hosta przez sąsiadów, które w tej samej nocy zmieniało koszt tej samej pracy o 25–40% (P3).

Odpowiedź na pytanie ze zlecenia, dlaczego progi łamią się przy 42% wolnego CPU:
- p95 wyszukiwania z filtrem wynosi 345–478 ms już przy węźle zajętym w 13–16%. Decyduje o nim czas samotnego
  zapytania o fasety szerokiej frazy (250–900 ms), a nie obciążenie.
- Przebieg „42% wolnego CPU” z poprzedniej sesji trafił na wolniejszą fazę hosta. W nocy ta sama skala 0,4 zajmowała
  od 39% do 55% węzła i raz przechodziła progi, a raz nie.
- Średnia zajętość ukrywa serie: przy 53% średnio PSI cpu `some` wynosi 25%, a 5-sekundowe p99 zajętości 69%.

Gdyby cel miał się zmieścić bez żadnych zmian w kodzie, 7 vCPU pracy musiałoby zajmować najwyżej ok. 53% węzła, tak jak
w przebiegu 0,6, który przeszedł. To ekstrapolacja liniowa, czyli hipoteza, i nie wyklucza, że tańsze żądanie zmieści się
na obecnym węźle.

Kontynuacja 22.12 (sekcja 8): wyrenderowana strona sklepu kosztuje 63–64 ms CPU renderu Next.js i 37–48 ms CPU backendu
(ES, API, PostgreSQL, Varnish), więc render to największa pojedyncza pozycja poziomu podstawowego. 4 shardy
z `dfs_query_then_fetch` i `shard_size` marek dają ranking i fasety jednego indeksu przy 2–4% więcej CPU ES niż
zwykłe 4 shardy.

## 2. Pięć problemów

### P1. Fasety szerokich fraz liczone na całym zbiorze trafień, w jednym wątku (ustalenie)

Wyszukiwanie z filtrem łamie próg p95 500 ms niezależnie od obciążenia. Powodem jest koszt pojedynczego zapytania
o fasety, a nie brak CPU.

- **Slowlog (próg 100 ms, same odczyty x0,2, węzeł zajęty w 20%):** 414 z 419 wolnych zapytań to `store-facets`.
  Mediana `took` rośnie z liczbą trafień: 100–300 tys. trafień 117 ms, 0,6–1 mln 185 ms, 1–1,7 mln 247 ms. Najwolniejsze
  zapytanie trwało 891 ms („buty”, 1,41 mln produktów, trzy grupy faset).
- **Ten sam koszt bez obciążenia (E2, E1).** Zapytanie fasetowe „buty” wykonane samotnie trwa 483–500 ms. Bez agregacji
  to samo zapytanie trwa 1 ms. Profile API pokazuje, że cały czas zajmuje zbieranie agregacji `terms` (tokeny faset,
  atrybuty, marki), `filters` (kategorie), `min`/`max` (ceny) i zagnieżdżonych agregacji wariantów po każdym pasującym
  dokumencie. Sekwencyjne powtórzenie 30 adresów `product-facets` z filtrem z poda sklepu, przy pustym węźle i zimnym
  cache: p50 247 ms, p90 539 ms, maks. 953 ms. Drugie wywołanie tego samego adresu, z request cache ES, trwa 10 ms.
- **Próg p95 łamie się bez obciążenia.** Na drabinkach samych odczytów (R1, R3) p95 chybień strony wyszukiwania
  z filtrem wynosi 345–478 ms już przy skali 0,1, przy węźle zajętym w 13–16%. Od skali 0,1 do 0,6 zostaje na poziomie
  315–434 ms, a od 0,8 rośnie. W k6 próg łamie się zależnie od tego, ile ciężkich fraz trafi do przebiegu.
- **Udział w CPU (szacunek).** ES jest największym konsumentem CPU (ok. jedna trzecia CPU usług, zmierzone w cAdvisorze).
  Fasety to 60–67% sumy czasów `took` zapytań ES (statystyki grup wyszukiwań). Czas `took` nie jest CPU, więc udział
  faset w CPU ES to szacunek, a nie bezpośredni pomiar.
- **Jeden shard liczy zapytanie jednym wątkiem (E5).** Kopia indeksu z 4 shardami skraca samotne ciężkie zapytanie
  2,3–3 razy: 500 → 207 ms, 772 → 255 ms, 333 → 130 ms, 85 → 38 ms. Przepustowość węzła przy 8 i 16 równoległych
  zapytaniach się nie zmienia (10,4 wobec 11,5, 6,7 wobec 6,4, 18,5 wobec 15,7 zapytania/s). Shardy skracają więc
  czas pojedynczego zapytania, ale nie dodają przepustowości. 20% skasowanych dokumentów w indeksie nie ma znaczenia:
  kopia 1-shardowa po ich usunięciu jest tak samo szybka jak indeks produkcyjny.
- **Pułap węzła dla najcięższych zapytań:** ok. 11 zapytań/s dla „buty” bez filtra kategorii i ok. 6–7/s dla wariantu
  z trzema grupami faset, przy całym CPU węzła.

### P2. Poziom podstawowy wymaga więcej CPU, niż ma węzeł (ustalenie)

- **Drabinka wszystkich scenariuszy (L06, L08, L10, sekcja 1):** 4,22 → 5,32 → 6,99 vCPU dla skali 0,6 → 0,8 → 1,0.
  Przy 1,0 CPU usług wynosi 5,97 rdzenia: ES 1,95, store 1,31, api 0,99, PostgreSQL 0,68, workery i inne 0,37,
  Varnish 0,27, k6 0,22, store-checkout 0,18. Do tego 12% czasu węzła to `sys` (stos sieciowy, k3s). R5 (ta sama
  skala godzinę wcześniej) dał 7,09 vCPU, 88,6% zajętości i błędy do 5,8%: wynik jest powtarzalny.
- **Gdzie przy 1,0 czeka praca:** PSI cpu `some` 67%, a czekanie na CPU w cAdvisorze ma store 0,66, workery 0,81,
  ES 0,30. FrankenPHP nie ma kolejki (najwyżej 23 z 32 workerów zajętych), a ELU sklepu dochodzi do 1,0 w seriach.
  Kolejka powstaje w planiście CPU węzła, nie w aplikacji.
- **Same odczyty poziomu podstawowego** (drabinki R1, R3) zajmują 4,7–5,8 vCPU. Zapisy, zamówienia i sonda
  świeżości dokładają ok. 1 vCPU przy skali 0,4 (R2c wobec R4: 3,13 wobec 2,17 vCPU) i 1,2–2,3 vCPU przy 1,0.
- **Fasety to największy pojedynczy składnik, ale jego udział to szacunek:** 60% sumy `took` ES przy 1,95 rdzenia ES daje
  ok. 1,2 vCPU, czyli ok. 17% pracy węzła przy 1,0. Liczba wynika z przemnożenia udziału w czasie zapytań przez CPU
  ES; CPU samych faset nie było mierzone. Jeśli szacunek jest trafny, nawet całkowite usunięcie kosztu faset zostawia
  ok. 5,8 vCPU, więcej niż w L08 (5,32 vCPU), który już łamał progi.

### P3. Pomiary na tym hoście nie są powtarzalne, a wcześniejsze wnioski opierały się na pojedynczych przebiegach (ustalenie)

- **Ta sama konfiguracja, trzy pory:** wszystkie scenariusze w skali 0,4 o 23:05, 23:49 i 00:33 (R2a, R2b, R2c).
  Praca była ta sama: ES 46–48 zapytań/s w każdym przebiegu. Węzeł był zajęty kolejno w 54,9%, 52,0% i 39,1%. CPU
  ES na zapytanie wynosiło 23,4, 22,7 i 17,7 ms, mediana wyszukiwania z filtrem 204, 178 i 116 ms, a mediana strony
  produktu 110, 90 i 66 ms. R2a i R2b nie przechodzą progów poziomu podstawowego w skali 0,4, a R2c przechodzi.
  `steal` spadł przy tym tylko z 3,5% do 0,4%: utratę wydajności przez sąsiadów (współdzielone rdzenie, L3, pamięć)
  `steal` pokazuje tylko częściowo.
- **Sonda procesów (8 osobnych procesów Node, liczby całkowite):** od 13 900 do 18 300 operacji/s w ciągu nocy, czyli
  ±13% wokół mediany. To więcej niż bramka ±7% zapisana przed oknem, więc żaden pojedynczy przebieg nie jest
  wynikiem. Wnioski w tym raporcie pochodzą z porównań przeplatanych (A B A B), w których różnica musi przekraczać
  rozrzut między powtórzeniami A.
- **Stara sonda mierzyła artefakt.** Sonda z 2026-12-05 (`worker_threads`) skaluje się tylko 1,9 razy na 8 wątkach,
  a osobne procesy 6,2–6,8 razy. Wniosek o „ukrytej rywalizacji o CPU” wynikał z wątków Node, nie z maszyny.
- **W1 z `baseline.py` mierzy inną mieszankę niż k6.** Jedna fraza z rozkładu jednostajnego i jeden filtr, często
  z listy globalnej, dają wąskie zbiory trafień. Stąd p95 127 ms w W1 wobec 522 ms w k6 (fraza z rozkładu Zipfa, 1–3
  filtry z faset tej frazy).
- **Same ziarno w parach A/B zostawia rozgrzany Varnish.** Strony produktów mają TTL 24 h, więc przebieg B z tym
  samym ziarnem co poprzedzający A trafiał w cache stron produktu prawie w 100%. Porównania stron w X6 i X5 są przez
  to nieporównywalne; porównania na poziomie ES pozostają ważne. X1 powtórzono z nowym ziarnem w każdym przebiegu.
- **Skutek dla poprzedniego raportu.** Liczby z `perf-final-2026-12-21.md` pochodzą z pojedynczych przebiegów w dzień.
  Na przykład „40% poziomu podstawowego przy 42% wolnego CPU” jest prawdziwe dla tamtego przebiegu, ale ta sama
  skala w nocy zajmuje od 39% do 55% CPU i przechodzi progi albo nie, zależnie od pory.

### P4. Odczyty są praktycznie zimne: cache trafia rzadko, a zapisy zerują request cache ES (ustalenie)

- **Varnish** (przebiegi 10-minutowe, model `realistic` z 30% botów): strony produktu 27–29% trafień, wyszukiwanie
  30%, wyszukiwanie z filtrem 0–2%, `product-facets` z filtrem 0–2%. Prawie każde wyszukiwanie z filtrem przechodzi
  przez cały łańcuch.
- **Request cache ES:** 38% trafień przy samych odczytach (R4) i 1–5% przy zapisach cen i stanów (R2c, X5-A, X6-A).
  Mechanizm potwierdzają X6 i X5. Zapisy (20/s) dają ok. 90 odświeżeń indeksu na 7 minut wobec 6–10 przy samych
  zamówieniach, a każde odświeżenie unieważnia request cache shardu. Odświeżanie co 30 s zamiast 5 s (X5, A B A B)
  podnosi trafienia z 5% do 22–23%, ale czas zapytania fasetowego zmienia się tylko z 37–38 do 34–37 ms. p95 chybień
  wyszukiwania z filtrem się nie zmienia (361–447 wobec 374–430 ms), a świeżość ceny psuje się z p95 8 s do 30 s.
  Odświeżanie nie jest więc dźwignią.
- **Boty (X1, A B A B, nowe ziarna):** bez 30% ruchu botów na długim ogonie węzeł zużywa 15–18% mniej CPU (2,24–2,30
  wobec 1,83–1,97 vCPU w skali 0,4), a trafienia kategorii rosną z 60–67% do 92–95%. Wyszukiwanie z filtrem się nie
  zmienia. To czułość modelu ruchu, a nie wada systemu.

### P5. Strona produktu: trzy sekwencyjne wywołania API przy małym zapasie do progu mediany (ustalenie)

- **Ustalenie:** po równoległym odczycie produktu i drzewa kategorii strona woła kolejno `product-views`, `similar`
  i `product-offers`. Przy cichym hoście mediana chybienia strony wynosi 59–69 ms, przy wolnym 97–121 ms (R2a, R2b).
  Mediana k6 (z trafieniami Varnisha, ok. 27%) mieści się w progu 80 ms tylko na cichym hoście.
- **Zależności (sprawdzone w kodzie 22.12):** wywołania nie są niezależne. `similar` potrzebuje UUID produktu
  z `product-views`, a `product-offers` potrzebuje identyfikatorów z `similar`. Równolegle da się wykonać tylko
  `product-views` i `similar`, i to po zmianie API (`similar` po publicznym numerze). Pomiar tej zmiany: sekcja 7.

## 3. Rekomendacja

Rekomendacja po kontynuacji z 22.12 (sekcja 7) zastępuje wcześniejszą propozycję pomiaru na wynajętej maszynie, której
właściciel nie przyjął (bez dodatkowych serwerów).

**Zdecyduj o 4 shardach indeksu produktów razem z kosztem dokładności.** To jedyna zmierzona dźwignia o istotnym
potencjale. Pod pełnym, mieszanym obciążeniem w dzień 4 shardy dały w każdej z czterech par krótsze fasety ES
(81–112 ms wobec 221–320 ms) i niższe mediany stron, oraz wyższą przepustowość stron (sekcja 7.2), przy tym
samym CPU ES. Kosztem jest dokładność: kolejność „Trafność” i liczby oraz kolejność marek zmieniają się (sekcja 7.3).
Specyfikacja wyszukiwania wymaga jednego sharda, więc zmiana to decyzja właściciela. Liczby marek można przywrócić
większym `shard_size` agregacji marek, kolejności „Trafność” nie.

Zmiana strony produktu (PR #1610) skraca łańcuch API o ok. 20 ms na cichym hoście i o ok. 30% pod przeciążeniem, bez
zmiany CPU. To mały, tani zysk dla mediany strony produktu (próg 80 ms), a nie dźwignia pojemności.

Żaden z dziennych przebiegów nie nadaje się do oceny progów: węzeł był nasycony w każdym (sekcja 7.1). Łączny efekt
obu zmian na poziomie podstawowym wymaga wdrożenia ich na worf.pl i pomiaru w nocy.

| Problem | Zmierzony albo szacowany zysk |
|---|---|
| P1 fasety | 4 shardy pod pełnym obciążeniem w dzień: fasety ES 2,5–3,5 razy krótsze, przepustowość stron +6% do +68% we wszystkich czterech parach, mediany stron niższe we wszystkich parach (zmierzone, przebiegi przeciążone, sekcja 7). Ograniczenie agregacji do próbki trafień: do ok. 1,2 vCPU (17%) przy pełnym poziomie (szacunek z udziału w `took`, nie pomiar CPU) |
| P2 pojemność | bez zmiany kodu ok. 7 vCPU pracy na 8 vCPU węzła (zmierzone w nocy); zmiany kodu mogą to obniżyć |
| P3 metoda | przeplatane A/B, nowe ziarno w każdym przebiegu, sonda procesów: decyzje bez błędu ±25–40% od pory nocy |
| P4 cache | odświeżanie 30 s: bez zysku dla p95, łamie świeżość (zmierzone); boty to 15–18% CPU odczytów (czułość modelu) |
| P5 strona produktu | `product-views` równolegle z `similar` (PR #1610): łańcuch API −20 ms w medianie na cichym hoście, −29% do −32% pod przeciążeniem (emulacja, sekcja 7.4) |

## 4. Przebiegi

Wszystkie przebiegi: `make -C infra/k8s measure`, profil `capacity`, poziom `basic`, `DISCOVER_PRODUCTS=600`,
wydanie `4449ed1f`, przerwane na starcie kontroli W13. Samplery: `/proc/stat` i PSI węzła co 5 s, cAdvisor, metryki
sklepu, FrankenPHP i ES co 10–15 s, `varnishncsa` na żywo.

| Przebieg | Godzina | Konfiguracja | Węzeł | Wynik |
|---|---|---|---|---|
| R2a | 23:05 | wszystkie scenariusze, 0,4, 600 s | 54,9%, `steal` 3,5% | nie przechodzi (SF med i p95, produkt med) |
| R1 | 23:17–23:47 | same odczyty, drabinka 0,1–1,0 po 300 s | 16–72% | p95 SF chybień 478 → 773 ms |
| R2b | 23:49 | jak R2a | 52,0% | nie przechodzi (SF p95, produkt med) |
| R3 | 00:01–00:31 | jak R1 | 13–59% | p95 SF chybień 345 → 528 ms |
| R2c | 00:33 | jak R2a | 39,1%, `steal` 0,4% | przechodzi |
| R4 | 00:45 | same odczyty, 0,4, 600 s | 27,1% | przechodzi |
| R5 | 00:57 | wszystkie scenariusze, 1,0, 600 s | 88,6% | nie przechodzi, błędy do 5,8% |
| R6 | 01:09 | same odczyty, 0,2, slowlog 100 ms (diagnostyczny) | 20,1% | 419 wolnych zapytań, 414 to fasety |
| E5 | 01:24–02:29 | kopie indeksu: 4 shardy i 1 shard, skasowane dokumenty usunięte; test współbieżności 1–16 | – | sekcja P1 |
| E1 | 02:30 | 170 adresów sekwencyjnie z poda sklepu, dwa razy każdy | – | sekcja P1 |
| X6 | 02:33–03:07 | A: odczyty i zapisy, B: odczyty i zamówienia, 0,4, A B A B | 2,06–3,23 vCPU | P4 (porównanie stron nieważne) |
| X5 | 03:08–03:44 | wszystkie scenariusze, odświeżanie 5 s (A) i 30 s (B), A B A B | 2,60–3,06 vCPU | P4 |
| X1 | 03:45–04:19 | same odczyty, boty 30% (A) i 0% (B), nowe ziarna | 1,83–2,30 vCPU | P4 |
| L06, L08, L10 | 04:20–04:54 | wszystkie scenariusze, 0,6 / 0,8 / 1,0, 600 s | 52,8 / 66,6 / 87,4% | sekcja 1 |

Sonda procesów (8 procesów, liczby całkowite, operacje/s): 15 441 na początku okna, 13 933–18 328 w trakcie,
18 263 na końcu.

## 5. Operacje na serwerze i stan po oknie

- Na czas okna: `demo-traffic ON=0`, `test-accounts ON=1`, trzy CronJoby zawieszone (polecenie właściciela). Slowlog
  ES 100 ms od 01:08 do 01:18. Odświeżanie indeksu 30 s w przebiegach X5-B, potem z powrotem 5 s. Blokada zapisu
  indeksu produktów na 4 s i 5 s przy tworzeniu kopii (E5).
- Po oknie (04:55): `demo-traffic ON=1`, `test-accounts ON=0`, CronJoby wznowione, odświeżanie 5 s, slowlog
  wyłączony, kopie testowe indeksu usunięte. Argo CD `shop` Synced i Healthy, pody bez restartów. Sklep, kategoria,
  produkt i panel odpowiadają 200, `api.worf.pl/health` zwraca `ok` z wydaniem `4449ed1f`.
- **Pozostałość do usunięcia przez właściciela:** indeks `perf-split4`, efekt pierwszej próby E5. Konto aplikacji
  (`shop_app`, prawa do `products*` i `test_*`) nie może go odczytać ani usunąć, a agent nie używa konta `elastic`.
  Do czasu scalenia segmentów indeksu produktów dzieli z nim pliki (twarde dowiązania), potem zajmie do ok. 12 GB.

## 6. Wykluczone przyczyny

- **Dławienie CFS:** ścieżka żądania nie ma limitów CPU (limit ma tylko kontener k6, 2 CPU).
- **Kolejka w FrankenPHP:** przy skali do 1,0 samych odczytów zajętych jest najwyżej 7 z 32 workerów, a kolejka
  wynosi 0.
- **Pętla zdarzeń sklepu:** ELU ≤ 0,5 do skali 0,8 samych odczytów, opóźnienie pętli p99 13–34 ms.
- **Kolejka wyszukiwań ES:** `took` / CPU ≈ 0,75–1,0 do skali 0,8 (bez czekania na wątek), brak odrzuceń.
- **Global ordinals ES i skasowane dokumenty:** pola faset mają małą kardynalność, a usunięcie 20% skasowanych
  dokumentów nie zmienia czasu (E5).
- **PostgreSQL:** 0,26–0,41 rdzenia w skali 0,4; najdroższe zapytania (ceny i stany wariantów) mają średnio 3–5 ms.

## 7. Kontynuacja 2026-12-22 (dzień, 9:42–15:30)

Zlecenie: porównać 1 i 4 shardy pod pełnym, mieszanym obciążeniem, zmierzyć zrównoleglenie wywołań strony produktu
i ich łączny efekt. Bez nowych warstw cache, zmiany modelu ruchu i dodatkowych serwerów. Właściciel przyjął pomiar w dzień.

### 7.1. Metoda i jej granice

- **Kolejność B A B A** (B = 4 shardy, A = 1 shard), w każdym cyklu przebieg w skali 0,8 i 1,0 wszystkich scenariuszy
  (`capacity`, `basic`, 600 s, nowe ziarno w każdym przebiegu). Symulator ruchu demo i CronJoby były zawieszone,
  sonda procesów szła przed każdym przebiegiem.
- **Spójność z PostgreSQL przed każdym cyklem:** istniejące `make -C infra/k8s reindex` (24 workery indeksowania na czas
  budowy, potem 4; 37–52 min). W cyklu B świeży indeks dzielono `_split` na 4 shardy (blokada zapisu 6 s, bez zapisów:
  ruch demo i `order-expiry` wstrzymane), usuwano skasowane dokumenty (10 min) i przenoszono oba aliasy atomowo.
  Licznik zapisów indeksu źródłowego był równy przed i po podziale w obu cyklach B, więc żaden zapis nie zginął.
- **Wszystkie 8 przebiegów nasyciło węzeł** (7,8–7,9 vCPU, 12–19% odpowiedzi 5xx w scenariuszu przeglądania). Ten sam
  ruch w skali 0,8 zajmował w nocy 5,32 vCPU, bez błędów (L08). Na różnicę składają się co najmniej: dzienny host
  (sonda 8 400–17 200 operacji/s, steal 2–13%) i zimny Varnish po każdej reindeksacji (trafienia stron produktu
  12,6% wobec 29,5% w nocy). Wartości bezwzględne i ocena progów z tych przebiegów są niemiarodajne. Porównanie
  A z B jest względne.
- **Dryf hosta:** B szło pierwsze w każdym cyklu, a sonda była wyższa w B w trzech parach z czterech. Kontrola: SA1-10
  miał najszybszy host serii (17 212), a SB2-10 jeden z wolniejszych (10 343). B i tak ma wyższą przepustowość
  i niższe mediany. W SA1-08 ES scalał segmenty świeżego indeksu (3 wątki przez cały przebieg), w pozostałych
  przebiegach scalanie było pomijalne.
- **Mój błąd w pomiarze łańcucha strony produktu:** w pierwszych sześciu przebiegach emulacja startowała po
  obciążeniu, bo wyzwalacz czytał log k6, który zapisuje się dopiero po przebiegu. Pod obciążeniem są tylko próbki
  z okien SB2-10, SA2-08 i SA2-10 (przypisane po znacznikach czasu). Pozostałe próbki opisują cichy host.

### 7.2. 1 a 4 shardy pod pełnym obciążeniem (ustalenie, przebiegi przeciążone)

| Przebieg | Sonda | Przeglądanie, żądania/s | 5xx | Produkt p50 | Wyszukiwanie z filtrem p50 / p95 | Fasety ES | CPU ES | Świeżość p95 |
|---|---|---|---|---|---|---|---|---|
| L08 (noc, A, 0,8) | – | 52,4 | 0% | 82 ms | 161 / 548 ms | 48 ms | 1,46 | 8,1 s |
| SB1-08 | 16 188 | 51,4 | 13,0% | 1 167 ms | 1 072 / 3 429 ms | 81 ms | 2,48 | 15,8 s |
| SA1-08 | 11 903 | 48,6 | 11,7% | 1 460 ms | 1 454 / 3 853 ms | 221 ms | 2,28 | 28,5 s |
| SB2-08 | 16 929 | 49,6 | 14,8% | 1 688 ms | 1 532 / 4 986 ms | 88 ms | 2,36 | 22,8 s |
| SA2-08 | 12 458 | 33,0 | 18,8% | 3 786 ms | 2 742 / 7 252 ms | 296 ms | 2,18 | 8,2 s |
| SB1-10 | 14 316 | 51,5 | 16,0% | 2 978 ms | 2 451 / 6 247 ms | 89 ms | 2,23 | – |
| SA1-10 | 17 212 | 30,6 | 14,3% | 5 759 ms | 3 819 / 7 652 ms | 312 ms | 2,14 | 17,2 s |
| SB2-10 | 10 343 | 41,3 | 17,5% | 3 867 ms | 3 014 / 7 639 ms | 112 ms | 2,17 | 4,4 s |
| SA2-10 | 8 411 | 32,1 | 18,3% | 5 081 ms | 3 414 / 7 626 ms | 320 ms | 2,16 | 10,3 s |

- **Wynik ES:** przy tym samym CPU ES (2,2–2,5 rdzenia) zapytanie o fasety trwa w B 2,5–3,5 razy krócej we wszystkich
  parach. Czas zapytania ES: 9,7–11,2 ms wobec 32,5–43,5 ms.
- **Wynik całej ścieżki:** B ma wyższą przepustowość przeglądania we wszystkich czterech parach (+6%, +50%, +68%, +29%)
  i niższe mediany strony produktu i wyszukiwania z filtrem we wszystkich parach. Odsetek 5xx jest podobny (różnica
  w obie strony). Węzeł jest pełny w obu wariantach, więc zysk to krótsza praca ES, a nie wolne CPU.
- **Świeżość i indeksowanie:** świeżość ceny nie różni się w sposób powtarzalny (B: 4,4–22,8 s, A: 8,2–28,5 s, wszystko
  powyżej progu 10 s z powodu przeciążenia). Indeks z 4 shardami odświeża się 4 razy częściej (ok. 450 wobec 122
  odświeżeń na przebieg) i tuż po podziale zajmuje 23,5 GB wobec 16,6 GB. Budowa indeksu (`reindex`) zawsze tworzyła
  1 shard; w produkcji 4 shardy oznaczają zmianę stałej `ProductIndexDefinition::SHARDS`, a nie `_split`.

### 7.3. Koszt 4 shardów w dokładności (ustalenie)

Sześć zapisanych ciężkich zapytań sklepu (fasety szerokich fraz i jedno średnie) na kopii aktualnego indeksu podzielonej
na 4 shardy, porównanych z oryginałem:

- **Fasety tokenów** (osie, wartości, atrybuty, `size` 10 000): identyczne liczby i kolejność we wszystkich zapytaniach.
- **Marki** (20 najczęstszych): w 4 z 6 zapytań inne liczby albo kolejność (2–6 z ok. 22 kubełków;
  `doc_count_error_upper_bound` do 29 856). Wartość `shard_size` agregacji marek większa niż liczba marek przywraca
  dokładność. Kosztu tej zmiany nie mierzono.
- **Kolejność „Trafność”:** pierwsze 24 wyniki różnią się zbiorem we wszystkich 6 zapytaniach (statystyki BM25 liczone
  na shard). Wyrównuje je `dfs_query_then_fetch`, którego koszt zmierzono później (sekcja 8.1).
- Łączna liczba trafień jest identyczna.

### 7.4. Strona produktu: `product-views` równolegle z `similar` (ustalenie dla łańcucha API, emulacja)

Zmiana jest w PR #1610 (`similar` po publicznym numerze, numer na UUID jednym zapytaniem po unikalnym indeksie
PostgreSQL). Nie jest wdrożona. Efekt zmierzono emulacją łańcucha z poda sklepu przez Varnisha: naprzemiennie wariant
dzisiejszy (`views` → `similar` → `offers`) i równoległy (`views` ∥ `similar` → `offers`), na produktach użytych raz.

| Warunki | Łańcuchy | Dziś p50 / p95 | Równolegle p50 / p95 | Zmiana p50 |
|---|---|---|---|---|
| cichy host (bez obciążenia k6) | 2 × 2 650 | 90 / 318 ms | 70 / 254 ms | −20 ms (−22%) |
| SA2-08 (A, 0,8) | 2 × 380 | 2 416 / 4 375 ms | 1 707 / 3 262 ms | −29% |
| SB2-10 (B, 1,0) | 2 × 383 | 2 923 / 5 046 ms | 1 975 / 3 943 ms | −32% |
| SA2-10 (A, 1,0) | 2 × 415 | 4 646 / 6 037 ms | 3 298 / 4 283 ms | −29% |

- Pod przeciążeniem 35–57% łańcuchów miało błąd (503 jednego z wywołań) w obu wariantach jednakowo. Czasy liczone
  z łańcuchów bez błędu.
- Emulacja mierzy łańcuch API, a nie render strony. Zmiana nie zmniejsza CPU (te same żądania). Czas renderu po wdrożeniu
  nie jest zmierzony.

### 7.5. Łączny efekt

Nie zmierzony. Pomiar wymaga wdrożenia PR #1610 i zmiany liczby shardów w kodzie, czyli merge'a i decyzji właściciela
o odstępstwie od specyfikacji wyszukiwania. Dzienne przebiegi nasycały węzeł także bez tych zmian, więc ocena progu
poziomu podstawowego wymaga nocnego okna.

### 7.6. Stan serwera po kontynuacji

Alias `products` na świeżym indeksie z 1 shardem (`products_20261222130838803_56a012`, zbudowanym przez `reindex`
o 14:08–15:00, potem z zapisami workerów), indeksy z 4 shardami i kopia testowa usunięte. `worker-indexing` 4 repliki,
ruch demo włączony, konta testowe panelu wyłączone, CronJoby wznowione, `shop` Synced/Healthy, release `4449ed1f`.
Pierwsze żądanie strony głównej po oknie zwróciło 503 (zimny cache po reindeksacji), kolejne 200.

## 8. Kontynuacja 2026-12-22 (popołudnie, 16:30–18:30)

Decyzje właściciela: kierunek 4 shardów przyjęty, bez pogorszenia jakości wyszukiwania (identyczna kolejność
„Trafność” nie jest wymagana); porównać zwykły ranking z `dfs_query_then_fetch` pod względem jakości, CPU i czasu;
przywrócić dokładność marek bez nowych mechanizmów; dokończyć PR #1610 z kosztem zapytania PostgreSQL; zmierzyć
koszt renderu Next.js przy równoważnym obciążeniu backendu; zaplanować jedno końcowe okno nocne.

### 8.1. Ranking: zwykły na 4 shardach a `dfs_query_then_fetch` (ustalenie)

Kopia aktualnego indeksu podzielona `_split` na 4 shardy (blokada zapisu 6 s, ruch demo i CronJoby wstrzymane,
skasowane dokumenty usunięte, 10,4 GB jak źródło), 16:35–16:51. 889 fraz zbudowanych regułą modelu ruchu k6
z 38 763 wylosowanych nazw (100 szerokich, 300 średnich, 489 z ogona), zapytanie strony „Trafność” sklepu (24 wyniki).
Wzorcem jakości jest ranking jednego shardu, czyli stan dzisiejszy.

| Wariant | Wspólne pozycje top 24 z 1 shardem | NDCG@24 wobec 1 shardu | Ten sam pierwszy wynik | Identyczne top 24 |
|---|---|---|---|---|
| 4 shardy, zwykły | 24,5% (min. 4,2%) | 0,39 | 24,1% | 0 z 889 |
| 4 shardy, `dfs` | 100% | 1,00 | 100% | 644 z 644 |

Z 889 odpowiedzi `dfs` porównano 644: archiwum z wynikami ucięło się przy kopiowaniu z poda, a nie po stronie ES.
Zwykły ranking 4 shardów zmienia więc kolejność trzech czwartych pierwszej strony. Nazwy w katalogu demo mają bardzo
bliskie wyniki BM25, a różnice statystyk słów między shardami przestawiają je. `dfs` przywraca ranking jednego indeksu.

Koszt (te same 889 zapytań, 3 rundy, 4 i 8 żądań naraz, CPU JVM ES z `/proc`):

| Wariant | CPU ES na zapytanie, 4 / 8 naraz | Zapytania/s przy 8 naraz | p50 / p95 przy 8 naraz |
|---|---|---|---|
| 1 shard | 35,0 / 38,4 ms | 124,6 | 29 / 108 ms |
| 4 shardy, zwykły | 38,8 / 38,3 ms | 135,7 | 21 / 98 ms |
| 4 shardy, `dfs` | 40,4 / 39,1 ms | 134,4 | 24 / 94 ms |

- `dfs` kosztuje 2–4% CPU więcej niż zwykły ranking 4 shardów, a czas i przepustowość mieszczą się w rozrzucie rund.
- 4 shardy z `dfs` wobec 1 shardu przy 8 żądaniach naraz: przepustowość +8%, mediana −5 ms, p95 −14 ms, CPU na
  zapytanie +2%. Przy 4 żądaniach naraz CPU na zapytanie +15%, przepustowość +3%.
- Granice: w każdej rundzie 1 shard szedł pierwszy (pierwsza runda nosi ślady rozgrzewania), dzienny host bez sondy
  w tym pomiarze, więc wnioski opierają się na wszystkich trzech rundach naraz. Same zapytania strony, bez faset.

Decyzja w PR z 4 shardami: strony „Trafność” z frazą i podpowiedzi idą z `dfs`; pozostałe sortowania i lista podobnych
(`constant_score`) nie potrzebują statystyk słów.

### 8.2. Marki z `shard_size` (ustalenie)

Na tej samej kopii trzy ciężkie zapytania o fasety (1,0–1,4 mln trafień) i jedno średnie, w wariantach z `shard_size`
10 000 i bez niego:

- **Bez `shard_size`:** marki różnią się od 1 shardu w 3 z 6 zapytań (2–6 z ok. 22 kubełków,
  `doc_count_error_upper_bound` do 29 856). Fasety tokenów i liczba trafień są identyczne.
- **Z `shard_size` 10 000:** marki identyczne z 1 shardem w obu sprawdzonych zapytaniach, które je różnicowały.
  W trzecim wariant z `shard_size` nie przeszedł przez błąd skryptu pomiarowego (`shard_size` wstawiony także do
  filtra `terms`). Dokładność w kodzie sprawdzają testy równoważności z modelem jednego indeksu (2529 kryteriów,
  zielone na 4 shardach).
- **Koszt:** w najcięższej grupie (1,4 mln trafień) +10–16% czasu zapytania (465 → 538 ms i 413 → 454 ms), w pozostałych
  różnica w granicach szumu (20 powtórzeń na wariant). Katalog demo ma 312 marek i 1514 tokenów `attrs`, więc 10 000
  kubełków na shard to wszystkie.

### 8.3. Literówki i podpowiedzi na 4 shardach (przegląd PR, zweryfikowane)

Niezależny przegląd PR z 4 shardami wskazał, że `dfs` wyrównuje statystyki słów, a nie rozwinięcia słów:

- **Wyszukiwanie z literówkami** (`max_expansions` 20) wybiera rozwinięcia w każdym shardzie osobno. Wynik równa się
  jednemu indeksowi, dopóki słowo ma najwyżej 20 kandydatów. Na żywym indeksie 481 słów ze 400 fraz z literówką
  modelu ruchu ma najwyżej 5 kandydatów (mediana 1), więc na danych demo różnicy nie ma. Granica jest zapisana
  w specyfikacji wyszukiwania.
- **Podpowiedzi:** znalezisko odrzucone. Ostatnie słowo zapytania to jeden term pola prefiksów (`index_prefixes`,
  `ConstantScore(suggest._index_prefix:…)` w przepisanym zapytaniu), bez rozwijania.

### 8.4. Koszt dodatkowego zapytania PostgreSQL w PR #1610 (ustalenie)

`similar` po publicznym numerze zamienia go na UUID zapytaniem po unikalnym indeksie `catalog_product_public_id_key`
(Index Scan, 1 wiersz):

- w samym PostgreSQL 0,18 ms zimno i 0,04 ms ciepło (4883 losowe numery);
- z poda API przez DBAL aplikacji (3000 numerów, w tym sieć): mediana 0,29 ms zimno i 0,25 ms ciepło, p99 2,4
  i 2,0 ms (w trakcie innego pomiaru ES), CPU PHP 0,15–0,16 ms na zapytanie;
- zapytanie idzie tylko przy chybieniu Varnisha na `similar` (cache 60 s), na poziomie podstawowym ok. 10–13 razy na
  sekundę, czyli 0,002–0,005 vCPU, poniżej 0,2% kosztu strony produktu. Zysk łańcucha z sekcji 7.4 (−20 ms na cichym
  hoście) jest o dwa rzędy wielkości większy.

### 8.5. Koszt renderu Next.js przy tym samym obciążeniu backendu (ustalenie, diagnostyczne)

Metoda (17:32–17:58), bez zmian w aplikacji:

- **V1:** pod k6 w klastrze wysyła 10 stron/s przez 240 s prosto do Service `store` (bez Varnisha stron, więc każda
  strona to render). Mieszanka: po równo produkt, kategoria i wyszukiwanie, 2400 różnych adresów.
- **Zapis ruchu V1:** `varnishncsa` zapisuje każde żądanie sklepu do API przez Varnisha: chwilę, trafienie albo
  chybienie i pełny adres. Na czas pomiaru `vsl_reclen` podniesiono do 2048 B, bo długie adresy `product-offers` się
  ucinały; potem przywrócono 255 B.
- **V2:** po 60 s ten sam ciąg żądań odtworzony w tych samych odstępach, bez sklepu: trafienia do Varnisha, chybienia
  prosto do API. Backend dostaje tę samą pracę, a render nie zachodzi.
- **Para a i b:** różne adresy. Bramka zapisana przed pomiarem: sonda V1 i V2 różni się najwyżej o 20%, a średni
  `steal` węzła wynosi najwyżej 8%. Ruch demo i CronJoby były wstrzymane.

| Para | Sonda V1 / V2 | Węzeł V1 / V2 | Sklep V1 | ES V1 / V2 | API V1 / V2 | PostgreSQL V1 / V2 | Strona p50 / p95 |
|---|---|---|---|---|---|---|---|
| a (9590 żądań API) | 16 721 / 16 209 | 1,67 / 0,92 vCPU | 0,64 vCPU | 0,18 / 0,15 | 0,11 / 0,09 | 0,03 / 0,02 | 51 / 82 ms |
| b (9584 żądań API) | 15 588 / 16 335 | 1,79 / 1,10 vCPU | 0,63 vCPU | 0,18 / 0,15 | 0,16 / 0,14 | 0,08 / 0,05 | 65 / 143 ms |

Obie pary przeszły bramkę (`steal` 0,7–4,6%). Wnioski:

- **Render Next.js kosztuje 63–64 ms CPU na stronę.** Różnica zajętości węzła V1 − V2 wynosi 69–75 ms na stronę. Backend
  tych samych stron (ES, API, PostgreSQL, Varnish) zużył 37–48 ms, czyli render to ok. 60% CPU wyrenderowanej strony
  w tej mieszance.
- **Przełożenie na poziom podstawowy:** 50 widoków/s, które nie trafiają w cache HTML Varnisha, to ok. 3,2 vCPU samego
  renderu. Poziom podstawowy mierzony w nocy zajmował łącznie ok. 7 vCPU (sekcja 1), więc render jest jego
  największą pozycją, większą niż Elasticsearch. To ekstrapolacja z mieszanki 1:1:1, nie z mieszanki k6.
- **Granice:** w V1 backend jest o 0,02–0,03 vCPU droższy niż w V2 (ES, API i PostgreSQL po kilkanaście procent).
  Odtworzenie nie zawiera wywołań sklepu do API z pominięciem Varnisha (`API_INTERNAL_URL`), a pod k6 sam zużywa
  0,03–0,06 vCPU. Stan cache Varnisha zależy od przebiegu (trafienia API 50–68%), ale V2 odtwarza dokładnie wzór
  trafień swojego V1.
- Zmiany architektury frontendu nie są w zakresie (decyzja właściciela). Wynik wyznacza, ile kosztuje render, a nie
  gdzie go obniżyć.

### 8.6. Plan końcowego okna nocnego

Cel: stabilna pojemność obecnego serwera po wdrożeniu przyjętych zmian, porównywalna z przebiegami L06–L10 z nocy
21/22.12.

**Przed oknem (zgoda właściciela na każdy krok):**

1. Merge do `develop` PR #1610 i PR z 4 shardami (po zielonym `quick`), promocja `develop` do `main`. Zakres promocji
   to oba PR-y, #1606 (telemetria ASH), #1608 i ten raport. `checks` i `e2e` muszą być zielone.
2. Po wdrożeniu `make -C infra/k8s reindex` na worf.pl: nowy indeks ma 4 shardy. Na czas budowy 24 workery
   indeksowania, potem 4. Trwa ok. 45 min, a sklep działa w tym czasie na starym indeksie. Purge stron jak po każdym
   wdrożeniu.

**Stan na start (sprawdzany skryptem, inaczej okno się nie zaczyna):**

- Rewizja: wdrożony commit, `shop` Synced/Healthy, alias `products` na indeksie z 4 shardami, bez trwającego scalania
  segmentów.
- Repliki jak w nocy 21/22: sklep 4, kasa 2, API 1 (32 workery), `worker-indexing` 4.
- Ruch demo i CronJoby wstrzymane, konta testowe panelu włączone na czas okna. Bez profilera, slowlogu i trace'ów.

**Przebiegi** (narzędzie i ustawienia jak L06–L10: `measure`, `capacity`, `basic`, `DISCOVER_PRODUCTS=600`, 600 s,
nowe ziarno w każdym przebiegu):

1. rozgrzanie: skala 0,4, 600 s, poza wynikiem (Varnish i cache ES po reindeksacji, stan jak przed L06);
2. skala 0,6, 0,8 i 1,0;
3. najwyższa zaliczona skala jeszcze dwa razy. Gdy żadna nie przechodzi, dwa razy 0,6.

**Bramka każdego przebiegu, zapisana przed oknem:**

- sonda procesów najwyżej ±15% od mediany sond okna, średni `steal` najwyżej 5%, żaden Job w przestrzeni nazw;
- przebieg spoza bramki powtarzam raz na końcu okna;
- poziom uznaję za stabilny, gdy przechodzą wszystkie trzy przebiegi tej skali.

Czas: ok. 75 min plus powtórki. Po oknie wszystko wraca jak po nocy 21/22: ruch demo, CronJoby, konta testowe
wyłączone, kontrola zdrowia.

### 8.7. Stan serwera po kontynuacji

Bez zmian w konfiguracji: alias `products` na indeksie z 1 shardem, kopia `test_rank4` usunięta, `vsl_reclen`
przywrócony (255 B), pod pomiarowy usunięty, CronJoby i ruch demo wznowione. `api.worf.pl/health` `ok` z wydaniem
`4449ed1f`, sklep i panel 200.

## 9. Końcowe okno nocne 2026-12-22/23 (23:56–04:09)

Zgoda właściciela: merge PR #1609–#1611, promocja do `main`, przebudowa indeksu z 24 workerami i jedno okno pomiarowe.
Kryterium: najwyższa skala, która przechodzi trzy razy. Gdy jej powtórzenia nie przechodzą, sprawdzana jest
powtarzalność niższej skali.

### 9.1. Stan przed oknem

- Promocja #1612 (kandydat `e06749bf8`, `checks` i `e2e` zielone), `main` `19d36a196`, wdrożenie zakończone sukcesem.
  W zakresie: PR #1609 (ten raport), #1610 (strona produktu) i #1611 (4 shardy, `dfs`, `shard_size` marek).
- `make -C infra/k8s reindex` 22:46–23:40: 24 workery indeksowania na czas budowy, potem 4. Indeks z 4 shardami ma
  40 073 198 dokumentów Lucene i 11,9 GB. Budowa szła z prędkością 2 500–3 000 dokumentów/s, wobec ok. 4 600 na 1 shardzie.
  Stary indeks z 1 shardem został zastąpiony.
- Na start okna skrypt sprawdzał wydanie, alias z 4 shardami i repliki: sklep 4, kasa 2, API 1, `worker-indexing` 4.
  Na czas okna wyłączono ruch demo, zawieszono CronJoby i włączono konta testowe panelu.
- Próba na sucho (22:17–22:26) sprawdziła każdy wyzwalacz skryptu: sondę, cięcie W13, bramkę (odrzuciła przebieg ze
  `steal` 10,8% i przebieg z sondą −21,5%) i przywrócenie stanu.

### 9.2. Przebiegi

Narzędzie i ustawienia jak L06–L10: `measure`, `capacity`, `basic`, `DISCOVER_PRODUCTS=600`, 600 s, nowe ziarno w każdym
przebiegu. Bramka zapisana przed oknem: sonda najwyżej ±15% od mediany sond okna, średni `steal` najwyżej 5%.

| Przebieg (godzina) | Skala | Sonda | `steal` | Węzeł | Bramka | Wynik k6 | Produkt p50 / p95 | Wyszukiwanie z filtrem p50 / p95 | Błędy przeglądania |
|---|---|---|---|---|---|---|---|---|---|
| W04 (23:56) | 0,4 | −1,8% | 8,2% | 6,49 vCPU | poza | nie | 177 / 812 ms | 333 / 1 073 ms | 1,53% |
| W04r (00:08) | 0,4 | −21,9% | 8,9% | 6,09 vCPU | poza | nie | 143 / 425 ms | 268 / 711 ms | 0,01% |
| W04rr (00:26) | 0,4 | +0,5% | 8,7% | 6,13 vCPU | poza | nie | 141 / 390 ms | 264 / 668 ms | 0,07% |
| L06 (00:38) | 0,6 | −28,0% | 6,8% | 7,75 vCPU | poza | nie | 554 / 1 991 ms | 777 / 2 286 ms | 7,94% |
| L06r (00:51) | 0,6 | −27,6% | 7,6% | 7,72 vCPU | poza | nie | 478 / 1 833 ms | 694 / 2 002 ms | 6,86% |
| L08 (01:10) | 0,8 | −3,8% | 5,8% | 7,92 vCPU | poza | nie | 1 533 / 6 107 ms | 1 598 / 6 043 ms | 16,56% |
| L10 (01:25) | 1,0 | +9,3% | 7,8% | 7,91 vCPU | poza | nie | 2 847 / 6 970 ms | 2 897 / 6 830 ms | 17,52% |
| P04 (01:41) | 0,4 | +6,7% | 3,7% | 5,39 vCPU | w | nie | 100 / 274 ms | 205 / 498 ms | 0% |
| P03 (01:56) | 0,3 | +3,8% | 8,3% | 4,83 vCPU | poza | nie | 82 / 282 ms | 177 / 521 ms | 0% |
| P03r (02:21) | 0,3 | +8,0% | 1,5% | 3,90 vCPU | w | **tak** | 63 / 125 ms | 133 / 261 ms | 0% |
| R03-1 (02:36) | 0,3 | +8,3% | 1,2% | 3,77 vCPU | w | **tak** | 64 / 126 ms | 127 / 281 ms | 0% |
| R03-2 (02:52) | 0,3 | +5,6% | 1,2% | 3,80 vCPU | w | **tak** | 62 / 123 ms | 133 / 270 ms | 0% |
| Q04-1 (03:09) | 0,4 | +7,8% | 1,7% | 4,95 vCPU | w | **tak** | 79 / 185 ms | 162 / 348 ms | 0% |
| Q04-2 (03:24) | 0,4 | +4,3% | 1,4% | 4,76 vCPU | w | **tak** | 72 / 174 ms | 159 / 363 ms | 0% |
| Q04-3 (03:40) | 0,4 | +6,3% | 1,6% | 4,76 vCPU | w | **tak** | 75 / 170 ms | 154 / 384 ms | 0% |
| Q06-1 (03:56) | 0,6 | +5,0% | 2,9% | 7,13 vCPU | w | nie | 170 / 1 253 ms | 387 / 1 558 ms | 2,54% |

Progi: produkt p50 < 80 ms i p95 < 250 ms, wyszukiwanie z filtrem p50 < 200 ms i p95 < 500 ms. Świeżość ceny p95
w zaliczonych przebiegach wynosiła 7,1–7,6 s (próg 10 s), a zamówienia, koszyk i zmiany cen mieściły się w progach.

**Zmiany zasad w trakcie okna (moja decyzja, 01:04):**

- **Powód:** host miał od początku okna `steal` 6–9%, wobec 0,3–3,4% poprzedniej nocy. Bramka odrzucała więc każdy
  przebieg.
- **Nowa zasada liczenia:** przebieg, który przechodzi progi, liczy się mimo bramki, bo szum hosta wyniki tylko
  pogarsza. Nieudany przebieg liczy się tylko w bramce, a poza nią powtarzam go raz po 10 min.
- **Kolejność:** po 1,0 skale schodzą od 0,4 w dół, aż jedna przejdzie trzy razy.
- **Sonda:** idzie 180 s po przebiegu, a nie 10 s. Sonda zaraz po przeciążonym przebiegu wychodziła o 28–35% niżej,
  bo workery dokańczały zaległość (L06, L06r).
- **Dodatkowe przebiegi:** po ustaleniu stabilnego 0,3 o 02:04 host się uspokoił (`steal` 1–2%). Dołożyłem więc trzy
  przebiegi 0,4 i jeden 0,6, czego nie było w planie.

### 9.3. Wynik i porównanie z 1 shardem (ustalenie dla wydania, hipoteza dla przyczyny)

**Stabilna pojemność wydania `19d36a196` na tym serwerze:**

- **0,3 poziomu podstawowego**: 15 widoków/s, 1,5 zamówienia/s, 15 zmian/s, 4,5 zimnego listingu/s. Trzy przebiegi
  z rzędu w bramce, węzeł zajęty w 47%.
- **0,4 na cichym hoście**: 20 widoków/s, 2 zamówienia/s, 20 zmian/s, 6 listingów/s. Trzy przebiegi z rzędu przeszły
  przy `steal` 1,4–1,7%. P04 w bramce, przy `steal` 3,7%, nie przeszedł: pojedyncze błędy żądań, mediana strony
  produktu 100 ms, mediana wyszukiwania z filtrem 205 ms.
- **Zapas przy 0,4 jest mały:** mediana strony produktu wynosiła 72–79 ms przy progu 80 ms.
- **Skala 0,6 nie przechodzi:** węzeł zajęty w 89%, PSI cpu 74%, błędy przeglądania 2,5%.

Ta sama skala, ten sam scenariusz, wydanie z 1 shardem z nocy 21/22.12 wobec 4 shardów z tej nocy:

| Przebieg | Indeks | `steal` | Węzeł | ES | Sklep | API | PostgreSQL | Wynik k6 |
|---|---|---|---|---|---|---|---|---|
| R2c (21.12, 0,4) | 1 shard | 0,4% | 3,13 vCPU | 0,83 | 0,51 | 0,41 | 0,26 | przechodzi |
| R2b (21.12, 0,4) | 1 shard | 3,4% | 4,16 vCPU | 1,07 | 0,69 | 0,53 | 0,36 | nie |
| Q04-1–3 (0,4) | 4 shardy, `dfs` | 1,4–1,7% | 4,76–4,95 vCPU | 1,88–1,93 | 0,63–0,67 | 0,52–0,54 | 0,35–0,39 | przechodzi |
| L06 (22.12, 0,6) | 1 shard | 0,3% | 4,22 vCPU | 1,15 | 0,75 | 0,58 | 0,37 | przechodzi |
| Q06-1 (0,6) | 4 shardy, `dfs` | 2,9% | 7,13 vCPU | 2,69 | 1,11 | 0,86 | 0,59 | nie |

Wnioski:

- **Sklep, API i PostgreSQL** kosztują przy 0,4 tyle samo co w R2b. Elasticsearch zużywa o 0,8 rdzenia więcej
  (+78%). Liczba wyszukiwań jest taka sama: 46,5 na s w R2b wobec 48 na s (191,9 zapytań shardów na s / 4).
  CPU ES na wyszukiwanie wzrosło z 22,7 do ok. 39,6 ms.
- **Wobec cichego R2c** ES jest 2,3 raza droższy, a pozostałe usługi o ok. 30%, czyli tyle, ile wynosi wpływ hosta
  między R2b a R2c.
- **Przeliczone na poziom podstawowy** (ekstrapolacja liniowa) 4 shardy dokładają ok. 2 rdzeni. Zajętość węzła ok. 62%,
  przy której progi zaczynają się łamać, wypada przy ok. 0,4 zamiast przy ok. 0,7 (L06 52,8%, L08 66,6%).
- **Co odpada jako przyczyna:** stałe koszty po stronie indeksu. Pomiar statystyk węzła w Q06-1 (5 min): budowa
  globalnych porządków (global ordinals) 0,007 rdzenia, odświeżanie 0,045 rdzenia. Scalanie segmentów było pomijalne,
  indeksowanie trwało ok. 10 dokumentów/s.
- **Gdzie jest koszt:** w fazie zapytania, którą każdy z 4 shardów wykonuje osobno. Czas zapytania na shard wynosi
  20,6 ms, łącznie ok. 82 ms pracy shardów na wyszukiwanie, wobec 16,4 ms na 1 shardzie.
- **Sprzeczność z 8.1, gdzie 4 shardy z `dfs` kosztowały tylko 2–15% więcej:** tam były same zapytania strony
  „Trafność”, a tu cały ruch k6: fasety szerokich fraz, podpowiedzi, listingi i lista podobnych.
- **Czego nie rozdzielono (hipotezy):** stały koszt na shard w agregacjach faset (tokeny z `size` 10 000, ok. 4 razy
  więcej segmentów do przejścia), druga runda zapytań `dfs` przy rozwijaniu literówek i koszt `shard_size`.
- **Brakujący pomiar:** z jednym zmienionym czynnikiem, czyli kopia indeksu z 1 shardem (`_shrink`) na tym samym
  wydaniu. Wymaga zamiany aliasu i ponownej przebudowy indeksu. Nie wykonałem go bez wyraźnej zgody właściciela.

### 9.4. Render Next.js: zużycie rzeczywiste a ekstrapolacja

- **Rzeczywiste zużycie przy 0,4:** procesy `store` zużywały 0,63–0,67 rdzenia, czyli ok. 13% CPU węzła. Sklep
  wyrenderował 14,7–15,0 strony/s z 21,9 strony/s, a resztę obsłużył cache HTML Varnisha (32–33% trafień). Wychodzi
  42–45 ms CPU procesu `store` na wyrenderowaną stronę.
- **Górna granica:** ta liczba obejmuje też żądania sklepu inne niż strony. Przy 0,3 wychodzi 39–43 ms.
- **Ekstrapolacja przy 100% chybień cache:** 63,5 ms z pomiaru diagnostycznego 8.5 razy 21,9 strony/s daje 1,39
  rdzenia przy 0,4 i ok. 3,2 rdzenia przy pełnym poziomie podstawowym.
- **Przy dzisiejszych trafieniach** render przy pełnym poziomie zająłby ok. 1,6–1,7 rdzenia. To ekstrapolacja liniowa
  z 0,4.
- **Różnica 63,5 a 42–45 ms:** 8.5 liczył mieszankę 1:1:1 produkt, kategoria i wyszukiwanie oraz różnicę zajętości
  całego węzła. Mieszanka k6 ma więcej tańszych stron.

### 9.5. Stan wymagań

| Wymaganie | Poziom podstawowy | Zmierzone stabilnie | Stan |
|---|---|---|---|
| Widoki stron | 50/s | 15/s (20/s na cichym hoście) | niespełnione |
| Zamówienia | 5/s | 1,5/s (2/s) | niespełnione |
| Zmiany cen i stanów | 50/s | 15/s (20/s) | niespełnione |
| Zimne listingi | 15/s | 4,5/s (6/s) | niespełnione |
| Świeżość p95 < 10 s | – | 7,1–7,6 s przy 0,3 i 0,4 | spełnione w zaliczonych skalach |
| Progi czasu odpowiedzi | – | spełnione do 0,4 na cichym hoście | – |

Poziom ambitny jest trzy razy cięższy od podstawowego i nie był mierzony.

### 9.6. Pozostałe ograniczenia

1. **CPU węzła:** wszystkie skale od 0,6 wzwyż nasycają 8 vCPU. Progi łamią się powyżej ok. 62% zajętości
   węzła (Q04 59–62% przechodzi, P04 67% nie), z powodu serii i kolejek.
2. **4 shardy kosztują ok. 0,8 rdzenia ES przy 0,4** (9.3). Ich zalety z dnia 22.12, czyli 2,5–3,5 raza krótsze
   zapytanie o fasety na pełnym węźle, nie przełożyły się na wyższą pojemność.
3. **Host współdzielony:** od 23:56 do ok. 02:20 `steal` wynosił 6–9%. Wtedy nawet 0,4 nie przechodziło (W04, W04r,
   W04rr), a pojemność spadała poniżej 0,4.
4. **Strona produktu:** mediana 72–79 ms przy progu 80 ms już przy 0,4.
5. **Render sklepu:** 42–45 ms CPU na wyrenderowaną stronę i 32% trafień cache HTML przy tym modelu ruchu. Zmiany
   architektury frontendu nie są w zakresie.

### 9.7. Operacje na serwerze i stan po oknie

- **Przywrócone o 04:09:** ruch demo włączony, CronJoby wznowione, konta testowe panelu wyłączone. Żaden Job pomiarowy
  ani sampler nie został.
- **Stan serwera:** repliki jak przed oknem. Alias `products` jest na indeksie z 4 shardami
  `products_20261222214701264_9a84e4`.
- **Kontrola zdrowia:** `api.worf.pl/health` zwraca `ok` z wydaniem `19d36a196`, a sklep, kategoria i panel
  odpowiadają 200.
- **Dane surowe i skrypty:** `~/perf-out/root-cause-2026-12-21/final/`.

## 10. Porównanie 1 i 4 shardów na tym samym wydaniu (2026-12-23, 9:10–12:08)

Zgoda właściciela: porównanie na worf.pl z przełączeniem aliasów i odtworzeniem spójnego indeksu, to samo wydanie,
jedno okno, skale 0,4 i 0,6, porównywalny stan cache, kryteria ważności bez zmian w trakcie. Plan, bramkę i kryterium
decyzji zapisałem przed startem (`~/perf-out/root-cause-2026-12-21/final/ab-plan.md`, 9:10) i nie zmieniałem ich.

### 10.1. Metoda

- **Wydanie:** `19d36a196`. B oznacza 4 shardy, A 1 shard. Oba warianty mają te same dokumenty, mapping
  i ustawienia (odświeżanie 5 s, bez replik).
- **Kolejność bloków:** B1, A1, A2, B2, w każdym najpierw 0,4, potem 0,6. Narzędzie i ustawienia jak w sekcji 9.
- **B1:** indeks aktywny, zbudowany przez `make reindex` 22.12 o 22:46–23:40, od tamtej pory z zapisami workerów.
- **Przełączenia:** robione przy `worker-indexing` 0 i blokadzie zapisu źródła.
  - B→A przez `_shrink`, potem scalanie kopii do 16 segmentów (tyle, ile shard B1).
  - A→B przez `_split` i `_forcemerge?only_expunge_deletes=true`.
  - Licznik zapisów źródła był równy przed i po obu kopiach, liczba produktów równa (10 000 191). Oba aliasy przenoszone
    atomowo.
- **Spójność z PostgreSQL:** kolejka indeksowania była pusta przed każdym przełączeniem, a `failed` miał stale 227
  wiadomości. Wszystkie zmiany cen w `failed` pochodzą z 22.12, sprzed przebudowy indeksu.
- **Varnish:** bez czyszczenia, bo treść obu wariantów jest identyczna. Trafienia stron produktu wynosiły 27,8–29,4%
  we wszystkich przebiegach.
- **Bramka (jak w sekcji 9, bez zmian):** sonda ±15% od mediany okna, `steal` najwyżej 5%. Przebieg spoza bramki
  powtarzany raz po 10 min. Powtórzenie spoza bramki wyklucza przebieg z decyzji.
- **Kryterium przewagi 1 sharda, zapisane przed startem**, na obu skalach:
  - średnie CPU węzła i ES w A niższe niż w B o więcej niż rozrzut wariantu;
  - wynik k6 A nie gorszy niż B.

### 10.2. Wyniki

| Przebieg | Wariant (segmenty) | `steal` | Węzeł | ES | Produkt p50 / p95 | Wyszukiwanie z filtrem p50 / p95 | Wynik k6 |
|---|---|---|---|---|---|---|---|
| B1-04 | 4 shardy (13–18 na shard) | 1,8% | 5,00 vCPU | 1,94 | 82 / 193 ms | 175 / 401 ms | nie (mediana produktu) |
| A1-04 | 1 shard (16) | 3,6% | 4,75 vCPU | 1,40 | 89 / 201 ms | 199 / 488 ms | nie (mediana produktu) |
| A2-04 | 1 shard (16) | 4,7% | 4,66 vCPU | 1,28 | 84 / 199 ms | 178 / 481 ms | nie (mediana produktu) |
| B2-04 | 4 shardy (2 na shard) | 2,0% | 4,41 vCPU | 1,49 | 74 / 161 ms | 150 / 334 ms | nie (pojedyncze błędy kategorii, 0,06%) |
| B1-06 | 4 shardy (13–18) | 3,8% | 7,29 vCPU | 2,73 | 229 / 1 152 ms | 460 / 1 445 ms | nie |
| A1-06 | 1 shard (16) | 3,7% | 6,19 vCPU | 1,82 | 120 / 414 ms | 272 / 1 024 ms | nie |
| A2-06, A2-06r | 1 shard (16) | 7,2%, 9,4% | 7,02, 7,53 vCPU | 2,00, 2,19 | – | – | poza bramką, wykluczony |
| B2-06 | 4 shardy (2) | 4,5% | 7,03 vCPU | 2,38 | 175 / 1 284 ms | 393 / 1 520 ms | nie |

### 10.3. Decyzja według kryterium: 1 shard nie potwierdził przewagi

- **Skala 0,4:** średnie CPU węzła jest równe, 4,71 vCPU w obu wariantach. ES w A zużywa o 0,38 rdzenia mniej, ale to
  mniej niż rozrzut B (0,45). Czasy odpowiedzi są w A gorsze: mediana produktu 84–89 wobec 74–82 ms, wyszukiwanie
  z filtrem p95 481–488 wobec 334–401 ms.
- **Skala 0,6:** żaden wariant nie przechodzi progów. Jedyny ważny przebieg A (A1-06) zużył o 0,8–1,1 vCPU mniej niż
  B i miał krótsze czasy. Drugi przebieg A był dwa razy poza bramką, więc tej skali nie da się rozstrzygnąć.
- **Wniosek:** 4 shardy zostają, PR wycofujący #1611 nie powstał. Pojemność z sekcji 9.3 (0,3, a na cichym hoście 0,4)
  pozostaje wynikiem PERF.

### 10.4. Co wyjaśnia różnicę z sekcji 9.3

- **Na tym samym wydaniu i w tym samym oknie** 1 shard oszczędza wobec świeżo zbudowanego indeksu z 4 shardami
  (B1) ok. 0,6 rdzenia ES przy 0,4. Dwie noce różniły się o 0,8 rdzenia, więc resztę wyjaśnia host i różne noce.
- **Ta sama liczba shardów, inny stan segmentów:** B2 miał po kopii tylko 2 segmenty na shard, wobec 13–18 w B1.
  Zużył o 0,45 rdzenia ES i 0,6 vCPU węzła mniej niż B1 i miał najkrótsze czasy w całym oknie.
  - To hipoteza, nie ustalenie: B1 i B2 dzieliły 2,5 godziny, a ich `steal` był podobny (1,8 i 2,0%).
  - Kopia B2 wyszła bardziej scalona, niż zakładał plan (`only_expunge_deletes` scalił prawie wszystko). B2 nie jest
    więc w pełni porównywalne z B1 ani z A (16 segmentów). Rozstrzygnięcie kryterium nie zależy od B2: przy 0,4 A ma
    gorsze czasy także od B1.
- **Granice:** po jednym ważnym przebiegu na wariant i skalę, z wyjątkiem 0,4 (po dwa). Dzienny host miał `steal`
  1,8–9,4%.

### 10.5. Stan serwera po porównaniu

- **12:08:** przywrócony zwykły stan (konta testowe panelu wyłączone, symulator ruchu demo i CronJoby wznowione).
- **12:11–12:58:** `make -C infra/k8s reindex` z 24 workerami, potem z powrotem 4.
  - Pierwsza próba o 12:08 nie ruszyła, bo działał Job `cart-purge-expired` uruchomiony przez wznowiony CronJob.
  - Alias `products` i `products-published` wskazują na `products_20261223111117660_d0ad37`: 4 shardy,
    10 000 191 produktów, 26 segmentów na shard.
  - Kopie z porównania i poprzedni indeks są usunięte.
- **Po przebudowie:**
  - `failed` bez zmian (227), kolejka indeksowania pusta;
  - repliki jak przed oknem, `health` ok na `19d36a196`;
  - sklep i panel odpowiadają 200.
