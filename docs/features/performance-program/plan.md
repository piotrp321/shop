# Program wydajności – plan

Dokument roboczy programu: bieżący stan, etapy i decyzje. Wymagania W1–W20, zasady, scenariusz i metodologia są
w [`spec.md`](spec.md), backlog problemów w zgłoszeniu [#781](https://github.com/piotrp321/shop/issues/781). Po
spełnieniu wymagań plan się usuwa.

## Stan

Serwer worf.pl: 8 współdzielonych vCPU (Ryzen 9 9900X), 32 GB RAM, profil danych `server` (10 mln produktów), wydanie
`4449ed1f` (2026-12-21). Stan po sesji optymalizacji 2026-12-20/21: `docs/reports/perf-final-2026-12-21.md`. Epik
jest otwarty i wstrzymany: następny krok wybiera właściciel z pozycji otwartych tego raportu (sekcja 6). Wymagania
mają dwa poziomy przepustowości W9–W11 (`spec.md`); progi czasów, zero błędów, W15, W16 i świeżość są wspólne.

| Wymaganie | Stan na worf.pl (2026-12-21) |
|---|---|
| W9, W10, W11 | niespełnione na obu poziomach. Poziom podstawowy ze wszystkimi scenariuszami naraz zapełnia węzeł (6,7 rdzenia, wolne 0,8%): 11,5% błędów odsłon i 33% zimnych listingów (odmowy `no_slot`). Utrzymane 30 minut bez błędów: 40% poziomu podstawowego (20 stron/s, 6 listingów API/s, 2 zamówienia/s, 20 zmian/s; wolne 42% CPU); przy 50% błędy 0,1–1% żądań katalogu (przebieg porównawczy, `steal` 8–12%). Same zapisy 50/s przechodzą (1,2 rdzenia) |
| W1 | niespełnione pod obciążeniem: wyszukiwanie z filtrem 184 / 613 / 986 ms przy 40% poziomu podstawowego (próg 200 / 500 / 1000); przy samych odczytach 22,5 strony/s 125 / 522 / 733 ms. Pozostałe listingi w progach przy 40% |
| W3 | strona produktu 78 / 128 / 167 ms przy samych odczytach 22,5 strony/s (w progach); 97 / 238 / 392 ms przy 40% poziomu podstawowego (próg 80 / 250 / 500) |
| W5, W6 | w progach przy 40% poziomu podstawowego (dodanie do koszyka 31 / 72 / 110 ms, zamówienie 72 / 151 / 228 ms); poza progami przy pełnym węźle |
| W16 | p95 7,2 s i p99 8,1 s przy 40% poziomu podstawowego; p95 13,9 s przy 50% (porównawczo); przy pełnym węźle p95 20,5 s |
| W15 | bez pomiaru profilu `nominal` na tym wydaniu; poziom podstawowy zajmuje cały węzeł, `steal` 1–23% w ciągu dnia |
| W13 | bez wyniku po ostatnim przebiegu: weryfikator wyczerpuje pamięć (#1607); na danych serwera otwarte #1566 i #1567 |
| W12, W14 | bez przebiegu: pojedynczy przebieg poziomu podstawowego nie przechodzi |
| W18 | 21,3 min przy 4 replikach `worker-indexing` (chart), 13,9 min przy 8 (limit 30 min; `docs/reports/indexing-replicas-2026-12-20.md`) |
| W19 | 60–86 min zależnie od `steal` (limit 60 min) |
| W2, W4, W7, W8, W17, W20 | bez pomiaru akceptacyjnego na tym wydaniu |

Koszt: odczyty 86 ms CPU na odsłonę przy 22,5 strony/s; na poziomie podstawowym same odczyty
zajmują 4,8 rdzenia, zamówienia dodają ok. 2 (przy pełnym węźle), zapisy ok. 1,2. Brakuje ok. 30% CPU po stronie odczytów (szacunek: koszty zmierzone osobno
dają co najmniej 6,7–7 rdzeni, a progi łamią się przy ok. 5 zajętych): fasety to 59% czasu
Elasticsearcha, 46% odsłon renderuje sklep (chybienie Varnisha), strony wyszukiwania z TTL 30 s to jedna trzecia bajtów
pobieranych z backendu. Ścieżka zapisu nie ma dużego zbędnego kosztu.

## Decyzje właściciela (2026-12-20)

- Wynik W1–W20 obowiązuje z nocnych okien na worf.pl; lokalnie tylko diagnoza i porównania przed i po (`spec.md`,
  zasada 3).
- Kolejność: narzędzia, koszt jednostkowy ścieżek, diagnoza, dopiero potem poprawki. Realizacja na tańszych modelach
  („Etapy”).
- Backlog prowadzi zgłoszenie #781. Powstaje po etapie 2; wcześniejszy backlog opisywał poprzedni serwer i jest
  zamknięty, a pozycje niezależne od sprzętu są w „Pytania do etapów 1–2”.
- Trace'y Sentry są narzędziem diagnozy programu; stałą stawkę próbkowania ustawia się po pomiarze zużycia („Sentry”).
- Bez zmian: framework sklepu i cache HTML wyłącznie w Varnishu (`docs/adr/storefront-framework.md`); 4 repliki
  `worker-indexing` na co dzień (`docs/reports/indexing-replicas-2026-12-20.md`).

## Etapy

| Etap | Zakres | Model | Warunek startu |
|---|---|---|---|
| 0. Narzędzia i kontrola poprawności | jeden epik, jeden PR do `develop` („Etap 0”) | Sonnet `medium` | od razu, bez serwera |
| 1. Koszt jednostkowy lokalnie | tabela kosztu każdej ścieżki na `perf-server`, potem `nominal` i `capacity` całego sklepu | Sonnet `medium`, przebiegi w tle | etap 0 w `develop`, host bez innego pomiaru |
| 2. Potwierdzenie na worf.pl | jedno okno nocne: ta sama tabela, W10 na stopniach 0,25 i 0,5 z trace'ami, slowlogiem, `pg-top` i trafieniami Varnisha; „Pytania do etapów 1–2” | Sonnet `medium` | etap 0 wdrożony, zgoda na okno |
| 3. Diagnoza | profilowanie tylko ścieżek wskazanych przez tabelę; backlog w #781 z dowodem i szacowanym zyskiem w ms CPU na stronę; ocena osiągalności W10 („Decyzja o W10 po etapie 3”); zakres poprawek wybiera właściciel | Opus `high`, jedna sesja | raport etapu 2 |
| 4. Poprawki | każda poprawka ma wynik przed i po z tej samej tabeli lokalnie; paczka niezależnych poprawek kończy się jednym nocnym przebiegiem kontrolnym | Sonnet `medium`, `verifier` przy gwarancjach | zakres z etapu 3 i decyzja o W10 |
| 5. Akceptacja | pełne W1–W20, trzy przebiegi każdego profilu na jednej rewizji; wymaganie nieosiągalne na 8 vCPU wraca do właściciela z wariantami | Sonnet `medium` | przebieg kontrolny w zasięgu wymagań |

### Etap 0

- **Trace'y Sentry:** przełącznik stawki na serwerze bez wdrożenia (cel `make -C infra/k8s`, wzorem `profiler ON=1`),
  środowisko `perf-local` dla stosu lokalnego, wykluczenie `demo-traffic:run` z trace'ów konsoli i pomiar zużycia
  („Sentry”); zmiana `docs/features/sentry/spec.md` (P4) w tym samym PR.
- **`auto_explain`** z progiem czasu i bez wartości parametrów: plany wolnych zapytań (`docs/stack.md`, „PostgreSQL”).
- **Grupy statystyk wyszukiwania ES** (`stats` w zapytaniu): czas i liczba zapytań według rodzaju (listing, fasety,
  podpowiedzi, panel) z natywnego `_stats/search`.
- **Cele `hot-threads` i `pg-activity`** w `infra/k8s/Makefile`: wątki ES oraz sesje i blokady PostgreSQL w chwili
  problemu.
- **Etap „koszt jednostkowy”** w istniejącym `measure` i `baseline.py` („Koszt jednostkowy”), bez nowego narzędzia.
- **W13 (zrobione):** `demo-data:verify` sprawdza zgodność indeksu wyszukiwarki z bazą na próbie produktów (cena,
  możliwość zakupu, istnienie dokumentu, status, wersja) i brak dwóch udanych płatności jednego zamówienia bez oznaczenia
  do zwrotu, w każdej postaci, także `--scoped` wołanej przez `measure`, z testami i testami planów.

### Koszt jednostkowy

Każda ścieżka osobno, w stałym tempie bez nasycenia, osobno chybienie i trafienie cache: listing kategorii,
wyszukiwanie, listing z filtrem, głęboka strona, strona produktu, odczyt i zmiana koszyka, zamówienie, mieszanka
panelu. Wynik to różnica liczników sprzed i po przebiegu podzielona przez liczbę odsłon:

| Wielkość | Źródło |
|---|---|
| zapytania SQL i ich czas | `pg_stat_statements` (różnica liczników, bez resetu) |
| zapytania ES i ich czas według rodzaju | `_stats/search` z grupami |
| polecenia Redisa | `INFO commandstats` |
| wywołania API na stronę | licznik żądań Caddy |
| ms CPU na usługę | CPU kontenerów (cAdvisor, lokalnie licznik cgroup kontenera, ten sam co w `docker stats`) |
| trafienia cache HTML | `varnishstat` |

Narzędzie: `load/unit-cost.sh` (`make load-unit-cost` lokalnie, etap `unit` w `make -C infra/k8s measure`), opis
w `load/README.md`, „Koszt jednostkowy”. Ta sama tabela służy do porównania przed i po w etapie 4.

### Decyzja o W10 po etapie 3

Etap 3 kończy się oceną, czy W10 (150 stron/s, poziom ambitny; podstawowy to 50) jest osiągalne na 8 vCPU przy obecnym frameworku sklepu i cache HTML
wyłącznie w Varnishu. Podstawą jest zmierzony koszt CPU na stronę i suma szacowanych zysków z backlogu wobec budżetu
ok. 75 ms na odsłonę przy obciążeniu nominalnym (W15, „Stan”). Jeśli suma zysków nie domyka luki, właściciel dostaje warianty do decyzji przed etapem 4,
a nie dopiero w etapie 5.

Wynik etapu 3 (2026-12-20, szacunek, bo W10 przez Varnish nie był jeszcze mierzony):

- Trafienia cache HTML w mieszance `browse` z modelem `realistic` (symulacja na drzewie i liczbach produktów
  serwera, TTL z F5): ok. 31–39% stron katalogu; dolna granica z limitem obiektów przybliżającym 512 MB Varnisha.
  Symulacja nie ma unieważnień (zapisy, `purge-all`), więc w przebiegu z zapisami trafień będzie mniej.
- Koszt W10 przez Varnish: ok. 87–114 ms CPU na odsłonę (render 110–133 ms na chybienie, 0,55–0,62 renderu na
  odsłonę, `store-checkout` 12–13 ms, pozostałe usługi 14–19 ms). Render lekkiej strony to 34–37 ms CPU sklepu,
  strony działu 59–67 ms, trasy BFF przy każdej odsłonie ok. 9 ms.
- Pozycje techniczne backlogu (#781, P1–P7, bez pracy samego frameworka Next.js): 10–17 ms na odsłonę. Decyzje
  o cache: D2 nakłada się z P1 (razem najwyżej ok. 4 ms), D1 daje 6–10 ms tylko z unieważnianiem HTML wyszukiwarki po
  produktach (dłuższy TTL bez niego łamie W16). Razem ok. 17–28 ms; luka do 37 ms się nie domyka: zostaje ok. 59–97 ms
  na odsłonę, czyli 8 vCPU unosi ok. 58–95 stron/s w 70% CPU.
- Warianty do decyzji właściciela przed etapem 4: A obniżenie celu W10 (np. 75 stron/s; 0 EUR), B drugi węzeł 8 vCPU
  dla sklepu i API (ok. 27–30 EUR/mies. i praca nad klastrem dwuwęzłowym), C jeden serwer 16 vCPU (cena według
  dostawcy, przeniesienie danych), D model W10 z sesją kilku stron (zmiana `spec.md`), E druga warstwa cache stron
  (wymaga wyraźnej zgody, niebadana). B i C dają budżet ok. 75 ms na odsłonę i nie gwarantują W10; górną część
  przedziału pokrywa dopiero ok. 21 vCPU.

Diagnoza etapu 3c (2026-12-20, `docs/reports/perf-stage3c-diagnosis-2026-12-20.md`): W10 przez Varnish zmierzony,
węzeł zużywa ok. 220 ms CPU na odsłonę (ES 65, sklep 47, API 30, PostgreSQL 23, `store-checkout` 15, k3s i kernel
20). Szacunek etapu 3 i warianty A–E zastępuje backlog P1–P10 z tego raportu (#781); warianty sprzętowe wracają
dopiero po wdrożeniu i pomiarze poprawek.

Stan po wdrożeniu poprawek (2026-12-21, `docs/reports/perf-final-2026-12-21.md`): wdrożone poprawki wymienia sekcja 2
raportu, poziom podstawowy nie przechodzi, a dalsze pozycje wymagają decyzji właściciela o kierunku (sekcja 6).

### Etap 4: strażnik liczby zapytań

Każda poprawiona gorąca ścieżka (listing, strona produktu, koszyk, zamówienie) dostaje test, że liczba zapytań SQL
i ES nie rośnie z liczbą elementów (np. 24 i 48 produktów, 1 i 5 linii koszyka). Test pilnuje własności, nie
dokładnej liczby zapytań.

## Pytania do etapów 1–2

Hipotezy i pozycje do sprawdzenia, nie ustalenia.

- **Pamięć:** limity PostgreSQL (`shared_buffers` 1 GB, limit 10 GiB) i ES (12 GiB) pochodzą z serwera 24 GB, a zmianę
  nazwy działu ograniczały odczyty PostgreSQL z dysku. Ile z 32 GB jest wolne pod obciążeniem.
- **Zapis na dysk:** czy tempo `fsync` ogranicza zamówienia (W6, W11): test `fio` na obecnej maszynie i czas zapisu
  WAL w przebiegu zamówień. PostgreSQL ma domyślne `synchronous_commit`.
- **`sitemap-generate`:** ok. 0,8 rdzenia przez ok. 3 min co godzinę wypada w oknie pomiaru.
- **Niezmierzone:** K1–K10 (`docs/features/overload-protection/spec.md`), W7 i przeciążenie panelu.
- **Otwarte zgłoszenia:** #980 (`demo-data:verify` nie kończy się na profilu `server`), #954 (503 na głębokich
  stronach listingu).
- **Zapytania PostgreSQL poza #1544:** zbędne indeksy prefiksowe, wygaszanie nieopłaconych zamówień, synchronizacja
  rekordów stanu po zmianie produktu.

## Sentry

Plan darmowy (sentry.io/pricing, 2026-12-20): 5 mln spanów miesięcznie na organizację, czyli na trzy projekty razem;
tracing jest w planie, profiling nie. Po wyczerpaniu limitu spany są odrzucane do końca okresu rozliczeniowego, a błędy
mają osobny limit. Profilujemy istniejącymi narzędziami (SPX, inspektor Node).

Zużycie w 30 dni przy stawce próbkowania `r`. SDK PHP ucina transakcję na 1000 spanach, więc długie komendy mają
górną granicę:

| Źródło | Transakcje | Spany | Przy `r` = 0,05 |
|---|---|---|---|
| `demo-traffic:run` (co 5 min, ok. 50 zamówień na przebieg) | 8640 | do 8,64 mln × `r` | do 432 tys. |
| `order-expiry` (co 5 min, 4 komendy) | 34 560 | do 34,6 mln × `r`; rzeczywista liczba niezmierzona | do 1,73 mln |
| `sitemap-generate`, `cart-purge` (co godzinę) | 1440 | do 1,44 mln × `r` | do 72 tys. |
| workery (`messenger:consume`) | – | poza trace'ami konsoli | 0 |
| żądania HTTP (odwiedzający, roboty, panel) | niezmierzone | szacunek 50–100 na odsłonę | niezmierzone |
| przebieg diagnostyczny W10 (37 stron/s, 10 min) | 22 tys. odsłon | 1,1–2,2 mln × `r` | 55–110 tys. na przebieg |

Wnioski:

- Sam symulator ruchu demo przy stawce 0,05 zużywa do 9% limitu na trace'y bez wartości dla diagnozy, więc
  `demo-traffic:run` jest wykluczony z trace'ów konsoli (`sentry.tracing.console.excluded_commands`, razem
  z `messenger:consume`).
- Stałe zużycie wyznaczają wtedy `order-expiry` i ruch HTTP, oba niezmierzone. Stałą stawkę ustawia się po 24 h
  pracy przy 0,05 na podstawie zużycia z Sentry („Stats & Usage”), tak żeby stałe zużycie nie przekraczało 2 mln
  spanów miesięcznie; reszta limitu jest na okna diagnostyczne.
- Pod obciążeniem stawka 0,02–0,05: przy 1,0 jeden przebieg zużywa 1–2 mln spanów.
- Trace'y mają narzut CPU, więc nigdy nie działają w przebiegu akceptacyjnym.

Potwierdzone w etapie 0 w kodzie SDK z `composer.lock` (`sentry/sentry` 4.39.0, `sentry/sentry-symfony` 5.17.0):

- transakcja PHP zapisuje najwyżej 1000 spanów (domyślny `maxSpans` rejestratora, który zakłada `Hub::startTransaction`),
  nadmiarowe są odrzucane, więc górne granice w tabeli obowiązują;
- domyślna lista wykluczeń konsoli to `['messenger:consume']`; lista z konfiguracji ją zastępuje, dlatego
  `apps/api/config/packages/sentry.yaml` powtarza `messenger:consume` obok `demo-traffic:run` (test
  `SentryConsoleTracingTest`).

Narzędzia: `make -C infra/k8s traces RATE=0.05` na okno bez wdrożenia (`RATE=0` wraca do chartu, wdrożenie też),
środowisko `perf-local` dla stosu lokalnego (`docs/features/sentry/spec.md`, „Trace'y diagnostyczne”).

Niepotwierdzone (wymaga konta Sentry, „Stats & Usage” po pierwszym oknie): czy limit liczy transakcję jako span obok
jej spanów potomnych oraz dostępność widoku „Insights” i wykrywania N+1 w planie darmowym.

## Wnioski dla ASH

Ustalenia o procesie są w audycie (sekcja 6) i w
`docs/reports/performance-audit-2026-11-25/findings/ash-process-backlog.md`; decyzja o zmianach po programie.
