# Moc CPU worf.pl a wymagania PERF (2026-12-05)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Raport zamyka bieżący etap programu PERF: porównuje CPU serwera demo z komputerem deweloperskim tym samym benchmarkiem
i szacuje moc potrzebną do wymagań W1–W20. Korzysta z pomiarów:

- `perf-shop-worf-2026-12-05.md` (sklep na worf.pl, jedna replika `store-checkout`),
- `store-profiling-2026-12-05.md` (profil CPU Node sklepu),
- `es-profiling-2026-12-05.md` (profil Elasticsearcha),
- `perf-6-stability-2026-12-05.md` (lokalny stos `perf-server`, W14),
- dwóch przebiegów `capacity` z tego dnia opisanych niżej (surowe wyniki w `perf-cpu-benchmark-2026-12-05/`).

Godziny w czasie polskim.

## Wnioski

- **Ograniczeniem jest CPU serwera.** Rdzeń worf.pl (wirtualny Haswell) wykonuje na jednym wątku ok. 3–3,5 raza mniej
  pracy niż rdzeń komputera deweloperskiego (Apple M4 Max), a przy zajętych wszystkich 8 vCPU wykonuje mniej niż przy
  4 (40 tys. wobec 55 tys. operacji/s w obu przebiegach). Całe 8 vCPU serwera pod pełnym obciążeniem odpowiada
  w benchmarku ok. 0,6–0,9 jednego rdzenia M4.
- Pamięć, dysk i czas zabierany przez hypervisor (steal) nie ograniczają: limit 12 GiB Elasticsearcha nie zmienił
  wyniku, iowait węzła ok. 0, steal 0,00–0,01 rdzenia pod obciążeniem i bez niego.
- Ten sam kod i te same dane (`server`, 10 mln produktów) na 8 vCPU komputera deweloperskiego utrzymały 2 h przy 0,7
  wymaganego obciążenia ze wszystkimi scenariuszami (W14, 525 żądań/s, 5xx 0,01%); worf.pl jest nasycony już przy 0,25
  bez zapisów panelu (ok. 150 żądań/s, czasy p95 kilka sekund).
- Architektura nie blokuje skalowania (sklep i API bezstanowe, Elasticsearch może mieć repliki), ale mnoży koszt CPU:
  fasety Elasticsearcha liczone od nowa po każdym odświeżeniu indeksu (do ok. 31% CPU ES) i render HTML w Node przy
  niskim trafieniu cache. Implementacja nie ma istotnego błędu: własny kod sklepu to ok. 4% CPU strony, a poprawki
  zapytań dają pojedyncze procenty.
- Szacunek mocy dla skali 1,0 z zapasem na czasy W1–W7: ok. 12–16 współczesnych rdzeni dedykowanych (niżej, z
  ograniczeniami). Potwierdzi go dopiero pomiar `capacity` na takim sprzęcie albo lokalnie na M4 Max.

## Benchmark CPU

**Metoda.** Ten sam skrypt (`perf-cpu-benchmark-2026-12-05/benchmark/bench-expr.js`) w Node 24.22.3 na obu maszynach:
wątki robocze (`worker_threads`) przez 5 s każdy powtarzają serializację i parsowanie JSON obiektu produktu, SHA-256
i wyrażenie regularne; wynik to suma operacji na sekundę. Kolejno 1, 1, 1, 2, 4, 8 wątków (na maszynie z co najmniej
16 CPU także 12 i 16), po rozgrzewce 1 s.

- **worf.pl:** w podzie `store` (pod bez limitu CPU), przez inspektor Node: `make -C infra/k8s node-inspect APP=store`
  (zgoda właściciela w rozmowie), wyrażenie wysłane `Runtime.evaluate`, po pomiarze inspektor zamknięty
  (`process._debugEnd()`). CPU „Intel Core Processor (Haswell, no TSX)”, 8 vCPU. Sklep otwarty, węzeł w czasie
  pomiaru bez innego obciążenia (ok. 0,65 rdzenia zajęte, steal 0,00 według Grafany). Dwa przebiegi, 16:03 i 16:06.
- **Komputer deweloperski:** kontener `node:24.22.3-alpine` (arm64) w Dockerze (maszyna wirtualna z 16 CPU), Apple M4
  Max. Host był obciążony stosami innych sesji (load average 8–11), więc wynik wielowątkowy ma duży rozrzut. Trzy
  przebiegi, ok. 15:40 i 16:04.

**Wyniki (operacje/s):**

| Wątki | worf.pl, przebieg 1 / 2 | M4 Max, przebieg 1 / 2 / 3 |
|---|---|---|
| 1 (trzy pomiary) | 16 900, 17 836, 17 772 / 16 776, 18 192, 18 476 | 60 680, 60 272, 64 172 / 45 760, 49 432, 47 412 / 47 288, 51 588, 51 600 |
| 2 | 29 344 / 32 860 | 96 536 / 68 388 / 74 372 |
| 4 | 55 864 / 53 968 | 129 708 / 64 604 / 63 636 |
| 8 | 40 468 / 38 852 | 225 752 / 103 252 / 138 164 |
| 12 | – | 71 468 / 55 072 / 57 776 |
| 16 | – | 121 084 / 115 708 / 94 652 |

