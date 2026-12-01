# PERF-3 PR 4: stan wstrzymanych pomiarów (2026-12-01, 17:15)

Wstrzymane decyzją właściciela (reorganizacja programu PERF). Wyniki surowe: `~/perf3-pr4-results-2026-12-01.tgz`
(katalogi `res2/` ważna seria K4/K5/K7/K9, `res3/k2-run1`, `res3-invalid/` odrzucone; `res/`, `res-depleted/`,
`res-stale-cache/` serie błędne, opis niżej). Stos: perf-server (profil `server`, 10 mln, cpuset 0-7, API prod).

## Wyniki ważne (res2, 3 przebiegi, zamówienia 201 bez 409)

- K5 (ES pause 60 s, 15 listingów/s przez sklep): koszyk max 97 ms, zamówienia max 151 ms, 0 5xx, 0 niewysłanych,
  zamówienia 180–181 jak bez pauzy; listingi R3/503 od razu, pełne po wznowieniu w 0–0,1 s. Spełnione (bez panelu).
- K7: 15/s na API: koszyk max 365 ms, zamówienia max 135 ms, 0 5xx; 40/s: koszyk max 95 ms, zamówienia max 158 ms,
  powrót pełnych listingów 0–18 s. Spełnione dla koszyka i zamówień.
- K9 (Redis pause 45 s): koszyk max 218 ms, zamówienia max 327 ms, 0 błędów. Spełnione.
- K4 (ES stop 5 min): koszyk max 91 ms, zamówienia max 172 ms, 0 500, pełne listingi 12 s po starcie ES (2 przebiegi;
  drugi na adresach użytych wcześniej, cache ES wyczyszczony restartem).
- K2 (steady 338/s, 1 przebieg): `store` OOM przy 1 GB po ok. minucie; `store-checkout` i API bez restartu, 9066
  zamówień i płatności; k6 nie utrzymał tempa (84 750 opuszczonych iteracji odczytu): to nie jest pomiar w tempie.

## Niezakończone

- K5 z równoległym panelem (panel losował mieszankę w trakcie pauzy; poprawka: `PANEL_MIX` z gotowego pliku).
- K3 (skok W8 100), K8 (A = 1, 2, 4), K2 przebiegi 2–3, pomiar limitera przy 2 × K1 (K9 część 2), K10 (skrypt
  k3d gotowy w archiwum: `k10.sh`, niesprawdzony uruchomieniem), raport, wartości S/A/zasoby w konfiguracji, PR.

## Potwierdzone problemy

- `store` pada na OOM przy 2 × K1 z limitem 1 GB (K2).
- Narzędzia: powtarzane przebiegi trafiały w limit nieopłaconych zamówień (5/adres, 35 min) — poprawione
  `LOAD_IP_ROUND`; plik adresów 60 000 listingów wystarcza na ok. 10 przebiegów K5.
- perf-server: `make up` nie czyści cache prod Symfony (po zmianie kodu `cache:clear --no-debug` i restart);
  build sklepu `next build` pada przy 1 GB (build z 4 GB, potem `docker update --memory 1g`).
- Błąd `TooManyUnpaidOrders` jest logowany jako CRITICAL mimo odpowiedzi 409 (poza zakresem, do zgłoszenia).
- #1036 (poprawka smoke) czeka na zgodę na merge.
