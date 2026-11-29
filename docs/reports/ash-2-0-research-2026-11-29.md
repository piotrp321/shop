# Research przed ASH 2.0: skuteczność, koszt i przyczyny problemów ASH 1.0 (2026-11-29)

Raport poprzedza projekt ASH 2.0. Niczego nie zmienia w procesie i niczego nie projektuje: zbiera dowody, przyczyny
i kierunki do decyzji właściciela. Rewizja: `main` `482d2e57`. Źródła zewnętrzne według stanu z 2026-11-29. Czasy
w czasie polskim.

Cel nadrzędny, względem którego oceniam ASH 1.0: jak najszybsze dostarczanie wysokiej jakości, skalowalnego
oprogramowania przez jednego doświadczonego programistę z Claude Code, przy jak najmniejszym koszcie tokenów, czasie
i ręcznym zarządzaniu agentami.

## 1. Wnioski w skrócie

1. **ChatGPT/Codex znajduje błędy po Claude w każdym epiku, ale w blisko połowie przypadków Claude ten błąd już
   widział.** W 12 epikach z zewnętrznym przeglądem potwierdzono 29 z 32 zgłoszeń. Dziesięć z nich wewnętrzny
   przegląd zgłosił, a sesja prowadząca odroczyła; trzy to kolejne wystąpienie klasy naprawionej w jednym miejscu;
   szesnastu nie zauważono. Regułę o odroczeniach dopisywano co najmniej pięć razy i wzorzec wracał po każdej
   zmianie. To problem konstrukcji (ta sama sesja prowadzi epik pod presją czasu i limitu i rozstrzyga, co odroczyć),
   nie brak instrukcji.
2. **Przewagi zewnętrznego przeglądu dowody nie przypisują modelowi.** Różni go to, że widzi cały diff, dostaje
   listę odroczeń z poleceniem ich podważenia i nie zna uzasadnień sesji. Nie różni go uruchamianie kodu ani wyższy
   effort (Codex pracował na `medium`). Sam ma fałszywe alarmy i przeoczenia. Badania pokazują, że pojedynczy
   recenzent LLM wykrywa najwyżej około jednej trzeciej znanych wad, więc kolejny niezależny przebieg może znaleźć
   następne; nie wynika z tego, że zawsze coś znajdzie. Gwarancji braku znalezisk nie daje żaden proces. Celem jest
   zmiana, w której kolejny niezależny przegląd nie znajduje istotnych błędów; pierwszy mierzalny krok to zero
   znalezisk znanych wcześniej wewnętrznie albo należących do już naprawionej klasy.
3. **Problemy wydajności nie zostały wykryte późno. Zostały wykryte wcześnie i wielokrotnie odroczone.** Ryzyko
   facetów na 10 mln produktów jest w specyfikacji SEARCH z 2026-11-05, hipotezy H1–H5 z liniami kodu w DEMO-DATA
   z 2026-11-13, a audyt z 2026-11-18 przewidział błąd 503 strony głównej, który zmierzono 2026-11-26. Proces nie ma
   niczego, co zamienia zapisane ryzyko w tani eksperyment: specyfikacje gorących ścieżek nie mają budżetów
   liczbowych, żaden etap nie pracuje na danych w skali, a reviewerzy nie mają kryterium wolumenu. Drugą przyczyną
   są decyzje o priorytetach, w tym polecenie z 2026-11-18, żeby nie inwestować dalej w skalę bez konkretnego
   powodu.
4. **Sama implementacja to mniejszość kosztu.** W rekordach epików rola `developer` to 46% wartości tokenów. W całej
   pracy od 2026-11-18 epiki to około 42% wartości tokenów, audyty i analizy 33%, a praca nad samym procesem (audyty
   ASH, zmiany procesu, retro) około 26%. Sześćdziesiąt procent zmergowanych PR-ów zmienia wyłącznie proces albo
   dokumentację.
5. **ASH jest przeinżynierowany w procedurze i pomiarze, a niedoinwestowany w weryfikację mechaniczną.** Jedyny
   mechanizm wymuszany przez platformę to CI z rulesetami; reszta to instrukcje, które model może pominąć. Poparcie
   w danych ma „mniej tekstu i ceremonii, więcej sprawdzeń, które się wykonują”. Ile warstw przeglądu jest
   potrzebnych, dane nie rozstrzygają: okrojony proces w ASYNC-INDEXING dał cztery potwierdzone znaleziska
   zewnętrzne, a epiki z pełnym procesem od jednego do sześciu, bez próby kontrolnej.
6. **Właściciel rzadko dostaje zbędne pytania o decyzje.** Z 218 jego wiadomości w sesjach prowadzących realne
   decyzje produktowe i architektoniczne to 12%. Najwięcej, 34%, to pytania o postęp z własnej inicjatywy, a blisko
   30% to zgody wymagane regułą i czynności, w których proces używa go jako przekaźnika: wklejanie zewnętrznego
   przeglądu, uruchamianie retro, przenoszenie informacji między sesjami.
7. **Równoległe sesje PERF blokowały się o jeden komputer i jeden serwer, nie o kod.** Z 186 wiadomości między
   sesjami 69% dotyczyło okien pomiarowych hosta. Pomiar wydajności jest z natury sekwencyjny na jednym zasobie,
   a program podzielono na epiki prowadzone przez osobne sesje.
8. **Zaakceptowany plan wymagał istotnej zmiany w 9 z 17 epików.** Część zmian to decyzje świadomie odłożone do
   pomiaru. Kosztowne były specyfikacje pisane przed pomiarem, który miał rozstrzygnąć, czy epik jest potrzebny.

## 2. Zakres i metoda

Research wewnętrzny objął definicję ASH 1.0 (`CLAUDE.md`, ADR `agentic-software-house.md`, agenci, skille, CI),
15 rekordów epików natywnych i 17 plików przebiegu (`~/.local/state/shop-metrics`), transkrypty 125 sesji od
2026-11-18 z subagentami, historię gita i metadane PR, wcześniejsze raporty z `docs/reports/` oraz 149 raportów
reviewerów wyciągniętych z transkryptów. Research zewnętrzny objął dokumentację Claude Code, blog inżynierski
Anthropic, preprinty i raporty z danymi z lat 2025–2026 oraz relacje praktyków.

Pracę wykonało siedem subagentów o rozłącznych zakresach (cztery analizy wewnętrzne, trzy zewnętrzne). Ich liczby
sprawdziłem wyrywkowo: sumy wartości i udziały ról z rekordów, katalog znalezisk zewnętrznego przeglądu, liczbę
zmian procesu w gicie, punkty chronologii PERF w gicie i audytach oraz dwanaście kluczowych cytowań zewnętrznych
pobraniem strony. Trzy cytowania wymagały korekty brzmienia i są podane w poprawionej wersji.

Oznaczenia: **[O]** obserwacja z dowodem, **[H]** hipoteza. „Wartość tokenów” to tokeny razy cennik API; nie jest
rachunkiem ani miarą zużycia limitu subskrypcji. Udział roli w wartości nie mówi, czy rola jest warta kosztu.

