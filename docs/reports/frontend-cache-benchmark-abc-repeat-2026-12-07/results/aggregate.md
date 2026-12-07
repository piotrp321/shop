
### A

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 40,7 | 47,0 | 46,6 | 46,6 | 40,7 | 47,0 | 6,3 | 14% |
| sklep, ms CPU/odsłonę (zimny) | 44,8 | 50,6 | 49,6 | 49,6 | 44,8 | 50,6 | 5,8 | 12% |
| RAM sklep, MiB (rozgrzany, średnia) | 1729 | 595 | 572 | 595 | 572 | 1729 | 1156 | 194% |
| RAM Varnish, MiB (rozgrzany, średnia) | 230 | 165 | 164 | 165 | 164 | 230 | 66,5 | 40% |
| RAM redis-cache, MiB (rozgrzany, średnia) | 269 | 270 | 270 | 270 | 269 | 270 | 0,5 | 0% |
| HTML p95 ms (rozgrzany) | 292 | 496 | 439 | 439 | 292 | 496 | 205 | 47% |
| HTML p99 ms (rozgrzany) | 470 | 855 | 698 | 698 | 470 | 855 | 385 | 55% |
| RSC p95 ms (rozgrzany) | 300 | 523 | 476 | 476 | 300 | 523 | 224 | 47% |
| RSC p99 ms (rozgrzany) | 525 | 928 | 793 | 793 | 525 | 928 | 403 | 51% |
| maks. utrzymana przepustowość, it/s | 39,8 | 29,8 | 29,9 | 29,9 | 29,8 | 39,8 | 10,0 | 33% |
| p95 na kroku 40 it/s, ms | 1610 | 2551 | 3251 | 2551 | 1610 | 3251 | 1640 | 64% |
| Varnish hit/(hit+miss), % (rozgrzany) | 86,2 | 86,1 | 86,1 | 86,1 | 86,1 | 86,2 | 0,1 | 0% |
| Varnish API z cache, % żądań API | — | 86,1 | 86,1 | 86,1 | 86,1 | 86,1 | 0,1 | 0% |
| ISR redis-cache trafienia, % | 46,0 | 46,0 | 46,5 | 46,0 | 46,0 | 46,5 | 0,6 | 1% |
| świeżość ceny p50 s | 5,0 | 10,8 | — | 7,9 | 5,0 | 10,8 | 5,8 | 73% |
| świeżość ceny p95 s | 5,6 | 46,9 | — | 26,2 | 5,6 | 46,9 | 41,3 | 157% |

### B

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 33,9 | 33,7 | 41,9 | 33,9 | 33,7 | 41,9 | 8,2 | 24% |
| sklep, ms CPU/odsłonę (zimny) | 39,8 | 40,8 | 45,0 | 40,8 | 39,8 | 45,0 | 5,1 | 13% |
| RAM sklep, MiB (rozgrzany, średnia) | 739 | 1639 | 589 | 739 | 589 | 1639 | 1050 | 142% |
| RAM Varnish, MiB (rozgrzany, średnia) | 536 | 452 | 395 | 452 | 395 | 536 | 141 | 31% |
| HTML p95 ms (rozgrzany) | 184 | 223 | 279 | 223 | 184 | 279 | 94,5 | 42% |
| HTML p99 ms (rozgrzany) | 348 | 416 | 507 | 416 | 348 | 507 | 158 | 38% |
| RSC p95 ms (rozgrzany) | 208 | 226 | 326 | 226 | 208 | 326 | 117 | 52% |
| RSC p99 ms (rozgrzany) | 406 | 492 | 607 | 492 | 406 | 607 | 200 | 41% |
| maks. utrzymana przepustowość, it/s | 39,8 | 49,8 | 29,8 | 39,8 | 29,8 | 49,8 | 20,0 | 50% |
| p95 na kroku 40 it/s, ms | 272 | 326 | 2865 | 326 | 272 | 2865 | 2593 | 794% |
| Varnish hit/(hit+miss), % (rozgrzany) | 84,3 | 83,5 | 83,7 | 83,7 | 83,5 | 84,3 | 0,8 | 1% |
| Varnish HTML z cache, % odsłon HTML | — | 63,0 | 67,2 | 65,1 | 63,0 | 67,2 | 4,2 | 7% |
| Varnish API z cache, % żądań API | — | 86,2 | 86,3 | 86,2 | 86,2 | 86,3 | 0,1 | 0% |
| świeżość ceny p50 s | 5,1 | — | 5,1 | 5,1 | 5,1 | 5,1 | 0,0 | 0% |
| świeżość ceny p95 s | 7,3 | — | 7,2 | 7,3 | 7,2 | 7,3 | 0,2 | 2% |

