# PERF-4 wariant A: stan wstrzymanej pracy (2026-12-01)

Gałąź `claude/perf-4-variant-a` (na `develop`): kod R1–R5 gotowy, przegląd `/code-review` high (3 znaleziska naprawione)
i `verifier` (opus, 0 potwierdzonych błędów; `test_oidc` naprawione). `make -C apps/api check` OK, testy persystencji OK.
PR nie jest otwarty. Obrazy `pa-api:a`/`pa-api:classic` są sprzed commitów ff62f425…1350a2a6 (przebudować przed pomiarem).

Wyniki nocne (`measurement/pa-2026-11-30-night.txt`, skrypt `measurement/pa.sh`):
- P1 ×3,2–7,5 w (a) i ×3,3–7,3 w (b); P2 p95 przy N=1 lepszy niż classic; W13 0 rozbieżności; P3b 0 błędów, ≤16 połączeń.
- P10 PostgreSQL: odmowa ×3 i stop — proces żyje, `/health` 200, kody jak classic; pause — wątki wiszą w A i classic (dopuszczone).

Niezakończone:
- P10 PostgreSQL DROP ×3 (czas oczekiwania wątków A vs classic; weryfikator: A robi 2 próby połączenia zamiast 1 → możliwe 2× limit SYN; gdy A trzyma wątki istotnie dłużej, decyzja właściciela).
- P10 Elasticsearch, W14 (2 h przy 70%).
- Klasy kodów po powrocie po odmowie (A do 7,5 tys., classic do 2 tys. odpowiedzi ≠ 200 w `back`; kryterium 0 × 5xx) — `bench.js` liczy już klasy.
- Raport `docs/reports/perf-4-variant-a-2026-12-01.md`, ponowne profilowanie (skrypty #1031), PR do `develop`.
- PR #1035 (sync main → develop) czeka na zgodę właściciela.