## 3. Gdzie idzie czas i tokeny

### 3.1 Wewnątrz epiku (15 rekordów natywnych, 93 zadania, 1383 USD wartości) [O]

| Rola | Udział w wartości | Mediana na epik (zakres) |
|---|---|---|
| `developer` | 46,2% | 47% (12–58) |
| sesja prowadząca | 28,1% | 26% (18–79) |
| `code-reviewer` | 16,5% | 17% (9–24) |
| `qa-adversarial` | 5,6% | 5% (0–23) |
| `ux-reviewer` | 2,5% | 1% (0–19) |
| `architecture-reviewer` | 1,1% | 1% (0–2) |

Czas ścienny do gotowości (łącznie 144 h): praca 44%, czekanie na człowieka 37% (głównie noce), przerwa komputera
7%, reszta 12%. Czekanie na CI nie jest mierzone w żadnym rekordzie natywnym.

Mediana na zadanie: 11 USD, 2,0 zlecenia `developer`, 1,5 przeglądu `code-reviewer`. W PERF-2B było 5,4 zlecenia
`developer` na zadanie.

Subagent `developer` miał 73,9 h czasu w transkryptach. Około 33 h to praca modelu, a 32 h (44%) to weryfikacja,
z czego 21,6 h to pętle czekania na wynik testów i E2E puszczonych w tle. Samo zapisywanie plików to około godziny.
Powtórzone uruchomienia testów i `make check` to tylko 2,2 h w 15 epikach. Narzędzie pomiaru nie widzi pętli
czekania, więc największa pozycja czasu wykonawcy jest poza metrykami.

### 3.2 Poza epikami (125 sesji od 2026-11-18, 4588 USD wartości) [O]

| Kategoria sesji | Udział w wartości | Udział Fable |
|---|---|---|
| audyty, analizy, raporty | 32,6% | 71% |
| prowadzenie epików z rekordem | 32,5% | 12% |
| prowadzenie epików bez rekordu (PERF-1, PERF-7, DEMO-SCALE) | 9,9% | 0% |
| przygotowanie epików (specyfikacja i plan) | 6,4% | 54% |
| operacje (worf.pl, pomiary) | 6,0% | 49% |
| zmiany procesu ASH i metryk | 5,6% | 53% |
| epiki AO z 2026-11-18 | 2,9% | 0% |
| retro | 2,0% | 1% |
| poprawki kodu poza epikiem | 1,9% | 10% |

- Rekordy epików obejmują 30% wartości tokenów. Pomiar ASH nie widzi pozostałych 70%.
- Praca nad samym procesem to około 1200 USD, czyli 26%: audyty i analizy ASH około 860 USD, zmiany procesu
  256 USD, retro 90 USD. Pozostałe audyty to audyty produktu (bezpieczeństwo, wydajność, funkcje).
- Rola `developer` w rekordach to 14% całej wartości od 2026-11-18. Epiki bez rekordu dokładają nieznaną część.
- Fable to 36,5% całej wartości, a w rekordach epików 9,5%.
- Zapis cache, czyli budowa i odbudowa kontekstu, to 35% całej wartości. Sesja prowadząca ma medianę 327 tys.
  tokenów kontekstu na żądanie; po przerwie dłuższej niż godzina odbudowała kontekst 136 razy.
- Klasyfikacja sesji jest ręczna; granica między audytem a zmianą procesu jest niepewna.

### 3.3 Git od 2026-11-18 (125 commitów squash na `main`) [O]

| Kategoria | Linie dodane | Commity |
|---|---|---|
| kod aplikacji bez testów (bez 44,8 tys. linii fixtures danych demo) | ok. 30,5 tys. | 25 |
| testy | 72,1 tys. | 26 |
| `docs/features` | 18,6 tys. (usunięte 8,1 tys.) | 90 |
| proces (`.claude`, `CLAUDE.md`, ADR, `tools/metrics` i pokrewne) | 18,9 tys. (usunięte 14,6 tys.) | 61 |
| `docs/reports` bez surowych danych | ok. 27 tys. | 24 |
| infra | 14,0 tys. | 29 |

PR-y zmieniające tylko proces albo dokumentację: 75 ze 125 (60%). PR-y z kodem aplikacji albo testami: 30 (24%).

### 3.4 Porównanie z AO [O]

Czas do gotowości na zadanie (ta sama definicja): mediana 1,73 h w AO i 1,03 h w epikach natywnych. Pozostałych miar
nie da się porównać, bo liczy się je inaczej. Pięć epików natywnych z ostatniego tygodnia ma 2,2–4,5 h na zadanie,
czyli więcej niż mediana AO.

## 4. Co wykrywa błędy i dlaczego ChatGPT znajduje je po Claude

### 4.1 Co dał każdy mechanizm [O]