- **Jeden wątek:** M4 Max 46–64 tys., worf.pl 17–18,5 tys.: stosunek 2,5–3,8. Niższe wartości M4 pochodzą
  z przebiegów przy większym obciążeniu hosta, więc stosunek bez obciążenia jest bliżej górnej granicy (ok. 3–3,5).
- **Wiele wątków na worf.pl:** 4 wątki dają 3,1–3,2 raza więcej niż jeden, 8 wątków o ok. 28% mniej niż 4, w obu
  przebiegach. Steal widziany z maszyny wirtualnej jest zerowy, więc spadek pochodzi z konkurencji o CPU fizycznego
  hosta, której hypervisor nie raportuje (hipoteza: vCPU to współdzielone wątki sprzętowe). Zgadza się to z pomiarem
  sklepu: od kroku 0,25 przepustowość stoi w miejscu, a CPU węzła jest zajęte w 97–98%.
- **Różnica 3 razy w CPU na stronę** między worf.pl a lokalnym `--cpus=1` z `store-profiling-2026-12-05.md` jest
  więc wyjaśniona procesorem, nie kodem ani konfiguracją.

## Procesor i host worf.pl

Odczyt przez SSH o 16:25 (`lscpu`, `lscpu -e`, `lscpu --caches`, `/proc/cpuinfo`, `/sys/class/dmi/id`, `dmidecode`,
`/proc/stat`), bez zmian na serwerze:

| | Wartość |
|---|---|
| Wirtualizacja | KVM, pełna (`lscpu`, `systemd-detect-virt`); OpenStack Nova 19.3.2, maszyna QEMU `pc-i440fx-9.2`, SeaBIOS |
| Model CPU widziany przez system | „Intel Core Processor (Haswell, no TSX)”, rodzina 6, model 60, stepping 1, mikrokod `0x1` |
| Takt | TSC 2399,998 MHz (BogoMIPS 4799,99); `dmidecode` podaje 2000 MHz; gość nie ma sterownika `cpufreq` |
| Topologia | 8 gniazd × 1 rdzeń × 1 wątek, 1 węzeł NUMA; każdy vCPU ma własne L1/L2/L3 w opisie |
| Cache w opisie | L1d i L1i 32 KiB, L2 4 MiB, L3 16 MiB na vCPU |
| Rozszerzenia | do AVX2, BMI2, FMA, AES; bez AVX-512 |
| Steal od startu (24 dni) | 0,02% czasu CPU; iowait 0,95%; zajętość 10,7% |

- Model „Haswell, no TSX” to nazwany model CPU QEMU (`Haswell-noTSX`), nie fizyczny procesor: hypervisor podaje
  gościowi stały zestaw rozszerzeń, a mikrokod `0x1` i jednakowe L2/L3 na vCPU są wartościami wirtualnymi.
  Fizyczny procesor hosta nie jest widoczny. Znany jest tylko producent (`GenuineIntel`, nie jest maskowany) i takt
  TSC 2,4 GHz.
- Topologia 8 × 1 × 1 nie mówi, czy vCPU to osobne rdzenie fizyczne, czy wątki SMT współdzielone z innymi maszynami
  (`lscpu`: „SMT Host state unknown”). Benchmark (8 wątków wolniej niż 4) przy zerowym steal zgadza się z drugą
  możliwością, ale z wnętrza maszyny nie da się jej potwierdzić: steal liczy tylko czas, w którym vCPU nie działał,
  a nie spowolnienie przez sąsiada na tym samym rdzeniu.
- Zestaw rozszerzeń ograniczony do Haswella dotyczy też kodu, który umiałby użyć nowszych instrukcji (np. AVX-512
  w JVM Elasticsearcha); w benchmarku Node nie ma to znaczenia.
- Gość ma włączone PTI (flaga `pti`, ochrona przed Meltdown dla zgłoszonego modelu Haswell), które dodaje koszt każdego
  wywołania systemowego i przełączenia kontekstu. Jego udziału w czasie strony nie mierzono.

## Przebiegi `capacity` na worf.pl

Scenariusz `load/shop.js`, `SHOP_SCENARIOS=browse,api_listing,checkout`, kroki 0,25 / 0,25 / 0,5 / 0,75 / 1 po 180 s,
`DISCOVER_PRODUCTS=200`, dane `server`. Bez scenariuszy `writes` i `freshness` (wymagają tokenu sesji panelu). Każdy
przebieg pojedynczy, więc liczby są obserwacjami.

| | 2 repliki `store-checkout`, ES 8 GiB | 2 repliki `store-checkout`, ES 12 GiB |
|---|---|---|
| Godzina, rewizja | 13:38–13:56, `9232782c` | 15:01–15:19, `9b4bd85f` |
| Żądania w krokach | 129 564 | 132 093 |
| category p95 | 4613 ms | 4944 ms |
| search / search_filtered p95 | 4073 / 4371 ms | 4330 / 4793 ms |
| product p95 | 3524 ms | 3855 ms |
| api_listing 5xx | 35,1% | 32,1% |
| zamówienia | 6457 | 6225 |
| pominięte iteracje `browse` / `checkout` | 48 015 / 2380 | 47 093 / 2715 |

