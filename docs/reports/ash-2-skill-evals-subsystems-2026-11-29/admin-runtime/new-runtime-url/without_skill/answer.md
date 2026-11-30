# VITE_DOCS_URL w panelu: co zmienić

Panel ma dwa źródła konfiguracji i nowy klucz trzeba dodać do obu. W dev (compose, `vite dev`) adres pochodzi z `import.meta.env`. W obrazie `prod` (nginx) pochodzi z `window.__ADMIN_CONFIG__`, czyli z pliku `/config.js`, który przy starcie kontenera zapisuje `docker/40-admin-config.sh` ze zmiennych środowiska. Oba źródła czyta wyłącznie `readUrl()` z `src/config`. Zmienna `VITE_*` nie jest wpiekana w bundle przy `npm run build`, bo w etapie `build` Dockerfile nie ma `ARG` ani `ENV` adresów. Ten sam obraz działa więc w każdym środowisku, a wartość daje środowisko uruchomieniowe.

Gotowym wzorem jest dodanie `VITE_STORE_URL` (link „Sklep” w topbarze), opisane w `docs/features/admin-design/spec.md`, „Adres sklepu”. Lista poniżej powtarza to samo dla nowego klucza.

## Kod panelu (`apps/admin`)

1. **`src/config/index.ts`**: dopisz `"VITE_DOCS_URL"` do typu `ConfigKey`. Bez tego `readUrl("VITE_DOCS_URL")` nie przejdzie `vue-tsc`. `import.meta.env` czytamy tylko tutaj (zasada z `apps/admin/CLAUDE.md`), więc komponent też korzysta z `readUrl`.
2. **`src/env.d.ts`**: dodaj `readonly VITE_DOCS_URL: string;` (z komentarzem) w `ImportMetaEnv` i `"VITE_DOCS_URL"` w kluczach `Window.__ADMIN_CONFIG__`.
3. **`src/layout/AppTopbar.vue`**: `const docsUrl = readUrl("VITE_DOCS_URL");` i link zrobiony jak link „Sklep”: nowa karta, `rel="noopener noreferrer"`, ikona Lucide z `aria-hidden` i polska nazwa dostępna, która mówi, że link otwiera się w nowej karcie (np. „Dokumentacja (otwiera się w nowej karcie)”). Sprawdź też układ topbaru przy 375 px: obok wyszukiwarki, „Sklep” i „Konto” może zabraknąć miejsca, więc poniżej jakiegoś progu link może zostać samą ikoną z tą samą nazwą dostępną.
4. **`vitest.config.ts`**: dopisz `VITE_DOCS_URL: "http://docs.test"` do `test.env`. Bez tego każdy test, który montuje `AppTopbar`/`AppLayout`, rzuci wyjątek z `readUrl` („is not set”).
5. **Testy (Vitest)**:
   - `tests/AppTopbar.test.ts`: przypadek jak „links the store from VITE_STORE_URL…”, czyli `href` z konfiguracji (bez końcowego `/`), `target="_blank"`, `rel`, nazwa dostępna.
   - `tests/config.test.ts`: nic nie trzeba dopisywać, bo logika `readUrl` się nie zmienia. Wystarczy, że nowy klucz istnieje w typie.
6. **`docker/40-admin-config.sh`**: `docs_url="$(json_value VITE_DOCS_URL)"` przed zapisem pliku i `entry VITE_DOCS_URL "$docs_url"` w bloku zapisu. Popraw komentarz nagłówka („four URLs” → five). Skrypt sam odrzuca brak, pustą wartość oraz biały i sterujący znak, podając nazwę zmiennej.
7. **`Dockerfile`**: popraw tylko komentarz przy etapie `prod`, który wylicza zmienne `/config.js`. Etap `build` się nie zmienia, bo adresu nie wpiekamy.
8. **`index.html`, `docker/nginx.conf`, `security-headers.conf`**: bez zmian. `/config.js` jest już ładowany i ma `no-cache`. Zwykły link `<a href>` do innego hosta nie podlega CSP (`script-src 'self'` dotyczy tylko skryptów), więc nagłówki zostają.

## Lokalnie (compose)

9. **`infra/docker-compose.yml`**, usługa `admin`, sekcja `environment`: `VITE_DOCS_URL: <adres>` obok `VITE_STORE_URL`. Vite czyta env przy starcie dev servera, więc po zmianie trzeba odtworzyć kontener (`make up`, nie samo przeładowanie strony).

## Obraz produkcyjny i klaster

