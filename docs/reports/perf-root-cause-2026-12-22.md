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
  na shard). Tego nie da się wyrównać bez kosztownego `dfs_query_then_fetch`.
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
