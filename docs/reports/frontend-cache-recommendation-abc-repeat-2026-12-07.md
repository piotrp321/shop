# Cache HTML sklepu: A, B i C w trzech przebiegach i rekomendacja (2026-12-07)

Porównanie A, B i C po dwóch dodatkowych przebiegach, dla właściciela przed wyborem wariantu z
`docs/features/frontend-cache/spec.md`. Uzupełnia raport `frontend-cache-recommendation-a-e-2026-12-07.md`. Wyniki
D i E nie zmieniają się, bo nie były powtarzane.

Źródło danych: `frontend-cache-benchmark-abc-repeat-2026-12-07.md` (PR #1285), zestawienie w
`frontend-cache-benchmark-abc-repeat-2026-12-07/results/aggregate.md`. Przebieg 1: `frontend-cache-benchmark-2026-12-07.md`
(PR #1251).

Warunki pomiaru:
- kod jak w przebiegu 1: A `8c2aa218`, B i C `f53ffad7`;
- te same dane, pula, `LOAD_SEED=1`, zasoby i procedura;
- k6 z `fad9fa70`;
- kolejność wariantów: przebieg 2 to B, C, A, przebieg 3 to C, A, B;
- między przebiegami bez żadnych optymalizacji;
- niczego nie wdrażano na worf.pl.

## Zastrzeżenie: przebiegi 2 i 3 pod zakłóconym zasilaniem

Według dziennika zasilania hosta prąd zniknął o 10:42, przed startem przebiegu 2, i wrócił o 12:58.

| przebieg | zasilanie |
|---|---|
| 2: B i C | bateria (100% → 8%) |
| 2: A | pierwsze podejście przerwane uśpieniem hosta i odrzucone; zmierzony od nowa po powrocie prądu |
| 3: C, A, B | zasilacz przy baterii 5–30%, z przełączeniami na baterię o 13:45–13:50 |

Skutki:
- Po przerwie każdy wariant kończy rampę na 29,8 it/s, a przed nią było 39,8–49,8 it/s.
- CPU sklepu na odsłonę w B i C w przebiegu 3 jest wyższe o ok. 20% niż w przebiegach 1 i 2.
- Mediana, minimum, maksimum i rozrzut mierzą więc w dużej części stan zasilania hosta, a nie warianty. Wartości
  bezwzględne z przebiegów 2 i 3 są porównawcze.
- Rozstrzygające są porównania wariantów w obrębie tego samego przebiegu i wskaźniki, na które host nie wpływa
  (trafienia cache, RAM cache).

Inne odstępstwa:
- Przebieg 1 miał stary nagłówek RSC; dla A, B i C bez znaczenia, bo ich trasy są statyczne.
- Podział trafień Varnisha na HTML i API jest tylko w przebiegach 2 i 3.

## Wyniki: mediana z trzech przebiegów (min–maks.)

| | A | B | C |
|---|---|---|---|
| CPU sklepu, ms/odsłonę, rozgrzany | 46,6 (40,7–47,0) | 33,9 (33,7–41,9) | 33,1 (32,7–39,6) |
| CPU sklepu, ms/odsłonę, zimny | 49,6 (44,8–50,6) | 40,8 (39,8–45,0) | 39,0 (37,8–48,8) |
| HTML p95 / p99, ms | 439 / 698 | 223 / 416 | 215 / 397 |
| RSC p95 / p99, ms | 476 / 793 | 226 / 492 | 230 / 496 |
| maks. utrzymana przepustowość, it/s | 29,9 (29,8–39,8) | 39,8 (29,8–49,8) | 39,8 (29,8–39,8) |
| p95 na kroku 40 it/s, ms | 2551 (1610–3251) | 326 (272–2865) | 1308 (597–3605) |
| Varnish, trafienia łącznie | 86,1% (rozrzut 0,1 p.p.) | 83,7% (0,8 p.p.) | 80,0% (1,2 p.p.) |
| Varnish, odsłony HTML z cache | — | 63–67% | 63–71% |
| Varnish, żądania API z cache | 86,1% | 86,2% | 81,6–82,1% |
| ISR w Redisie cache, trafienia | 46,0% (46,0–46,5) | — | 50,1% (44,1–51,1) |
| RAM Varnish, MiB | 165 (164–230) | 452 (395–536) | 420 (409–519) |
| RAM Redis cache, MiB | 270 | — | 268 |
| świeżość ceny p95, s (przebiegi z poprawnym werdyktem) | 5,6 (tylko przebieg 1) | 7,3 i 7,2 | 12,0 i 13,2 |

RAM sklepu nie ma w tabeli. Zwykle wynosi 570–740 MiB, ale w A (przebieg 1) i B (przebieg 2) raz wyszło 1,6–1,7 GiB.
Skoku nie ma w C, a w A i B nie powtarza się, więc nie ma z niego wniosku o wariancie.

## Porównanie w obrębie przebiegu

CPU sklepu, ms na odsłonę, rozgrzany:

| przebieg | A | B | C |
|---|---|---|---|
| 1 (stałe zasilanie) | 40,7 | 33,9 | 33,1 |
| 2 (bateria; A po powrocie prądu) | 47,0 | 33,7 | 32,7 |
| 3 (po przerwie, cały przebieg) | 46,6 | 41,9 | 39,6 |

- W każdym przebiegu B i C zużywają o 10–30% mniej CPU sklepu niż A.
- W każdym przebiegu B i C mają niższe p95 i p99 HTML i RSC niż A.
- B i C różnią się w granicach rozrzutu.

## Świeżość i unieważnianie

Świeżość ceny p95 bierze się tylko z przebiegów z poprawnym werdyktem `writes.js`.

- **B:** 7,3 i 7,2 s.
- **C:** 12,0 i 13,2 s. Gorsza świeżość C z przebiegu 1 powtórzyła się, więc to nie był szum. Prawdopodobna przyczyna to
  druga warstwa cache (ISR w Redisie pod Varnishem); tych pomiarów nie rozkładano na warstwy.
- **A:**
  - przebieg 2: p95 46,9 s, choć werdykt był poprawny;
  - przebieg 3 i jego jedna powtórka: brak pomiaru, bo zmiany nie pojawiły się w limicie czasu (p95 65 i 47 s);
  - przy stałym zasilaniu A miał 5,6 s.
  - Bez przebiegu na stałym zasilaniu nie da się rozstrzygnąć, czy to skutek hosta, czy A gorzej znosi spowolnienie.
    Nie wpływa to na wybór, bo A nie jest kandydatem.
- **B i C w przebiegu 2:** brak pomiaru (16 i 5 zapisów nadrabianych, generator nie utrzymał tempa na baterii).
  Świeżość z tych przebiegów (p95 8,4 s w obu) jest tylko orientacyjna.

## Rekomendacja: wariant B (bez zmian)

Rekomendacja z `frontend-cache-recommendation-a-e-2026-12-07.md` pozostaje aktualna: **B ≈ C > A > D ≈ E**.

- **B i C wobec A:** we wszystkich trzech przebiegach, także zakłóconych, B i C mają mniej CPU sklepu na odsłonę
  i niższe opóźnienia niż A.
- **B wobec C:**
  - CPU i opóźnienia są w granicach rozrzutu;
  - B ma powtarzalnie lepszą świeżość ceny (p95 ok. 7 wobec 12–13 s);
  - B ma jedną warstwę cache stron i nie potrzebuje `redis-cache`, własnego handlera ISR ani łatki Next.js.
- **Czego te dane nie potwierdzają:** rozrzutu przepustowości i p95 przy 40 it/s. Wymagałoby to powtórzenia
  przebiegów 2 i 3 przy stałym zasilaniu (ok. 2,5 h). Właściciel zdecydował, że raport powstaje bez tej powtórki,
  a wniosek od niej nie zależy.

Warunki przed wdrożeniem B i decyzje właściciela są bez zmian (`frontend-cache-recommendation-2026-12-07.md`):
- R3;
- świeżość listingu;
- stary slug i kategorie;
- 24 h starego HTML po wyczerpanych ponowieniach.