Zasada z głównego `CLAUDE.md` mówi, że zmiana zmiennej w compose wymaga tej samej zmiany w chartcie w tym samym PR. Zmiana `infra/docker-compose.yml` uruchamia też w CI `make -C infra/k8s check`.

10. **`infra/k8s/charts/shop/templates/admin.yaml`**: nowy wpis `env` `VITE_DOCS_URL`. Bez niego kontener `prod` po wdrożeniu nie wystartuje, bo `40-admin-config.sh` zakończy się błędem „VITE_DOCS_URL is not set”. Jeśli adres jest zewnętrzny i inny dla każdego środowiska, potrzebna jest wartość w `values.yaml` (np. `admin.docsUrl`) z komentarzem, a może i walidacja „required”, jak `domain`.
11. **`infra/k8s/tests/test_admin_config.py`**: dopisz klucz do `URLS` i do oczekiwanego pliku `URLS_ONLY`. Testy brakującej, pustej i białej wartości iterują po `URLS`, więc obejmą nowy klucz same, łącznie ze ścieżką błędu.
12. **`infra/k8s/tests/test_workloads.py`**: asercja wartości `VITE_DOCS_URL` w wyrenderowanym chartcie, dla wartości domyślnych i profilu prod (jak przy `VITE_STORE_URL`, linie ~277–287).
13. **`infra/k8s/smoke/checks.py`**, `check_admin_config()`: oczekiwanie, że `/config.js` ma `"VITE_DOCS_URL": "<adres środowiska>"`.

## Dokumentacja

14. **`docs/features/admin-design/spec.md`**: punkt „Adres dokumentacji” wzorem „Adresu sklepu” (klucz, miejsce w topbarze, compose, chart, testy) i dopisanie linku do opisu topbaru. W tym samym commicie popraw zdania, które przestaną być prawdziwe: „cztery adresy” w komentarzach skryptu i testu, „czwarty klucz” w specyfikacji oraz opis topbaru w `docs/features/walking-skeleton/spec.md` (wiersz ~886), jeśli wylicza jego linki. `apps/admin/CLAUDE.md` nie wymaga zmian, bo zasady zostają te same, a `src/config` opisuje „adresy API, Keycloaka i panelu” ogólnie. Ewentualnie dopisz „i dokumentacji”.

## Weryfikacja (po implementacji, nie uruchamiałem)

- `make -C apps/admin check` i `make -C apps/admin test`.
- `make -C infra/k8s check`, bo obejmuje `test_admin_config.py`, `test_workloads.py` i render chartu.
- `make check` z katalogu głównego, bo zmiana dotyka compose i chartu.
- Ścieżka błędu: start obrazu `prod` bez `VITE_DOCS_URL` kończy się błędem z nazwą zmiennej. Pokrywa to `test_admin_config.py`.
- Link „Sklep” nie ma osobnego testu E2E, więc tu też nie trzeba go dopisywać. Test dymny po wdrożeniu sprawdzi `/config.js`.

## Otwarte decyzje (do właściciela)

- **Jaki adres ma dokumentacja?** W repo nie ma usługi ani hosta dokumentacji: compose ma API, Keycloak, panel, sklep i inne, ale żadnych „docs”. Od odpowiedzi zależy wartość w compose i chartcie. Może to być zewnętrzny adres, np. repo albo strona z dokumentacją, wtedy jest wspólny dla wszystkich środowisk i siedzi w `values.yaml`. Może to być też nowy subdomenowy host `docs.<domain>`, ale to nowa usługa, ingress i osobna decyzja, wykraczająca poza „adres konfiguracyjny”.
- **Wymagany czy opcjonalny klucz?** Wzorzec adresów (`VITE_*`) jest wymagany: brak zatrzymuje start, a `readUrl` rzuca wyjątek. Jeśli link ma się pokazywać tylko tam, gdzie dokumentacja istnieje, lepszy byłby klucz opcjonalny jak `SENTRY_*`, czyli wpis tylko przy niepustej wartości, odczyt osobną funkcją zwracającą `null` i brak linku bez wartości. To zmienia kontrakt `src/config` i testy skryptu: przypadek bez zmiennej daje plik bez klucza, a biały znak nadal oznacza błąd.
- Zakres jest większy niż drobna poprawka: obejmuje panel, compose, chart, testy i specyfikację. Według zasad repo zaczynamy więc od aktualizacji specyfikacji (`docs/features/admin-design/spec.md`) i planu do akceptacji, a dopiero potem piszemy kod.