- Druga replika `store-checkout` usunęła zrywanie połączeń BFF z poprzedniego przebiegu (błędy koszyka i BFF 34–39%
  → 0,9–5,8%, zamówienia 4586 → 6457).
- Limit 12 GiB Elasticsearcha nie dał poprawy (różnice w granicach rozrzutu, czasy nieco gorsze), więc limit wrócił do
  8 GiB (#1182); 10 GiB nie było sprawdzane.
- CPU przy nasyceniu (`kubectl top`): Elasticsearch 2,5–3,1 rdzenia, sklep 1,2–2, API 0,6–0,9, `store-checkout`
  0,8, PostgreSQL 0,4–0,6, k6 ok. 0,3; węzeł 97–98%.

Wykonana część wymaganego tempa (skala 1,0: 150 stron/s, 30 zimnych listingów API/s, 20 zamówień/s, 50 zapisów/s):

| Ścieżka | Wymagane | Wykonane poprawnie przy nasyceniu | Udział |
|---|---|---|---|
| strony sklepu | 150/s | ok. 28/s | ok. 19% |
| listingi API | 30/s | ok. 10,6/s (35% 5xx) | ok. 35% |
| zamówienia | 20/s | 7,2/s | ok. 36% |
| zapisy panelu | 50/s | nie mierzone | – |

## Szacunek potrzebnej mocy

| Źródło | Wynik | Moc dla skali 1,0 |
|---|---|---|
| Lokalnie `perf-server`, 8 vCPU M4 Max, wszystkie scenariusze (`perf-6-stability-2026-12-05.md`) | 0,7 utrzymane 2 h w budżetach; 1,0–1,5 bez zapisów: W1 niespełnione na stronach kategorii i wyszukiwania, 13–17% odmów `no_slot`, Elasticsearch ok. 2 rdzenie | ok. 11–12 rdzeni klasy M4 (8 / 0,7) |
| worf.pl, nasycony przy ok. 0,25 bez zapisów | ok. 0,2–0,35 wymaganego tempa na 8 vCPU | ok. 4–6 razy więcej mocy niż worf.pl; liniowo 30–55 vCPU tego typu, bez gwarancji skalowania |
| Benchmark: 8 vCPU worf.pl ≈ 0,6–0,9 rdzenia M4 pod pełnym obciążeniem | – | zgodne z oboma wierszami powyżej co do rzędu wielkości |

**Szacunek:** ok. 12–16 współczesnych rdzeni dedykowanych (serwerowe CPU ostatnich generacji, bez współdzielenia
z innymi maszynami) dla skali 1,0 z zapasem na czasy W1–W7 i zapisy panelu. Dolna granica zakłada rdzeń zbliżony do
M4, górna ok. 25% wolniejszy. VPS tego typu co worf.pl nie jest dobrym kierunkiem: dokładanie współdzielonych vCPU nie
skaluje się liniowo (8 wątków wolniej niż 4).

Zidentyfikowane optymalizacje (propozycje 1–3 `es-profiling-2026-12-05.md`, warianty P1–P8 sklepu
z `store-profiling-2026-12-05.md`) mogą obniżyć ten szacunek o ok. 25–35%, ale nie mieszczą skali 1,0 w obecnym
węźle. Wymagania 60 tys. jednocześnie aktywnych użytkowników z `docs/vision.md` ten szacunek nie obejmuje.

## Ograniczenia

- Pomiary worf.pl pochodzą z przeciążonego serwera: czasy to głównie kolejka do CPU, część żądań przepadła (pominięte
  iteracje, 5xx), a k6 działał na tym samym węźle. Udział wykonanego tempa jest przybliżeniem pojemności, nie
  wynikiem; nie skaluje się liniowo, bo request cache Elasticsearcha trafia częściej przy większym ruchu, a vCPU
  worf.pl tracą wydajność przy pełnym zajęciu.
- Pomiary lokalne powstały na hoście obciążonym innymi stosami (load average 8–15) i są porównawcze; lokalnie sklep
  miał 4 repliki, a wynik 1,0–1,5 z nową mieszanką nie spełnia W1.
- Benchmark mierzy JavaScript (JSON, SHA-256, regex): nie obejmuje JVM Elasticsearcha, PHP, PostgreSQL ani
  przepustowości pamięci. Przebiegi trwały po 34 s: dwa na worf.pl, trzy na komputerze deweloperskim.
- Zapisy panelu (50/s) i sondy świeżości nie były mierzone na worf.pl; w szacunku są doliczone z pomiaru lokalnego.
- Spełnienia wymagań raport nie stwierdza.

## Decyzja właściciela

Optymalizacje i testy programu PERF są wstrzymane: zostaje obecny stos i architektura. worf.pl jest środowiskiem
demonstracyjnym z budżetem najwyżej 150 zł brutto miesięcznie, a pełne wymagania wydajnościowe weryfikuje się lokalnie
na M4 Max (`docs/features/performance-program/plan.md`, zasady 3 i 7).
