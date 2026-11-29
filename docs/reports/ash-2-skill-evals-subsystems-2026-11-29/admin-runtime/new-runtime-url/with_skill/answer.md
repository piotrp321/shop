# VITE_DOCS_URL w panelu: co trzeba zmienić

Panel bierze adresy z dwóch miejsc. Lokalnie (`vite dev`) czyta `import.meta.env` ze zmiennych kontenera `admin` w compose. W obrazie `prod` czyta `window.__ADMIN_CONFIG__` z `/config.js`, który przy starcie kontenera zapisuje `docker/40-admin-config.sh`. Funkcja `readUrl` (`apps/admin/src/config/index.ts`) sprawdza najpierw `window.__ADMIN_CONFIG__`, a potem `import.meta.env`. Nowy adres musi więc trafić do obu ścieżek. Najprościej skopiować to, co zrobiono dla `VITE_STORE_URL` (spec: `docs/features/admin-design/spec.md`, D6). Wszystkie jego wystąpienia znajdziesz przez `git grep VITE_STORE_URL`.

## Kod panelu (`apps/admin`)

1. **`src/config/index.ts`**: dopisz `"VITE_DOCS_URL"` do typu `ConfigKey`, bo `readUrl` przyjmuje tylko klucze z tej unii. `import.meta.env` wolno czytać wyłącznie w `src/config` (`apps/admin/CLAUDE.md`).
2. **`src/env.d.ts`**: dodaj pole `readonly VITE_DOCS_URL: string` w `ImportMetaEnv`, z komentarzem w stylu pozostałych pól. Dopisz też klucz do unii w typie `Window.__ADMIN_CONFIG__`.
3. **`src/layout/AppTopbar.vue`**: dodaj `const docsUrl = readUrl("VITE_DOCS_URL")` i link w szablonie, tak jak link „Sklep”. Link ma polską nazwę dostępną i informację, że otwiera się w nowej karcie (wzór: test „links the store from VITE_STORE_URL…”). Działa z klawiatury i mieści się w topbarze na 375 px.
4. **Testy**:
   - `tests/AppTopbar.test.ts`: przypadek z linkiem dokumentacji (adres, nowa karta, nazwa).
   - `vitest.config.ts`: dodaj `VITE_DOCS_URL` do `test.env`, obok `VITE_STORE_URL: "http://store.test"`. Bez tego każdy test, który montuje topbar albo layout, padnie na błędzie `VITE_DOCS_URL is not set`.
   - `tests/config.test.ts`: zmieniaj tylko wtedy, gdy testuje listę kluczy.

## Lokalnie (compose)

5. **`infra/docker-compose.yml`**, usługa `admin`, sekcja `environment`: dodaj `VITE_DOCS_URL: <adres>`. `public/config.js` zostaje pusty, bo lokalnie adres przychodzi ze zmiennej Vite.
   Uwaga: kontener `admin` trzeba utworzyć na nowo (`make up`), bo zmienne środowiska czyta tylko przy starcie.

## Obraz produkcyjny

6. **`docker/40-admin-config.sh`**:
   - dodaj `docs_url="$(json_value VITE_DOCS_URL)"`;
   - dodaj `entry VITE_DOCS_URL "$docs_url"` w bloku zapisu, przed pętlą kluczy `SENTRY_*`;
   - popraw komentarz nagłówka („the four URLs” → pięć adresów).

   `json_value` już odrzuca brak zmiennej, pustą wartość, biały znak i znak sterujący. Escapuje też `"` i `\`, więc nic więcej nie trzeba dopisywać.
7. **`Dockerfile`**: popraw komentarz przed etapem `prod`, który wylicza zmienne `/config.js`. Etapy obrazu się nie zmieniają, bo adres nie jest wkompilowany w bundel, tylko czytany przy starcie.
8. **`docker/nginx.conf` i `security-headers.conf`**: nic do zmiany. CSP ogranicza `script-src`, a nie zwykłe linki `<a href>`. `/config.js` ma już `no-cache`.
9. **`infra/k8s/tests/test_admin_config.py`**: dodaj zmienną do bazowego środowiska testu i do oczekiwanego `config.js`. Dodaj też przypadek błędu: brak `VITE_DOCS_URL` albo pusta wartość kończy skrypt błędem z nazwą zmiennej. Test biegnie w `make -C infra/k8s check`.

## Chart (wymagany w tym samym PR co compose)

Główny `CLAUDE.md` mówi: „Chart `infra/k8s/charts/shop` odzwierciedla compose”. Bez zmiany w chartcie kontener `prod` w klastrze nie wystartuje, bo skrypt zakończy start błędem z nazwą zmiennej.

10. **`infra/k8s/charts/shop/templates/admin.yaml`**: dodaj `- name: VITE_DOCS_URL` z wartością dla środowiska. Może to być stała z `values.yaml` albo adres z `shop.url`, zależnie od tego, gdzie leży dokumentacja.
11. **`infra/k8s/tests/test_workloads.py`**: dopisz asercję w `test_admin_gets_its_urls_for_config_js` (ci, a w razie potrzeby prod).
12. **`infra/k8s/smoke/checks.py`**, `check_admin_config`: sprawdź, że `/config.js` ma `VITE_DOCS_URL` środowiska.

## Dokumentacja

13. Zaktualizuj w tym samym commicie:
    - spec funkcji, która dodaje link: nową albo `docs/features/admin-design/spec.md` / `walking-skeleton/spec.md`, gdzie opisany jest topbar;
    - skill `.claude/skills/admin-runtime/SKILL.md`, który wylicza „cztery adresy” w sekcjach „Adresy i `/config.js`” i „Obraz produkcyjny”.

    `apps/admin/CLAUDE.md` nie wylicza adresów, więc go nie zmieniasz.

## Weryfikacja (po zmianie, nie uruchamiałem)

- `make -C apps/admin check` i testy panelu;
- `make -C infra/k8s check` (test skryptu i chartu);
- `docker build --target prod apps/admin` działa bez stosu;
- test dymny chartu `make -C infra/k8s smoke` sprawdza `/config.js` na obrazie produkcyjnym.

Ścieżkę błędu skryptu (brak zmiennej) pokazuje test z punktu 9.

## Otwarte decyzje

- **Docelowy adres.** W repo nie ma usługi z dokumentacją, więc trzeba ustalić wartość dla compose, CI i prod (zewnętrzny URL? subdomena `shop.url`?).
- **Wymagany czy opcjonalny.** Powyżej zakładam, że adres jest wymagany, jak cztery obecne: brak zmiennej zatrzymuje start, a `readUrl` rzuca błąd. Jeśli link ma być opcjonalny (topbar bez linku, gdy adresu nie ma), to:
  - w skrypcie trzeba użyć `json_value VITE_DOCS_URL optional` i warunkowego `entry`, jak dla `SENTRY_*`;
  - w `src/config` potrzebna jest osobna funkcja odczytu zwracająca `null`, bo `readUrl` przy braku rzuca błąd;
  - test musi pokazać plik bez klucza.

  To zmiana zasady konfiguracji, więc wymaga decyzji przed implementacją.