### C

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 33,1 | 32,7 | 39,6 | 33,1 | 32,7 | 39,6 | 7,0 | 21% |
| sklep, ms CPU/odsłonę (zimny) | 39,0 | 37,8 | 48,8 | 39,0 | 37,8 | 48,8 | 11,1 | 28% |
| RAM sklep, MiB (rozgrzany, średnia) | 572 | 576 | 579 | 576 | 572 | 579 | 7,7 | 1% |
| RAM Varnish, MiB (rozgrzany, średnia) | 519 | 420 | 409 | 420 | 409 | 519 | 110 | 26% |
| RAM redis-cache, MiB (rozgrzany, średnia) | 268 | 269 | 268 | 268 | 268 | 269 | 1,2 | 0% |
| HTML p95 ms (rozgrzany) | 215 | 185 | 334 | 215 | 185 | 334 | 149 | 69% |
| HTML p99 ms (rozgrzany) | 397 | 368 | 610 | 397 | 368 | 610 | 241 | 61% |
| RSC p95 ms (rozgrzany) | 227 | 230 | 395 | 230 | 227 | 395 | 168 | 73% |
| RSC p99 ms (rozgrzany) | 418 | 496 | 726 | 496 | 418 | 726 | 308 | 62% |
| maks. utrzymana przepustowość, it/s | 39,8 | 39,8 | 29,8 | 39,8 | 29,8 | 39,8 | 10,0 | 25% |
| p95 na kroku 40 it/s, ms | 597 | 1308 | 3605 | 1308 | 597 | 3605 | 3008 | 230% |
| Varnish hit/(hit+miss), % (rozgrzany) | 80,0 | 80,2 | 79,0 | 80,0 | 79,0 | 80,2 | 1,2 | 2% |
| Varnish HTML z cache, % odsłon HTML | — | 71,4 | 62,9 | 67,1 | 62,9 | 71,4 | 8,5 | 13% |
| Varnish API z cache, % żądań API | — | 82,1 | 81,6 | 81,8 | 81,6 | 82,1 | 0,6 | 1% |
| ISR redis-cache trafienia, % | 44,1 | 51,1 | 50,1 | 50,1 | 44,1 | 51,1 | 7,1 | 14% |
| świeżość ceny p50 s | 5,2 | — | 5,1 | 5,1 | 5,1 | 5,2 | 0,1 | 2% |
| świeżość ceny p95 s | 12,0 | — | 13,2 | 12,6 | 12,0 | 13,2 | 1,2 | 9% |

### Unieważnianie (werdykty)

| wariant | przebieg | świeżość p50 / p95 s | werdykt writes.js | zapisy nadrabiane | katalog |
|---|---|---|---|---|---|
| A | 1 | 5,0 / 5,6 | a measurement at the rate, the index consistent | 0 | `run1/A/inval` |
| A | 2 | 10,8 / 46,9 | a measurement at the rate, the index consistent | 0 | `R2/A/inval` |
| A | 3 | 10,1 / 64,8 | NO MEASUREMENT: 1 changes not seen within the freshness timeout: the percentiles of the fr | 0 | `R3-inval/A/inval` |
| B | 1 | 5,1 / 7,3 | a measurement at the rate, the index consistent | 0 | `run1/B/inval` |
| B | 2 | 5,3 / 8,4 | NO MEASUREMENT: 16 catch-up writes (sent later than the stall tolerance after their time,  | 16 | `R2/B/inval` |
| B | 3 | 5,1 / 7,2 | a measurement at the rate, the index consistent | 0 | `R3/B/inval` |
| C | 1 | 5,2 / 12,0 | a measurement at the rate, the index consistent | 0 | `run1/C/inval` |
| C | 2 | 5,1 / 8,4 | NO MEASUREMENT: 5 catch-up writes (sent later than the stall tolerance after their time, i | 5 | `R2/C/inval` |
| C | 3 | 5,1 / 13,2 | a measurement at the rate, the index consistent | 0 | `R3/C/inval` |