| Mechanizm | Kto wymusza | Wynik w epikach natywnych |
|---|---|---|
| CI (`make check`, testy, E2E) i rulesety | platforma | jedyna twarda bramka; 169 przebiegów na końcowych PR-ach, mediana 10 na epik, ostatni przebieg 12,6 min `checks` i 14,3 min `e2e` |
| TDD z dowodem fazy RED | instrukcja | co najmniej 8 werdyktów blokujących wyłącznie za brak dowodu RED |
| `code-reviewer` na zadanie | instrukcja | 117 raportów, 44 blokujące; znajduje realne błędy (kasowanie danych przed sprawdzeniem przebiegu w ASYNC-INDEXING, okno wdrożenia w DELIVERY); 47 raportów podaje, że niczego nie uruchamiano; zaniża wagi |
| kontrola zadań `FAST` przez sesję | instrukcja | brak zapisu; przepuściła błąd strażnika pól w API-INPUT-2 |
| `qa-adversarial` | instrukcja | 14 przebiegów, 13 PASS; trafne ustalenia opisuje jako `Minor`, dwa z nich potwierdził później zewnętrzny przegląd; jedyny mechanizm pracujący na uruchomionym stosie i raz na danych w skali |
| `architecture-reviewer` | instrukcja | 9 przebiegów, 8 KEEP; jedno trafne ustalenie o niedowiedzionej gwarancji wydajności, nienaprawione do zewnętrznego przeglądu |
| `ux-reviewer` | instrukcja | 10 raportów; pracuje na szybkim lokalnym API, więc nie widzi wyścigów formularza |
| ocena odroczeń (pilotaż #917) | instrukcja | 3 przebiegi; w PRODUCT-DATA utrzymała błędne odroczenie, w API-INPUT-2 zewnętrzny przegląd i tak znalazł 3 nowe błędy |
| zewnętrzny przegląd (Codex, ChatGPT) | właściciel ręcznie | 12 epików, 32 zgłoszenia, 29 potwierdzonych, 28 naprawionych |
| `/sweep` i `tester` | właściciel ręcznie | brak przebiegów w epikach natywnych |
| `/retro` | właściciel ręcznie | 34 przyjęte poprawki procesu łącznie z erą AO; nie analizuje błędów po wdrożeniu ani wydajności produktu |

### 4.2 Zewnętrzny przegląd: 29 potwierdzonych znalezisk [O]

Klasy: logika, stan i współbieżność 12; ścieżka błędu i uszkodzone wejście 7; spójność reguł normalizacji 4; test,
który nie sprawdza tego, co deklaruje, 2; nieprawdziwe zdanie w dokumentacji 2; niezgodność ze specyfikacją 1;
wdrożenie 1. Żadne nie dotyczyło bezpieczeństwa. Jedno miało nieodwracalny skutek zewnętrzny (anulowanie sesji
u operatora płatności).

Co zrobił z nimi proces wewnętrzny:

| Los znaleziska wewnątrz ASH | Liczba |
|---|---|
| zauważone przez wewnętrzny przegląd i odroczone (9 razy przez sesję prowadzącą) | 10 |
| naprawiona jedna instancja, nie cała klasa | 3 |
| niezauważone | 16 |

W grupie niezauważonych powtarzają się trzy okoliczności: zlecenie przeglądu było zawężone albo przypadki testowe
brały się wyłącznie z tabeli w specyfikacji; zadanie `FAST` sprawdzała tylko sesja; proces okrojono na prośbę
o tempo (ASYNC-INDEXING: jeden wykonawca i jeden reviewer na pięć zadań, rdzeń bez TDD, bez QA i bez przeglądu
architektury). To współwystępowanie, nie przyczyna: cztery znaleziska ASYNC-INDEXING mieszczą się w zakresie od
jednego do sześciu, który miały epiki z pełnym procesem.

### 4.3 Czym zewnętrzny przegląd różni się od wewnętrznych

| Różnica | Ocena dowodów |
|---|---|
| cały diff epiku zamiast jednego zadania | silna [O]: 13 z 29 znalezisk widać dopiero przy całości albo przy liście odroczeń; sesja CART zapisała, że reviewer po poleceniu sprawdzenia całego pliku od razu znalazł dwa kolejne miejsca |
| zlecenie każe podważyć „Odroczone uwagi” | silna [O]: to jedyny mechanizm, który systematycznie kwestionuje decyzje sesji prowadzącej |
| brak wiedzy o uzasadnieniach sesji | wspierająca [O] |
| uruchamianie kodu | nie wyjaśnia różnicy [O]: Codex czasem uruchamiał testy, ChatGPT pracował statycznie i też trafiał |
| wyższy effort | dane przeczą [O]: Codex pracował z effort `medium`, raz `low` |
| inny model | [H], bez testu |
| brak instrukcji ASH w kontekście | [H] |

Dowód odwrotny [O]: zewnętrzny przegląd miał 2 fałszywe alarmy i 1 duplikat, a w trzech epikach przepuścił błąd tej
samej klasy, który znalazła potem sesja albo wewnętrzny reviewer. Codex sam zastrzega przy PR ze 179 plikami, że nie
daje gwarancji.

Zbieżność [O]: w jednym epiku druga runda zewnętrzna zwykle kończy się bez uwag. Między epikami zbieżności nie ma:
od pierwszego do ostatniego epiku z zewnętrznym przeglądem każdy dostał co najmniej jedno potwierdzone ustalenie,
mimo kolejnych reguł.

### 4.4 Co mówią badania

- Najlepsze systemy przeglądu wykrywają około jednej trzeciej znanych wad (CR-Bench-v2, listopad 2026). Na
  prawdziwych PR-ach F1 recenzentów LLM wyniosło 0,066 wobec 0,847 na wadach wstrzykniętych, skuteczność spada
  z rozmiarem diffu (F1 0,657 poniżej 10 linii, 0,043 powyżej 150), a błędy wydajnościowe są prawie niewykrywane
  (preprint 2606.15689, próba 150 przypadków, modele z początku 2026).
- Agregacja wielu przebiegów recenzji poprawia F1 o do 43,67% względem pojedynczego przebiegu (SWR-Bench). Inny
  preprint podaje, że drugi model dokłada głównie fałszywe alarmy. Dowody są sprzeczne.
- Nie znalazłem badania, które izoluje wpływ świeżego kontekstu albo przeglądu innym modelem niż autor na
  wykrywalność błędów w kodzie. Teza „ten sam model gorzej recenzuje własny kod” nie ma bezpośredniego dowodu.
- Agenci potrafią dopasowywać albo osłabiać testy; pomagają testy niezależne od wykonawcy. Kontrolowanego
  porównania test-first z test-after dla agentów w dużych repozytoriach nie znalazłem.

Wniosek łączny [H]: wyniki są zgodne z obrazem, w którym żaden pojedynczy przegląd nie jest kompletny, małe diffy
sprzyjają wykrywaniu błędów lokalnych, a widok całości sprzyja wykrywaniu klas i błędnych odroczeń. ASH 1.0 ma
pierwsze (przegląd zadania) i oddaje drugie zewnętrznemu narzędziu uruchamianemu ręcznie.

### 4.5 Ucieczki poza zewnętrzny przegląd [O]

Po merge'u wyszły głównie błędy uruchomienia na klastrze i w skali: kontrole `queue-check` i `rate-limit-check`
padające około 72 h pod polityką sieciową, limit Joba reindeksacji 6 h przy przebudowie trwającej 7,27 h, `verify`
niekończący się na profilu `server`. Żaden mechanizm nie uruchamia pełnego chartu z politykami sieciowymi ani danych
w skali; QA, UX i E2E pracują na seedzie z 191 produktami.

## 5. Dlaczego problemy architektury i wydajności wychodzą późno

### 5.1 Chronologia [O]

| Data | Zdarzenie |
|---|---|
| 2026-10-29 | `docs/vision.md` dostaje skalę 10 mln produktów jako wolumen, bez czasów odpowiedzi; dokument stwierdza, że takiego obciążenia nie uruchamia się lokalnie ani w demo; tego samego dnia powstaje limit klienta Elasticsearcha 2 s |
| 2026-11-05 | specyfikacja SEARCH wprowadza facety `nested` i zapisuje ryzyko: facety na 10 mln nie są potwierdzone; pomiar w epiku na 5000 produktów; przegląd widzi ryzyko i zgodnie z procesem je przepuszcza |
| 2026-11-13 | DEMO-DATA spisuje hipotezy H1–H5 z liniami kodu, w tym facety z limitem 2 s i przebudowę indeksu trwającą godzinami |
| 2026-11-18 | audyt na 1 mln produktów prognozuje listing całego katalogu na 5–6 s przy 10 mln i odpowiedź 503; właściciel poleca: do syntezy bez implementacji i bez dalszych inwestycji w skalę bez konkretnego powodu |
| 2026-11-25 | właściciel uruchamia generowanie profilu `server` przed optymalizacjami, żeby poznać rzeczywiste zachowanie |
| 2026-11-26 | pomiar potwierdza prognozę: strona główna zawsze 503 |

### 5.2 Przyczyny źródłowe

**Procesu [O]:**
- Żadna specyfikacja gorącej ścieżki nie ma liczbowego wymagania czasu ani przepustowości. Skala pojawia się jako
  zdanie „nie jest potwierdzone testami” w „Ryzykach”, co spełnia regułę z `CLAUDE.md` i niczego nie blokuje.
- Żaden agent ani skill nie ma kryterium, obowiązku ani narzędzia do sprawdzenia wydajności na danych w skali.
  `architecture-reviewer` ma wręcz oceniać mechanizmy „na zapas” jako zbędną złożoność. `/planner` nie podnosi
  ryzyka zadania z powodu wydajności.
- Przegląd ocenia diff, nie konfigurację domyślną. Postgres na ustawieniach domyślnych i tryb pracy API nigdy nie
  były przedmiotem decyzji.
- Testy planów zapytań z wyłączonym skanem sekwencyjnym przechodziły na kilku wierszach: dowodziły, że indeks może
  być użyty, nie że planista go wybierze.
- Zalecenia audytu trafiły do jednego zbiorczego zgłoszenia bez warunku „przed czym”. Naprawiono tylko pozycje
  z twardym warunkiem.
- `/retro` analizuje przebieg epiku, nie błędy produktu znalezione później.

**Priorytetów właściciela [O]:** kolejność po audytach (najpierw nadużycia, niezawodność kolejek, dostawa), polecenie
z 2026-11-18 i zapis w wizji, że obciążenia w skali się nie uruchamia.

**Sprzętu [O]:** pełny profil wymaga około 313 GB dysku i doby generowania; Mac ma 31 GiB pamięci dla Dockera,
serwer 8 vCPU i 22,9 GiB.

### 5.3 Co pokazuje program PERF

Etap A programu (porównanie modeli indeksu na 10 mln dokumentów w samym Elasticsearchu, około 2 h okna) rozstrzygnął
decyzję architektoniczną bez pełnego zestawu danych. Taki eksperyment był wykonalny 2026-11-05, kiedy projektowano
facety [H]. Badania są z tym zgodne: przegląd kodu przez LLM prawie nie wykrywa błędów wydajności, więc tej klasy
wad nie złapie żaden reviewer czytający kod; łapie ją pomiar. Elastic opisuje agenta optymalizującego, który bez
zatwierdzonego przez człowieka benchmarku i testu statystycznego raportuje szum jako zysk.

## 6. Dlaczego równoległe sesje się blokują

Dane pochodzą z programu PERF (2026-11-25 – 2026-11-29); wcześniejsze epiki funkcjonalne takich blokad nie
zapisały.

- **Jeden komputer do pomiarów [O].** Wynik pomiaru jest ważny tylko na nieobciążonym hoście, więc sesje szeregowały
  okna komunikatami „start okna / wstrzymane / koniec okna”. Z 186 wiadomości między sesjami 128 (69%) dotyczyło
  okien i pauz, 117 padło jednego dnia. Zamrożenie stosu nie zwalnia pamięci, przez co jeden pomiar PERF-1 przesunął
  się o dobę.
- **Jeden serwer [O].** Generowanie danych zajęło worf.pl na 24 h, przebudowa indeksu na ponad 7 h. Powstała pętla
  zależności: pomiar PERF-2B potrzebował limitów z PERF-1, a decyzje PERF-1 potrzebowały indeksu z PERF-2B.
- **Wspólny kod [O].** Specyfikacje PERF-2B i ASYNC-INDEXING pisano równolegle na tej samej klasie przebudowy
  indeksu; zadania ASYNC czekały dwa dni na merge PERF-2B i wymagały przeróbki planu.
- **Brak wspólnego stanu [O].** Koordynacja szła wiadomościami między sesjami i przez właściciela: jedna sesja
  rozesłała w kwadrans około 10 wiadomości z jego decyzjami, a on sam ręcznie pytał sesje o stan.

Przyczyna źródłowa [H]: program pomiarowy, sekwencyjny na dwóch zasobach, został podzielony na epiki zgodnie z zasadą
„jedna sesja prowadzi jeden epik”, bez żadnego mechanizmu kolejki do zasobu. Badania nad systemami wieloagentowymi
podają od +80,8% na zadaniu dającym się rozłożyć do −70% na planowaniu sekwencyjnym względem jednego agenta (nie są
to zadania programistyczne). Cursor opisuje dwudziestu agentów o przepustowości jednego do trzech z powodu blokad.

## 7. Dlaczego właściciel tak często się angażuje

### 7.1 Wiadomości właściciela w sesjach prowadzących (17 epików, 218 wiadomości) [O]

| Kategoria | Liczba | Udział |
|---|---|---|
| pytanie o postęp z własnej inicjatywy | 75 | 34% |
| koordynacja i przekazanie informacji (w tym 18 wklejonych przeglądów zewnętrznych, 7 poleceń uruchomienia retro) | 37 | 17% |
| start, zamknięcie, sprzątanie, odpowiedzi proceduralne, uwagi o limicie | 35 | 16% |
| zgoda wymagana regułą (merge, wdrożenie, operacja na serwerze) | 26 | 12% |
| decyzja architektoniczna | 21 | 10% |
| odblokowanie (limit, wyłączony komputer) | 8 | 4% |
| korekta błędu agenta | 7 | 3% |
| decyzja produktowa | 5 | 2% |
| zmiana zakresu | 4 | 2% |

- 56% wiadomości to inicjatywa właściciela, 32% to odpowiedź na pytanie agenta.
- Z 70 pytań agenta trzy dotyczyły spraw rozstrzygniętych w specyfikacji albo `CLAUDE.md`, a trzy stanu, który agent
  mógł sprawdzić sam.
- 17 z 21 decyzji architektonicznych padło w PERF i dotyczyło spraw świadomie odłożonych do pomiaru.
- W 50 z 75 pytań o postęp ostatnia wiadomość agenta mówiła „czekam” albo „trwa w tle”, zwykle bez godziny końca.
- W przygotowaniach (14 sesji, 65 wiadomości) właściciel w każdym przypadku poprawił dokumenty przed akceptacją,
  a w 7 z 14 wklejał zewnętrzny przegląd specyfikacji.

Klasyfikację robił jeden agent według okien czasowych. W sesjach PERF liczonych szerzej (29 sesji z przygotowaniem
i operacjami) druga analiza naliczyła 207 wiadomości właściciela, w tym 43 pytania o status.

### 7.2 Przyczyny [H]

- Z konstrukcji procesu wynika około 60 wiadomości: zgody, przekazywanie zewnętrznego przeglądu (sesja z definicji
  nie uruchamia Codexa), uruchamianie retro (skill niedostępny dla modelu), pytania proceduralne.
- Pytania o postęp wiążą się z brakiem widocznego stanu i przewidywanego końca długich operacji.
- Decyzje architektoniczne w PERF wynikają z natury pracy pomiarowej i z podziału programu na sesje.
- Liczba wiadomości rośnie z czasem trwania epiku, nie z liczbą zadań; epiki czterozadaniowe mają więcej wiadomości
  na zadanie niż ośmiozadaniowe, co wskazuje na stały narzut na epik. Próba jest mała.

## 8. Jak często zmieniają się zaakceptowane plany

Definicja istotnej zmiany: po akceptacji dodano zadanie niebędące poprawką przeglądu, usunięto albo przeniesiono
zadanie, albo zmieniono decyzję, kryterium lub bramkę.

- Istotna zmiana: 9 z 17 epików (53%). Tylko zadania naprawcze: 5. Bez zmian: 3. [O]
- Rodzaje w dziewięciu epikach (jeden epik może mieć kilka): błędne założenie albo zależność odkryta w trakcie 4,
  cięcie albo podział zakresu 4, decyzja świadomie odłożona do realizacji 3, zmiana wymagań przez właściciela 2. [O]
- W PERF specyfikacje PERF-3 (439 linii, dwie rundy) i PERF-6 (908 linii, trzy rundy) oraz raport PERF-4 powstały
  przed pomiarami, które miały rozstrzygnąć ich potrzebę; właściciel wyraził na to zgodę w tym samym PR, który
  dodał zasadę „epik tylko wtedy, gdy pomiar pokazuje potrzebę”. [O]
- Specyfikacja ASYNC-INDEXING została zmergowana 24 minuty po pomyśle, przed pomiarem przyczyny, którego zadanie 1
  nie ustaliło. Mimo to przebudowa asynchroniczna z czterema replikami szła 2026-11-29 z szybkością 1462 dokumentów
  na sekundę wobec 390 synchronicznie (przebieg trwał w chwili analizy). [O]

Relacje praktyków są zgodne co do kierunku: plany rzędu tysiąca linii rozjeżdżają się z kodem (HumanLayer), a długie
specyfikacje są droższe w przeglądzie niż kod (Böckeler). Rzetelnych danych o wpływie specyfikacji z góry na liczbę
wad i szybkość nie znalazłem.

## 9. Czy ASH jest przeinżynierowany

**Za [O]:**
- Instrukcje to około 395 KB: główny `CLAUDE.md` 238 linii, pliki aplikacji 551, 522 i 269 linii, ADR z „Przebiegiem
  epiku” 379 gęstych linii, agenci i skille do 444 linii na plik. Od tagu `ash-v1.0` główny `CLAUDE.md` urósł o 40%
  słów, ADR o 47%.
- Od 2026-11-18 pliki procesu zmieniło około 35 commitów na `main`, w tym kilkanaście z retro.
- Narzędzia procesu w repo to około 51 tys. linii Pythona z testami: pomiar 22,3 tys., skrypty skilli 11,6 tys.,
  bramka GitHub 7,9 tys., `tools/ash` 6,7 tys. (czyta tylko dane historyczne AO), pilotaż ewaluacji 2,5 tys. Kod
  źródłowy aplikacji bez testów to około 128 tys. linii.
- Część procesu istnieje dla pomiaru: stałe sekcje opisu PR czytane przez `metrics.py`, kontrola wersji procesu
  przed każdą falą zadań, obowiązkowe identyfikatory w opisach zleceń. Pomiar nie widzi natomiast 70% wartości
  tokenów, czekania na CI ani pętli czekania wykonawcy.
- Reguła o odroczeniach była dopisywana co najmniej pięć razy (#834, #868, #904 i #913 według audytu z 2026-11-24,
  potem pilotaż #917) i wzorzec wracał po każdej zmianie. To samo dotyczy reguły „zapis w toku” i „klasa zamiast
  instancji”.

**Przeciw [O]:**
- Wewnętrzni reviewerzy wykrywają realne, poważne błędy przed zewnętrznym przeglądem, a ponad jedną trzecią ucieczek
  wykryli, tylko je odroczono.
- Uproszczenie z 2026-11-18 (odejście od AO) wiąże się z krótszym czasem do gotowości na zadanie.

**Czego dane nie pokazują:** ile błędów złapałby proces bez którejkolwiek warstwy. Nie ma kontrfaktu. Okrojony proces
w ASYNC-INDEXING dał cztery potwierdzone znaleziska zewnętrzne, w tym trwałą blokadę sklepu po odtworzeniu kopii, ale
epiki z pełnym procesem miały ich od jednego do sześciu, więc ten epik nie jest dowodem ani za uproszczeniem, ani
przeciw niemu.

**Ocena [H]:** nadmiar jest w tekście procedury, w dopisywaniu reguł zamiast sprawdzeń i w aparacie pomiaru. Niedobór
jest w tym, co wykonuje się samo: poza CI żaden mechanizm jakości nie jest wymuszany, nie ma pętli pomiaru
wydajności ani uruchomienia w skali. Źródła zewnętrzne wskazują ten sam kierunek: Anthropic podaje, że usunął ponad
80% promptu systemowego Claude Code dla modeli generacji 5 bez mierzalnej straty w swoich ewaluacjach (bez
opublikowanych liczb) i że przeciążone `CLAUDE.md` i skille nadmiernie ograniczają model; dokumentacja zaleca cel
poniżej 200 linii na plik `CLAUDE.md` i przenoszenie tego, co musi się zdarzyć za każdym razem, do hooka, reguły
zakazu albo ustawienia; preprint o plikach `AGENTS.md` nie znalazł ogólnej poprawy skuteczności przy koszcie wyższym
o ponad 20%, z pożytkiem przy niestandardowych praktykach repozytorium.

## 10. Gdzie dowody przeczą założeniom

1. **„ChatGPT jest lepszy, bo znajduje błędy po Claude.”** Dowody wskazują warunki przeglądu, nie model. Prawie
   połowa znalezisk to decyzje sesji o odroczeniu albo niedokończone uogólnienie poprawki. Odwrotne przypadki
   istnieją. Czy inny model dokłada wartość ponad drugi niezależny przebieg Claude w tych samych warunkach, nie
   wiadomo: jedyny eksperyment (2026-11-24, jeden przebieg) nie odtworzył znaleziska Codexa żadnym z dwóch zleceń.
2. **„Wydajność wykrywamy późno.”** Wykryto ją wcześnie. Późno zapadła decyzja o działaniu, częściowo z wyboru.
3. **„Właściciel musi podejmować za dużo decyzji.”** Realnych decyzji jest mało. Obciążają go rola przekaźnika
   i brak widoczności postępu.
4. **„Im mniej agentów, tym lepiej; robotę robią skille.”** Wideo (kanał komercyjny) streszcza wystąpienie
   inżynierów Anthropic o jednym ogólnym agencie ze skillami zamiast wielu wyspecjalizowanych konfiguracji. Źródło
   nie mówi o subagentach do izolacji kontekstu. Późniejszy wpis Anthropic zaleca zwijanie subagentów do głównej
   pętli ze skillami i zostawia je przy równoległych zadaniach z osobnym oknem, rozdętym kontekście i sprzecznych
   instrukcjach; nie publikuje liczb. W ASH definicje ról to w większości procedury, więc teza dotyczy formy ich
   zapisu; nie jest dowodem, że niezależny przegląd w świeżym kontekście jest zbędny.
5. **„Proces jest wolny w implementacji.”** Praca agentów to 44% czasu do gotowości; resztę wyznaczają noce,
   czekanie na człowieka i długie operacje. Wewnątrz pracy wykonawcy największą pozycją jest czekanie na testy.
6. **„ASH jest przeinżynierowany.”** Tak w procedurze i pomiarze. Czy także w liczbie warstw weryfikacji, dane nie
   rozstrzygają (sekcja 9).

## 11. Mechanizmy: zachować, uprościć, zastąpić, usunąć

Każda pozycja to kierunek do decyzji w projekcie ASH 2.0, nie decyzja. Kolumna „podstawa” mówi, czy stoi za nią
obserwacja, czy hipoteza.

| Mechanizm | Kierunek | Podstawa |
|---|---|---|
| CI z rulesetami, merge przez właściciela, draft PR od początku | zachować | [O] jedyna twarda bramka |
| specyfikacja z numerowanymi kryteriami akceptacji | zachować, skrócić; dodać budżety liczbowe dla gorących ścieżek | [O] sekcja 5; [H] co do długości |
| QA na uruchomionym stosie | zachować; zmienić sposób rozstrzygania jego ustaleń | [O] trafne ustalenia z etykietą `Minor` |
| przegląd w świeżym kontekście przed merge'em | zachować co do zasady; zmienić zakres na całą zmianę z listą odroczeń | [O] sekcje 4.2 i 4.3 |
| zewnętrzny przegląd innym modelem | zachować jako pomiar i siatkę bezpieczeństwa do czasu, aż wewnętrzny przegląd w tych samych warunkach przestanie zostawiać znaleziska znane wcześniej | [O] 29 potwierdzonych |
| bramka pochodzenia treści z GitHuba | zachować (bezpieczeństwo, poza zakresem tego researchu) | — |
| rozstrzyganie odroczeń przez sesję prowadzącą | zastąpić rozwiązaniem strukturalnym (inny rozstrzygający albo domyślna naprawa konkretnej ścieżki błędu) | [O] 9 z 10 błędnych odroczeń, reguła dopisywana wielokrotnie |
| `code-reviewer` na każde zadanie `STANDARD` | uprościć: sprawdzić wariant z rzadszym przeglądem zadań i mocniejszym przeglądem całości | [H]; 16,5% wartości, 117 raportów; badania: małe diffy lepiej dla błędów lokalnych |
| dowód fazy RED z transkryptu, „Ujawnienie TDD” | uprościć: testy przed kodem dla logiki zostają, formalny dowód kolejności do oceny | [O] co najmniej 8 blokad tylko za proces; brak badań rozstrzygających |
| `architecture-reviewer` | zastąpić wczesną weryfikacją decyzji architektonicznych pomiarem; rola w obecnej postaci nie ma kryterium skali | [O] 8 z 9 KEEP, sekcja 5.2 |
| `/retro` po każdym epiku z poprawkami reguł | zastąpić przeglądem rzadszym, opartym na błędach, które uciekły; nową regułę przyjmować tylko jako sprawdzenie mechaniczne albo z usunięciem starej | [O] wzrost reguł bez zmiany wyniku |
| „Przebieg epiku” w ADR (4,8 tys. słów) | uprościć do krótkiej procedury; usunąć kroki służące wyłącznie pomiarowi | [O] objętość; [H] efekt |
| `CLAUDE.md` aplikacji po 500 linii | uprościć: reguły obszaru ładowane warunkowo, procedury jako skille | [O] zalecenie dokumentacji; [H] efekt |
| własne definicje ról jako agenci | uprościć: procedury jako skille, subagent tam, gdzie potrzebna izolacja kontekstu albo równoległość | [H]; zalecenie producenta bez liczb |
| `tools/metrics` (22 tys. linii) | uprościć do taniego zapisu czasu i wartości; dodać to, czego dziś nie widzi | [O] sekcja 3 |
| kontrola wersji procesu w `metrics.py` | do oceny po uproszczeniu instrukcji; rozwiązuje problem ładowania agentów z głównego checkoutu | [O] ADR |
| ręczne przekazywanie zewnętrznego przeglądu, uruchamianie retro, śledzenie CI przez właściciela | zastąpić krokiem wykonywanym przez sesję | [O] około 60 wiadomości |
| komunikaty między sesjami o okna hosta | zastąpić jedną kolejką do zasobu albo jedną sesją na zasób | [O] 128 wiadomości |
| `tools/ash`, pilotaż ewaluacji, odczyt danych AO w metrykach | usunąć po decyzji, czy dane historyczne AO są jeszcze potrzebne | [O] brak użycia w epikach natywnych |
| `/sweep` i `tester` | do decyzji: brak przebiegów w epikach natywnych | [O] |
| skill `integration` (444 linie) | sprawdzić, czy jest jeszcze używany; ADR opisuje go jako część AO | nie zweryfikowano |

## 12. Rozwiązania alternatywne

| Rozwiązanie | Idea | Koszt i ograniczenia | Dowody |
|---|---|---|---|
| natywne `/code-review` z poziomami effort i trybem `ultra` w chmurze | przegląd diffu jako forkowany subagent; `ultra` to przegląd wieloagentowy | `ultra`: 3 darmowe przebiegi, potem około 5–25 USD, 5–15 min, wersja podglądowa; producent nie podaje skuteczności | dokumentacja |
| hooki, reguły zakazu, ustawienia | deterministyczne wymuszenie zamiast instrukcji | w sesji z worktree ładują się z głównego checkoutu; hook typu prompt albo agent nie jest deterministyczny; wcześniejszą obserwację z tego repo, że hooki projektu nie działały w worktree aplikacji, trzeba sprawdzić ponownie | dokumentacja |
| natywne workflow (skrypt orkiestrujący subagentów) | deterministyczny przebieg wielu agentów | do 16 równoległych agentów domyślnie; duże zużycie limitu | dokumentacja |
| agent teams | zespół sesji z komunikacją | eksperymentalne, około 7× tokenów, odradzane przy zadaniach sekwencyjnych i wspólnych plikach | dokumentacja |
| automatyczne śledzenie PR (`/ship`, `/steward`, Auto-fix) | sesja sama pilnuje CI, konfliktów i komentarzy, bez merge'a | wymaga trybu auto | dokumentacja |
| planner, generator, ewaluator (Anthropic) | osobny krytyczny ewaluator z progami | 6 h i 200 USD wobec 20 min i 9 USD solo; wart kosztu tylko poza zasięgiem modelu solo; producent zaleca usuwać elementy, które przestały być potrzebne | wpis producenta, jedna aplikacja |
| „harness engineering” (OpenAI) | lintery architektury, krótki plik instrukcji jako spis treści, cykliczne sprzątanie | wymaga inwestycji w narzędzia; autorzy nie wiedzą, czy spójność architektury przetrwa | raport własny, około 1500 PR |
| planista i wykonawcy (Cursor) | hierarchia agentów w długich zadaniach | „biliony tokenów”, blokady, kod wymaga starannego przeglądu | raport własny |
| Spec Kit, Kiro, BMAD, OpenSpec | specyfikacja, plan, zadania jako pliki | dużo artefaktów; BMAD około 200 USD na cykl w jednym teście; krytyka za ceremonię przy małych zmianach | brak niezależnych pomiarów |
| superpowers | skille brainstorm, plan, TDD, przegląd dwustopniowy | właściciel zdecydował wcześniej nie używać tej wtyczki w projekcie | brak ewaluacji |
| pętla Ralph, Gas Town | stały prompt w pętli albo fabryka agentów | wysoki koszt tokenów; autorzy sami odradzają użycie bez nadzoru | relacje autorów |
| research, plan, implementacja (HumanLayer) | etapy z kompaktowaniem kontekstu | autorzy odeszli od planów rzędu tysiąca linii; „nie czytaliśmy kodu przez sześć miesięcy, źle się skończyło” | retrospektywa autora |
| benchmark jako pętla zwrotna agenta (Elastic) | człowiek zatwierdza benchmark, agent proponuje, weryfikator sprawdza statystycznie | bez kalibracji szumu agent raportuje pozorne zyski | wpis z danymi |
| funkcje dopasowania architektury, budżety wydajności w CI | automatyczne testy atrybutów jakości | wymaga danych w skali i stabilnego środowiska pomiaru | praktyka opisana, bez pomiaru wpływu |

Żadne z gotowych workflow nie ma niezależnego, kontrolowanego porównania na realnym projekcie. Instalacja któregoś
z nich w miejsce ASH nie ma oparcia w danych.

## 13. Rekomendacje jako podstawa projektu ASH 2.0

Kolejność według siły dowodów i oczekiwanego wpływu na cel. Każda wymaga decyzji właściciela; efekty oznaczone [H]
trzeba sprawdzić na epikach, a nie przyjąć.

1. **Zmienić miarę jakości procesu.** Zamiast „czy ChatGPT coś znalazł” liczyć osobno: znaleziska zewnętrzne znane
   wcześniej wewnętrznie, znaleziska z klasy już naprawionej i znaleziska nowe. Dwie pierwsze liczby mają cel zero
   i są w zasięgu procesu; trzecia nigdy nie spadnie do zera. Dziś: 10, 3 i 16 na 12 epików. [O]
2. **Rozdzielić prowadzenie epiku od rozstrzygania odroczeń.** Kolejne zdania instrukcji nie zadziałały; potrzebna
   jest zmiana tego, kto i w jakich warunkach decyduje. Ryzyko: więcej poprawek przed merge'em i dłuższy epik. [O]
   co do przyczyny, [H] co do efektu.
3. **Dać wewnętrznemu przeglądowi końcowemu warunki zewnętrznego:** cały diff, lista odroczeń w brzmieniu
   reviewerów, brak uzasadnień sesji, obowiązek szukania klasy zamiast instancji. Sprawdzić osobno, czy inny model
   coś jeszcze dokłada. Pilotaż #917 pokazał, że sama ocena odroczeń nie wystarcza. [H]
4. **Przenosić gwarancje z instrukcji do sprawdzeń, które się wykonują.** Każda klasa błędu, która wróciła mimo
   reguły (formularz w trakcie żądania, spójność normalizacji, test niesprawdzający deklarowanego zachowania),
   dostaje test, linter albo kontrolę w CI; reguła bez sprawdzenia jest kandydatem do usunięcia. Ryzyko: czas CI.
   [O] co do nieskuteczności reguł, [H] co do efektu.
5. **Wydajność i skala jako pętla pomiaru, nie zdanie w „Ryzykach”.** Budżety liczbowe w specyfikacji gorącej
   ścieżki; eksperyment na danych w skali w chwili podejmowania decyzji architektonicznej; istniejący lokalny profil
   `server` jako stałe środowisko; benchmark zatwierdzony przez człowieka jako pętla zwrotna agenta. Ryzyko: koszt
   utrzymania danych i fałszywe wyniki bez kalibracji szumu. [O] co do przyczyny.
6. **Uprościć instrukcje i zmierzyć skutek.** Kierunek wspólny dla dokumentacji producenta, relacji praktyków
   i jednego preprintu; w tym repo wzrost instrukcji nie zmienił wyniku. Skutek usunięcia konkretnej reguły jest
   nieznany, więc uproszczenie wymaga próby na epiku niskiego ryzyka z zewnętrznym przeglądem jako miarą. [H]
7. **Zdjąć z właściciela rolę przekaźnika i dać mu widok stanu.** Zewnętrzny przegląd, retro, śledzenie CI
   i wymiana informacji między sesjami jako kroki sesji; przewidywany koniec długich operacji w widocznym miejscu.
   Merge, wdrożenie i operacje na serwerze zostają jego. Dotyczy około 60 wiadomości z konstrukcji procesu i 75
   pytań o postęp. [H] co do skali efektu.
8. **Równoległość tylko dla pracy niezależnej.** Praca, która dzieli host pomiarowy, serwer albo moduł kodu, idzie
   jedną kolejką albo jedną sesją. Program pomiarowy to jedna sesja na zasób, nie epik na sesję. [O] co do
   przyczyny.
9. **Planowanie proporcjonalne do niepewności.** Krótka specyfikacja z kryteriami i budżetami; decyzje zależne od
   pomiaru jako jawne bramki; żadnej specyfikacji epiku, którego potrzebę ma dopiero rozstrzygnąć pomiar; przy
   nieznanej przyczynie najpierw eksperyment. [O] 53% planów z istotną zmianą.
10. **Skrócić pętlę weryfikacji wykonawcy.** Czekanie na testy to 44% czasu `developer`, a końcowy PR przechodzi
    medianę 10 przebiegów CI (ostatni: 12,6 min `checks` i 14,3 min `e2e`). Najpierw pomiar, co w tej pętli trwa. [O] co do
    wielkości, [H] co do możliwości skrócenia.
11. **Ograniczyć koszt samego procesu i pomiaru.** Około 26% wartości tokenów poszło na pracę nad procesem,
    a narzędzie pomiaru nie widzi największych pozycji. Decyzja właściciela, jaki budżet proces ma mieć. [O]
12. **Dobór modelu i effort.** Fable to 36,5% wartości ogółem, głównie w audytach i przygotowaniach. Jeden preprint
    zaleca zaczynać od niższego effort i eskalować po zweryfikowanej porażce. Długi kontekst sesji prowadzącej
    i jego odbudowa po przerwach to mierzalna pozycja kosztu. [O] co do wielkości, [H] co do zmian.

Czego dowody nie popierają: usuwania przeglądu w świeżym kontekście, rezygnacji z testów przed merge'em, zwiększania
liczby równoległych agentów i wdrażania gotowego frameworka.

## 14. Braki danych

- Brak kontrfaktu: nie wiadomo, ile błędów złapałby proces bez danej warstwy ani ile znalazłby drugi niezależny
  przebieg Claude w warunkach zewnętrznego przeglądu.
- Surowych odpowiedzi ChatGPT nie ma; są zlecenia poprawek wklejone przez właściciela, który mógł część ustaleń
  odfiltrować. W dwóch epikach nie da się ustalić, czy przegląd robił Codex, czy ChatGPT.
- SECURITY-PATCHING i PERF-2B nie miały zewnętrznego przeglądu; SMALL-FIXES jest sprzed jego użycia.
- Wewnętrznych znalezisk reviewerów nie podzielono w pełni na istotne, drobne i fałszywe.
- Czekanie na CI, limity i GitHub nie jest mierzone w epikach natywnych; przerwę komputera zapisano w jednym epiku.
- PERF-1 i PERF-7 trwają i nie mają rekordów; DEMO-SCALE nie ma rekordu.
- Klasyfikacje sesji i wiadomości właściciela wykonał jeden agent; liczby wiadomości między sesjami pochodzą
  z dopasowania wzorców.
- Próba to 12–17 epików o różnym zakresie i różnych wersjach procesu; nie wyciągam z niej progów.
- Z badań zewnętrznych przeczytano głównie abstrakty; modele w większości badań są starsze niż używane tutaj.
- Nie ma wiarygodnych danych o: wpływie specyfikacji z góry na wady i szybkość, przewadze test-first nad test-after
  u agentów, wpływie świeżego kontekstu i innego modelu na przegląd, realnej granicy równoległych sesji jednej
  osoby, agentach pracujących z danymi rzędu 10 mln rekordów i bramką planów zapytań.
- Wypowiedź Borisa Cherny'ego o usuwaniu instrukcji co pół roku potwierdzona tylko w relacji prasowej, nie
  w nagraniu.

## 15. Źródła

**Wewnętrzne:** rekordy i pliki przebiegu w `~/.local/state/shop-metrics`; transkrypty w `~/.claude/projects`;
`docs/adr/agentic-software-house.md`; `docs/reports/ash-workflow-audit-2026-11-24.md`;
`docs/reports/ash-v1-series-retrospective-2026-11-21.md`; `docs/reports/ash-deferral-review-experiment-2026-11-24.md`;
`docs/reports/ash-metrics-grafana-verification-2026-11-24.md`; `docs/reports/performance-audit-2026-11-18.md`;
`docs/reports/performance-audit-2026-11-25.md` z `findings/ash-process-backlog.md`;
`docs/features/performance-program/plan.md`. Tabele robocze subagentów (katalog znalezisk zewnętrznych, klasyfikacja
wiadomości, kategorie sesji, zmiany planów) są w katalogu roboczym sesji i nie są częścią repozytorium.

**Anthropic, dokumentacja i blog:**
- https://code.claude.com/docs/en/best-practices
- https://code.claude.com/docs/en/memory
- https://code.claude.com/docs/en/sub-agents
- https://code.claude.com/docs/en/worktrees
- https://code.claude.com/docs/en/hooks
- https://code.claude.com/docs/en/agent-teams
- https://code.claude.com/docs/en/workflows
- https://code.claude.com/docs/en/code-review-local
- https://code.claude.com/docs/en/ultrareview
- https://code.claude.com/docs/en/model-config
- https://claude.dev/blog/the-new-rules-of-context-engineering-for-claude-5-generation-models/ (2026-07-24)
- https://claude.com/blog/building-agents-when-to-fold-subagents-into-your-main-agent-loop (2026-10-22)
- https://www.anthropic.com/engineering/harness-design-long-running-apps (2026-03-24)
- https://www.anthropic.com/engineering/effective-harnesses-for-long-running-agents (2025-11-26)
- https://www.anthropic.com/engineering/multi-agent-research-system (2025-06-13)
- https://www.anthropic.com/engineering/building-c-compiler (2026-02-05)
- https://www.anthropic.com/engineering/effective-context-engineering-for-ai-agents (2025-09-29)

**Badania i raporty z danymi:**
- CR-Bench-v2, https://arxiv.org/abs/2611.02566
- „Bigger Isn't Always Better”, https://arxiv.org/abs/2606.15689
- SWR-Bench, https://arxiv.org/abs/2509.01494
- „Evaluating AGENTS.md”, https://arxiv.org/abs/2602.11988
- „Towards a Science of Scaling Agent Systems”, https://arxiv.org/abs/2512.08296
- „What Effort Level Should I Choose?”, https://arxiv.org/abs/2610.34491
- Atlassian RovoDev Code Reviewer, https://arxiv.org/abs/2601.01129
- TDDev, https://arxiv.org/abs/2605.17242
- OpenAI, „Harness engineering”, https://openai.com/index/harness-engineering/ (2026-02-11)
- Cursor, „Scaling agents”, https://cursor.com/blog/scaling-agents
- Elastic, „Trust, but benchmark”, https://www.elastic.co/search-labs/blog/ai-code-optimization-elasticsearch-agent-harness (2026-09-11)

**Praktycy i workflow:**
- B. Böckeler o narzędziach spec-driven, https://www.martinfowler.com/articles/exploring-gen-ai/sdd-3-tools.html
- HumanLayer, retrospektywa RPI, https://www.zenml.io/llmops-database/evolution-from-rpi-to-crispy-multi-stage-workflow-for-production-coding-agents
- S. Willison o równoległych agentach, https://simonwillison.net/2025/Oct/5/parallel-coding-agents/
- A. Osmani, https://addyosmani.com/blog/cognitive-parallel-agents/ i https://addyosmani.com/blog/orchestration-tax/
- M. Hashimoto, https://mitchellh.com/writing/my-ai-adoption-journey
- W. Larson o compound engineering, https://lethain.com/everyinc-compound-engineering/
- relacja o BMAD, https://guillim.github.io/ai/development/2026/02/08/bmad-method-disappointment.html
- Thoughtworks Radar, pętla Ralph, https://www.thoughtworks.com/en-es/radar/techniques/ralph-loop
- S. Yegge o Gas Town, https://simonwillison.net/2026/Aug/4/steve-yegge/
- wystąpienie „Don't Build Agents, Build Skills Instead”, https://ai.engineer/talks/agent-skills
- wideo wskazane przez właściciela, https://www.youtube.com/watch?v=IMSYKloMFrE (Jay E, RoboNuggets, 2026-11-24)
- AWS, testy wydajności wcześnie i stale, https://docs.aws.amazon.com/solutions/latest/performance-testing/why-performance-fails.html
