# Shop monorepo – wizja projektu

## Co budujemy

Platformę e-commerce w monorepo: API w Symfony, sklep dla klientów i panel administracyjny.
Branża: sport i outdoor, szeroki asortyment w kilku działach. Nazwa sklepu: „Worf” (domena worf.pl).

Shop jest demonstracyjną platformą e-commerce i projektem pokazowym pracy agentów (`docs/adr/agentic-software-house.md`), a nie
sklepem do prowadzenia rzeczywistej sprzedaży. Projekt ma dwa cele:

1. Działający sklep z realistyczną domeną (katalog, ceny, koszyk, checkout, zamówienia, płatności,
   stany magazynowe), zbudowany tak, jak buduje się system produkcyjny. Płatności, wysyłkę i pocztę zamówień
   pokazują symulatory i Mailpit.
2. Powtarzalny workflow pracy z AI: większość kodu piszą agenci Claude Code, prowadzeni przez specyfikacje,
   zasady projektu, niezależne review i CI. Zasady pracy z agentami (`CLAUDE.md`, `.claude/`) są równie ważnym
   rezultatem jak sam kod.

Zakres MVP (sekcja niżej) jest zrealizowany. Kolejny cel to kompletność istniejących procesów klienta i obsługi
sklepu, wyszukiwarki i katalogu na publicznym demo worf.pl (sekcja „Zakres po MVP”).

## Aplikacje

| Aplikacja | Stos | Rola |
|---|---|---|
| `apps/api` | PHP 8.5, Symfony 8, Doctrine ORM, PostgreSQL | REST API, cała logika biznesowa |
| `apps/store` | Next.js (App Router), React, TypeScript, Tailwind CSS 4, shadcn/ui | Sklep dla klientów, SSR pod SEO |
| `apps/admin` | Vue 3, Vite, TypeScript, Pinia, Vue Router, Tailwind CSS 4, shadcn-vue (Reka UI), Lucide | Panel dla obsługi sklepu |
| `infra` | Docker Compose | Postgres, Redis, Elasticsearch, RabbitMQ, Keycloak, Garage, imgproxy, Varnish, Mailpit |

Wszystko działa w Dockerze. Na komputerze nie jest potrzebny ani PHP, ani Node.

## Rola poszczególnych usług

- **PostgreSQL** – źródło prawdy dla wszystkich contextów.
- **Elasticsearch** – wyszukiwanie i filtrowanie produktów w sklepie. Tylko model odczytu, odbudowywany z Postgresa.
  Analizę tekstu polskiego (stemming) robi oficjalna wtyczka `analysis-stempel`, dlatego usługa działa na własnym
  obrazie (`infra/elasticsearch/Dockerfile`: obraz Elasticsearch z zainstalowaną wtyczką). Indeks należy do Catalog
  i zawiera warianty produktów z cenami i dostępnością. Catalog bierze je przez port do oferty Cart
  (`ProductOfferFacts`), więc „możliwy do kupienia” i cena „od” liczą się tak samo jak na kafelku, a Catalog nie
  zależy od Pricing, Inventory ani Cart. Zmiany cen i stanów aktualizują indeks przez zdarzenia.
- **Redis** – sesje sklepu i limity rate limitera (`noeviction`); sklep nie ma własnego cache stron.
- **RabbitMQ** – komunikaty asynchroniczne przez Symfony Messenger: zdarzenia domenowe między contextami,
  indeksowanie w ES, e-maile, unieważnianie cache sklepu.
- **Keycloak** – tożsamość użytkowników w dwóch osobnych realmach (szczegóły w sekcji „Klienci i pracownicy”).
  API tylko waliduje tokeny JWT i mapuje role, nigdy nie przechowuje haseł.
- **Garage** – magazyn plików zgodny z S3. Przechowuje oryginały zdjęć produktów w prywatnym buckecie.
  API zapisuje przez Flysystem, więc w produkcji wystarczy podmienić adapter na prawdziwe S3.
- **imgproxy** – serwuje zdjęcia: czyta oryginał z Garage i na żądanie skaluje, przycina i konwertuje
  do formatu wskazanego w adresie (WebP). Adresy są podpisane (HMAC), więc nikt z zewnątrz nie wygeneruje dowolnych rozmiarów
  i nie obciąży serwera. W produkcji przed imgproxy stoi CDN, który cache'uje wyniki.
- **Varnish** – HTTP cache przed publicznymi endpointami odczytu API (katalog, wyszukiwarka, filtry).
  Odciąża API i Elasticsearch przy renderach list i wyszukiwarki, gdzie te same zapytania
  powtarzają się bardzo często. Serwer sklepu czyta przez niego katalog pod osobnym adresem (`API_CATALOG_URL`);
  koszyk, kasa i logowanie idą do API bezpośrednio (`API_INTERNAL_URL`). Varnish nie ma portu na hoście,
  a `PURGE` wymaga sekretu. Unieważnianie precyzyjne przez tagi (xkey), opisane niżej.
- **Mailpit** – przechwytuje e-maile wysyłane lokalnie (potwierdzenia zamówień), z podglądem w przeglądarce.

## Zdjęcia produktów

- Panel wysyła oryginał (JPEG, PNG, WebP, AVIF albo HEIC; bez SVG) do API, API waliduje typ po zawartości,
  rozmiar i rozdzielczość i zapisuje w Garage pod kluczem wyliczonym z treści pliku, więc adres obrazu o danej
  treści nigdy się nie zmienia. Oryginał nie jest nigdy serwowany bezpośrednio.
- Zestaw rozmiarów jest zamknięty i zdefiniowany w jednym miejscu w API (miniatura, lista, karta produktu, zoom),
  każdy w kilku szerokościach dla `srcset`. Miniatura, lista i karta produktu mają stałe proporcje (przycięcie);
  `zoom` pokazuje całe zdjęcie bez przycinania (proporcje oryginału, szerokości 1280, 1920 i 2560, bez powiększania
  ponad oryginał) i służy do powiększenia na karcie produktu.
- API w odpowiedziach zwraca gotowe, podpisane adresy imgproxy dla każdego rozmiaru, szerokości i formatu.
  Podpisuje jeden serwis po stronie API, klucz podpisu nigdy nie trafia do frontów.
- Wyjątek od imgproxy: zdjęcia działów strony głównej (kafelki, kółka, karty) to statyczne, zoptymalizowane
  pliki WebP w repozytorium sklepu, responsywne (osobny kadr i szerokości dla telefonu, budżet rozmiaru na plik,
  telefon nie pobiera pliku szerokiego ekranu); generuje je skrypt sklepu z jednej listy rozmiarów, nie panel ani API.
- Zdjęcia wychodzą w WebP. AVIF nie jest generowany, bo jego kodowanie na żądanie mocno obciąża CPU małego
  serwera; można go dodać później jako kolejny format w liście rozmiarów.
- Format jest częścią podpisanego adresu. imgproxy nie wybiera go po nagłówku `Accept`, bo przed
  imgproxy stoi darmowy Cloudflare, który nie obsługuje Vary for Images. Każdy wariant musi mieć jednoznaczny
  adres dla CDN.
- Sklep renderuje zwykły `<img srcset>` z gotowych adresów WebP z odpowiedzi API. Wbudowana optymalizacja
  obrazów Next.js jest wyłączona, żeby obrazy nie były przetwarzane dwa razy.

## Klienci i pracownicy

Klient sklepu (`Customer`) i pracownik obsługujący panel (`Staff`) to dwa osobne byty, bez wspólnej klasy
`User`. Mają inne cykle życia, inne wymagania bezpieczeństwa i nigdy nie dzielą konta.

| | Klient (`Customer`) | Pracownik (`Staff`) |
|---|---|---|
| Realm Keycloak | `shop` | `backoffice` |
| Klient OIDC | `store` (Authorization Code + PKCE) | `admin` (Authorization Code + PKCE) |
| Rejestracja | samodzielna, w sklepie | tylko zakładany przez administratora |
| Uwierzytelnianie | hasło, opcjonalnie logowanie społecznościowe | hasło + obowiązkowe 2FA (TOTP); wyjątek konta i globalne wyłączenie ustawia administrator w panelu |
| Sesja | długa (zapamiętaj mnie) | krótka, wygasa po bezczynności |
| Role | brak (klient ma dostęp tylko do swoich danych) | rola realmu `admin` (superadministrator); role biznesowe tworzy właściciel w panelu, a trzyma je Shop razem z przypisaniami i uprawnieniami (`docs/features/staff-rbac/spec.md`) |
| Usunięcie | samodzielnie w konsoli konta Keycloaka; dane osobowe zamówień anonimizowane po okresie przechowywania | dezaktywacja konta, historia działań zostaje |
| Context w API | Customer (profil, adresy) | Backoffice (role, przypisania i uprawnienia); tożsamość z tokena |

- API ma dwa firewalle. `/api/v1/...` przyjmuje tylko tokeny z realmu `shop`, `/api/v1/admin/...` tylko z realmu
  `backoffice` (sprawdzany wystawca tokena). Token klienta nie przejdzie przez firewall panelu, niezależnie od ról.
- Uprawnienia pracowników sprawdzają votery na podstawie uprawnień efektywnych pracownika: sumy uprawnień jego ról
  i uprawnień indywidualnych zapisanych w Shop. Uprawnień biznesowych nie ma w tokenie, a ich katalog jest w kodzie
  (`docs/features/staff-rbac/spec.md`).
- Zmiany wykonane w panelu zapisują identyfikator pracownika (z tokena), żeby było wiadomo, kto zmienił
  cenę, stan czy status zamówienia.
- Ta sama osoba jako klient i jako pracownik ma dwa osobne konta. To świadoma decyzja.
- Klienci w panelu (lista i karta klienta) to model odczytu Ordering nad zamówieniami
  (`ordering_customer`): klient to konto sklepu z co najmniej jednym zamówieniem, z kontaktem najnowszego zamówienia,
  liczbą i wartością zamówień oraz adresami dostawy ostatnich zamówień. Goście nie są klientami, a konta bez zamówień
  nie są widoczne (API nie pyta Keycloaka). Context Customer zostaje przy tożsamości z tokenu.

## Cache HTTP i unieważnianie

Dwie warstwy cache, każda z jasną rolą (decyzja `docs/adr/storefront-framework.md`, opis:
`docs/features/frontend-cache/spec.md`). Sklep nie ma własnego cache stron ani danych.

| Warstwa | Co trzyma | Unieważnianie |
|---|---|---|
| Varnish | HTML stron katalogu (`/`, `/p{id}-{slug}`, `/{ścieżka kategorii}`, `/szukaj/{fraza}`) oraz odpowiedzi publicznych endpointów `GET` katalogu i wyszukiwarki | purge po tagach (xkey) po zdarzeniu domenowym, gdy zmiana jest w indeksie; `/` i `/szukaj/{fraza}` wygasają po 30 s |
| Cloudflare | obrazy z imgproxy, statyczne zasoby | adresy obrazów są niezmienne, więc bez unieważniania |

- Każda odpowiedź katalogu dostaje tagi obiektów, które zawiera (`catalog` i np.
  `product-0192f0c4-7c1a-7c4e-9a6e-000000000001`), w nagłówku `xkey` ustawianym przez własny mały serwis tagów
  w API (bez FOSHttpCacheBundle). Varnish usuwa nagłówek przed wysłaniem odpowiedzi.
- Zmiana produktu, ceny, poziomu dostępności lub promocji publikuje zdarzenie domenowe (outbox). Konsument po zapisie
  zmiany do indeksu robi purge w Varnishu odpowiedzi API i HTML strony z tagiem produktu (od razu i po 30 s), a listingi
  jego kategorii w oknie 30 s. Reszta cache zostaje. Zmiany bez zdarzenia odświeża TTL (`s-maxage` odpowiedzi API,
  TTL strony), a `make seed` kończy się pełnym unieważnieniem (tag `catalog`).
- Varnish nigdy nie cache'uje: koszyka, checkoutu, konta klienta, panelu admina ani żadnego żądania
  z nagłówkiem `Authorization` lub ciasteczkiem sesji.
- Odpowiedzi publiczne mają jawne nagłówki `Cache-Control` ustawiane w API, a nie domyślne zachowanie Varnisha.
- Wyjątek: mapa strony. To pliki XML (gzip), które API generuje co godzinę do bucketu Garage `sitemaps`; Varnish
  serwuje je wprost z Garage (bez PHP i Next.js), trzyma godzinę z jednym tagiem `sitemap` zamiast tagów obiektów
  i unieważnia po każdym udanym generowaniu (`docs/features/seo/spec.md`).

## Kontrakt API między aplikacjami

- Źródłem prawdy jest specyfikacja OpenAPI generowana z kodu API (NelmioApiDocBundle).
- Specyfikacja jest eksportowana do dwóch plików w repo i commitowana, więc każda zmiana kontraktu jest widoczna
  w diffie PR: `apps/api/openapi.json` (sklep: endpointy publiczne i klienta) oraz `apps/api/openapi-admin.json`
  (panel: `/api/v1/admin`).
- Z tych plików generowane są typowane klienty TypeScript (`openapi-typescript`): dla `store` tylko z pierwszego,
  dla `admin` tylko z drugiego. Fronty nie piszą ręcznie typów odpowiedzi API.
- Zmiana w API, która łamie front, kończy się błędem `tsc` w CI, a nie błędem na produkcji.
- CI sprawdza, czy wyeksportowane pliki są aktualne względem kodu.

## Sklep: renderowanie i SEO (apps/store)

Sklep ma być w pełni przyjazny wyszukiwarkom. Next.js z App Router, domyślnie Server Components.

- **Strony produktów**: renderowane na serwerze przy żądaniu. Gotowy HTML trzyma Varnish (24 h),
  a po zmianie ceny lub stanu API purguje go po zdarzeniu domenowym.
  Wyszukiwarka zawsze dostaje pełną treść, a ruch nie obciąża API przy każdym wejściu.
- **Strony kategorii** (`/<ścieżka slugów>`, kolejne strony `/<ścieżka>/<n>`) i lista `/` (`/<n>`): renderowane na serwerze, odczyty przez Varnisha (bez data
  cache Next.js). HTML listy `/` jest w Varnishu 30 s pod kluczem ze znormalizowanego adresu i parametrów listingu, bez danych
  klienta; strona kategorii 24 h z unieważnieniem po zmianie produktu. Mega menu działów w nagłówku jest zbudowane z drzewa kategorii; HTML ma linki
  działów, a niższe poziomy wczytuje przeglądarka przy pierwszym otwarciu menu.
  Kolejność działów i podkategorii ustawia pracownik w panelu; poziom, którego nikt nie ułożył, jest alfabetyczny.
- **Wyszukiwarka i filtry**: renderowane na serwerze z takim samym cache HTML jak lista `/`, parametry w URL,
  kanoniczne adresy dla kombinacji filtrów, `noindex` dla kombinacji bez wartości SEO.
- **Koszyk, checkout, konto klienta**: renderowane po stronie klienta, `noindex`.
- **Metadane**: tytuł, opis, Open Graph (z obrazem z imgproxy), `canonical` generowane per strona
  (Metadata API w Next.js).
- **Dane strukturalne**: JSON-LD `Product` (cena, dostępność, zdjęcia), `BreadcrumbList` oraz `Organization` i `WebSite` na stronie głównej.
- **Mapa strony i robots**: `/sitemap.xml` to indeks map: mapa listingu (`/sitemaps/listing.xml`: `/` i każda kategoria
  `/<ścieżka>`) i po jednej pozycji na porcję produktów z API (`/sitemaps/products/<klucz>.xml`: `/p<id>-<slug>`
  z `lastmod` równym czasowi ostatniej zmiany produktu). Pliki generuje co godzinę API (porcje po 10 000 kolejnych `id`
  produktów) do bucketu Garage, a serwuje Varnish; żadne żądanie nie generuje mapy ani nie czyta bazy. `robots.txt` blokuje `/cart`, `/checkout`, `/konto`,
  `/auth/` i `/api/`, nie blokuje stron z `noindex, follow` (listing z filtrami, `/szukaj`), żeby robot widział ich
  dyrektywę, i wskazuje indeks map; jest taki sam w każdym środowisku.
- **Przyjazne adresy** (`docs/features/storefront-urls/spec.md`): produkt `/p{publicId}-{slug}` (publiczne ID jest
  niezmienne, slug liczony z bieżącej nazwy; zły albo brakujący slug daje 308), kategoria `/{ścieżka slugów}`
  (np. `/turystyka/biwak/namioty`, kolejne strony `/turystyka/biwak/namioty/2`), wyszukiwarka `/szukaj/{fraza}`.
  Filtry i sortowanie zostają w query. Zmiana sluga albo położenia kategorii: 308 ze starych adresów kategorii i jej
  podkategorii na bieżące, także po kolejnych zmianach.
- **Wydajność**: Core Web Vitals jako wymaganie (obrazy z imgproxy w WebP z `srcset`,
  `priority` dla głównego zdjęcia produktu, minimum JavaScriptu po stronie klienta). Pomiar przez Lighthouse w CI.

## Wygląd sklepu (apps/store)

- Wzorzec: kupiony szablon Framo, wariant Megastore 1 (`docs/adr/ui-reference-templates.md`). Bierzemy z niego tylko
  warstwę wizualną i odbudowujemy ją na shadcn/ui (Tailwind CSS 4, motyw na zmiennych CSS), bez plików szablonu
  w repo. Panel analogicznie: szablon Paces, skórka Minimal.
- Struktura dużego katalogu: mega menu dla wielu działów, filtry, breadcrumby.
- Własna marka (Worf), bez logotypów i nazw innych sklepów. Nazwę sklepu przed publicznym demo sprawdzamy w bazach
  znaków towarowych (UPRP, EUIPO).
- Tokeny (paleta i warstwa semantyczna) są w jednym miejscu, a kolory „na sztywno” blokuje ESLint.
- Część komponentów i układów pochodzi z github.com/vercel/shop (MIT, z informacją o licencji); dane wyłącznie z naszego
  API przez wygenerowanego klienta.
- Wygląd sklepu odtwarza wzorzec Framo, Megastore 1: `docs/features/store-design/spec.md`.

## Bounded contexty (api)

| Context | Odpowiedzialność |
|---|---|
| Catalog | Produkty, warianty, kategorie, atrybuty, zdjęcia |
| Pricing | Ceny katalogowe (netto, VAT, brutto), promocje, kody rabatowe, historia cen (Omnibus) |
| Cart | Pozycje koszyka, podgląd sum, koszyki gości i zalogowanych w PostgreSQL |
| Ordering | Checkout, cykl życia zamówienia (przejścia jako metody agregatu `Order`), historia zamówień, modele odczytu z zamówień (sprzedaż godzinowa, klienci w panelu) |
| Payment | Dostawcy płatności za jednym portem, status płatności, webhooki dostawców |
| Delivery | Metody dostawy kurierem (cena, próg darmowej dostawy, kolejność, szablon linku śledzenia) i wycena dostawy dla wartości towarów (`docs/features/delivery/spec.md`) |
| Inventory | Stany magazynowe, rezerwacja przy zamówieniu, zwolnienie przy anulowaniu |
| Configuration | Ustawienia biznesowe sklepu edytowane w panelu bez wdrożenia: dane sprzedawcy, fakturowanie i KSeF (`docs/features/invoicing/spec.md`, „Configuration”). Sekrety i konfiguracja infrastruktury zostają w zmiennych środowiska |
| Customer | Profil klienta, adresy; sama tożsamość jest w Keycloak (klient to tożsamość z tokenu, a klientów w panelu daje model odczytu Ordering) |
| Review | Opinie i oceny produktów z moderacją (`docs/features/reviews/spec.md`) |
| Content | Treści sklepu edytowane w panelu: banery, sekcje i wyróżnione kategorie strony głównej, strony informacyjne (`docs/features/content/spec.md`) |
| Invoicing | Faktury do zamówień, korekty i wysyłka do KSeF (`docs/features/invoicing/spec.md`) |
| Backoffice | Zaplecze panelu: role i uprawnienia pracowników, konta pracowników, dziennik zmian, eksport i import CSV, powiadomienia i profil pracownika, pulpit |

Poza contextami są dwa płaskie moduły techniczne: `DemoData` (generator danych w skali) i `PaymentSimulator` (symulator
dostawcy płatności, wołany przez adaptery dostawców w Payment).

Contexty nie importują nawzajem swojego kodu domenowego. Komunikują się przez zdarzenia domenowe
(asynchronicznie, RabbitMQ) albo przez jawne porty w warstwie aplikacji. To samo słowo może znaczyć
co innego w różnych contextach (cena w Pricing to nie kwota do obciążenia w Payment), dlatego każdy
context ma własne value objecty.

## Reguły domenowe, które obowiązują od początku

- **Ceny brutto i VAT**: klient widzi ceny brutto. Cena przechowuje netto, stawkę VAT i brutto,
  liczone w groszach z jawną regułą zaokrąglania. Produkt w Catalog ma klasę podatkową (`taxClass`:
  jednorodna grupa towarów nazwana po towarze, np. standardowa, książka drukowana, żel energetyczny), a nie
  stawkę. Pricing wyznacza stawkę (23%, 8%, 5%, 0%) z klasy podatkowej i okresu obowiązywania stawki;
  stawki dla PL są w kodzie Pricing.
- **Omnibus**: każda zmiana ceny jest zapisywana w historii. Przy promocji sklep pokazuje najniższą cenę
  z 30 dni przed jej rozpoczęciem.
- **Stany magazynowe**: sprzedaż ponad stan jest niemożliwa, także przy równoległych zakupach.
- **Zamówienie**: po złożeniu ceny, rabaty i adres są zamrożone w zamówieniu (kopia, nie referencja),
  więc późniejsza zmiana ceny produktu nie zmienia historycznego zamówienia.

## Wymagania niefunkcjonalne

Wymagania obowiązują cały projekt. Wdrażamy je razem z funkcjami, których dotyczą, a nie w szkielecie.

**Etap demo**
- Obecnie rozwijamy demo. Przestój podczas prac i wdrożeń, zmiana niezgodna z poprzednią wersją (schemat, format
  wiadomości, kontrakt) i odtworzenie danych demo (reset i seed albo generator) są dopuszczalne.
- Nie projektujemy bezprzerwowych wdrożeń, migracji zachowujących dane ani zgodności ze starszą wersją wyłącznie dla
  ciągłości działania. Wybieramy proste wdrożenie i odtworzenie danych, jeśli spełniają wymagania zadania.
- Zmiana struktury danych (schemat, model, podział danych) ma migrację wyłącznie schematu. Istniejących danych nie
  przenosimy, nie synchronizujemy ani nie naprawiamy osobnym mechanizmem (kopią, krokiem wyrównania, zgodnością ze
  starym kształtem): po wdrożeniu dane demo odtwarza generator albo seed, które od razu zapisują je w nowym kształcie.
  Opis PR podaje, co do odtworzenia nie działa.
- Poprawność zwykłego działania sklepu jest wymagana w pełni: zamówienia, płatności, stany magazynowe, bezpieczeństwo
  i formularze, także przy równoległych żądaniach.
- Zasada nie jest zgodą na operację: kasowanie albo zastępowanie danych na serwerze i wdrożenie wymagają zgody
  właściciela (`CLAUDE.md`, „Serwer, GitHub i bezpieczeństwo agentów”). Istniejącego kodu nie przebudowujemy tylko
  dlatego, że zasada pozwala go uprościć.
- Zasadę zmienia decyzja właściciela, np. przed przyjęciem prawdziwych klientów.

**Skala docelowa**
- Katalog do 10 milionów produktów.
- Do 60 tysięcy jednocześnie aktywnych użytkowników.
- To cele, do których architektura ma być przygotowana, a nie deklaracja obecnej wydajności. Takiego obciążenia
  nie uruchamiamy lokalnie ani w środowisku demo.
- Testy obciążeniowe (k6, skrypty w `load/`) mierzą krytyczne ścieżki: katalog, stronę produktu, wyszukiwarkę, koszyk
  i checkout gościa, przez sklep, na klastrze k3d z obrazami produkcyjnymi (`make -C infra/k8s load`). Wynik opisuje
  tę maszynę i dane, na których go wykonano, nie skalę docelową. Raport pomiaru jest w `docs/reports/`. `make load-smoke` uruchamia skrypty z jednym użytkownikiem w CI, żeby nie przestały działać.
- Pomiar na danych w skali (`LOAD_DATA=medium|server|full`, generator `docs/features/demo-data/spec.md`): wykonany
  został tylko `medium` (1 mln produktów, 1 mln zamówień; 2026-11-19, rewizja `aceeab48`) i opisuje wyłącznie `medium`.
  Rozmiary i czasy `server` i `full` (10 mln produktów, 10 i 50 mln zamówień) to ekstrapolacja z `medium`,
  niezweryfikowana pomiarem.
- Dane w skali trafiają też na serwer demo (worf.pl): ręcznie, celem `make -C infra/k8s generate` (konta w Keycloaku osobnym `accounts`), najpierw `medium`,
  po analizie jego wyników i osobnej zgodzie `server`, przy zamkniętym sklepie do udanego sprawdzenia danych
  (`docs/features/demo-scale/spec.md`). Wynik opisuje ten serwer i ten profil. Pomiar `full` na k3d jest odłożony,
  więc pełna skala (10 mln produktów, 50 mln zamówień) nie jest zweryfikowana.

**Spójność i współbieżność**
- Optimistic locking (wersja) dla edycji z widoku: zmiana agregatu edytowanego równolegle (zamówienie, cena, korekta
  stanu magazynowego) wskazuje wersję, na której się opiera, a nieaktualna wersja kończy się konfliktem.
- Krótka blokada wiersza (`SELECT … FOR UPDATE`) dla atomowych operacji na stanie magazynowym (przyjęcie, rezerwacja,
  zwolnienie, zatwierdzenie): szereguje je baza, bez sprawdzania wersji z widoku i bez ponawiania. Wiersze kilku
  produktów są blokowane w kolejności identyfikatorów, więc nie ma zakleszczeń; każda zmiana i tak podnosi wersję.
- Zmiany koszyka szereguje krótka blokada wiersza koszyka, bez wersji z widoku: równoległe dodania z dwóch kart są
  wszystkie zapisane, a zmiana ilości z nieaktualnej karty nadpisuje nowszą (ostatni zapis wygrywa).
- `Idempotency-Key` na operacjach, które nie mogą się wykonać dwa razy: złożenie zamówienia, rozpoczęcie płatności,
  przyjęcie magazynowe. Podwójne kliknięcie „Zapłać” nie tworzy dwóch zamówień, a ponowione przyjęcie nie zwiększa
  stanu drugi raz.
- Odbiorcy zdarzeń są idempotentni (outbox daje dostarczenie „co najmniej raz”).
- Webhooki płatności: weryfikacja podpisu, deduplikacja po identyfikatorze zdarzenia.

**Obserwowalność**
- Logi strukturalne (JSON) z Monologa.
- Correlation ID nadawany na wejściu (HTTP) i przekazywany przez RabbitMQ do konsumentów,
  więc jedno żądanie da się prześledzić przez wszystkie procesy, które uruchomiło.
- Health checki dla API i wszystkich usług w docker-compose.
- Profilowanie PHP lokalnie przez SPX (php-spx): rozszerzenie tylko w obrazie deweloperskim API,
  włączane na żądanie, z podglądem flame graph w przeglądarce.
- Sentry SaaS (darmowy plan, region UE) w środowisku wdrożeniowym: błędy API, workera, serwera sklepu i przeglądarek sklepu
  i panelu (jedno zdarzenie na błąd, bez błędów 4xx) z wersją (rewizja obrazu), środowiskiem i correlation ID oraz trace'y
  (Sentry Performance: żądania API ze spanami bazy, klienta HTTP i Redisa, renderowanie sklepu, nawigacja panelu, połączone
  nagłówkami między procesami; próbkowanie 0,1). Zdarzenia są filtrowane po stronie SDK: bez danych osobowych klientów,
  tokenów, ciasteczek, treści żądań, query stringów i parametrów SQL. SDK działa tylko przy DSN z konfiguracji wdrożenia, więc
  lokalny stos i testy nie wysyłają niczego. Mapy źródeł sklepu i panelu są wysyłane przy budowaniu obrazów produkcyjnych
  (`docs/features/sentry/spec.md`, `docs/adr/observability.md`). Logi i metryki klastra są w Grafana Cloud (niżej,
  środowisko wdrożeniowe).

**Bezpieczeństwo**
- Rate limiting (Symfony RateLimiter, Redis) na składaniu zamówień, rozpoczęciu płatności i webhookach dostawców;
  rozpoczęcie logowania w sklepie (`/auth/login`) ma licznik w Redisie sklepu (30 na 10 min na adres). Za Cloudflare
  adres klienta pochodzi z nagłówka `CF-Connecting-IP`, którego nie da się podrobić, bo origin przyjmuje ruch tylko
  z adresów Cloudflare (`docs/features/hardening/spec.md`).
- Nagłówki bezpieczeństwa: sklep, panel i API wysyłają `X-Content-Type-Options: nosniff` (sklep i panel także
  `Referrer-Policy`, `X-Frame-Options`, `Permissions-Policy` i CSP; CSP panelu ogranicza skrypty do własnego origin),
  HSTS dodaje ingress przy TLS (`docs/features/hardening/spec.md`).
- Walidacja wejścia na granicy API (DTO + Symfony Validator). Domena dodatkowo pilnuje swoich niezmienników.
- CORS tylko dla domeny panelu (`admin`). Sklep woła API wyłącznie z serwera, więc nie potrzebuje CORS.
- Uprawnienia w panelu sprawdzane w API (votery), nie tylko ukrywane w UI.
- Upload plików: walidacja typu po zawartości (nie po rozszerzeniu), limit rozmiaru i wymiarów,
  bucket z oryginałami niedostępny publicznie.

## Testy

- **Jednostkowe** (domena i aplikacja): adaptery in-memory, bez Postgresa, Elasticsearch i RabbitMQ.
  Trwają sekundy, więc uruchamia się je przy każdej zmianie.
- **Integracyjne**: repozytoria Doctrine, indeksowanie w ES, Messenger na RabbitMQ, zapis w Garage,
  na prawdziwych usługach.
- **Funkcjonalne API**: każdy endpoint, w tym przypadki bez autoryzacji i z błędnymi danymi.
- **Frontend**: testy komponentów (Vitest) dla logiki w store i admin.
- **E2E** (Playwright) dla krytycznych ścieżek:
  1. wyszukanie produktu → strona produktu → koszyk → checkout gościa → płatność → potwierdzenie,
  2. logowanie klienta przez Keycloak → historia zamówień,
  3. obsługa w panelu: zmiana ceny → nowa cena widoczna w sklepie.

## Dane demo

Komenda ładująca realistyczny katalog sportowo-outdoorowy: około 200 produktów (marka × model) w drzewie kategorii,
z około tysiącem wariantów (kolor, rozmiar, smak, oprawa; ceny i stany per wariant), zdjęciami (prawdziwe zdjęcia
„w terenie” w spójnej tonacji, wgrywane do Garage), cenami w różnych stawkach VAT,
stanami magazynowymi, kilkoma aktywnymi promocjami i kodami rabatowymi (`WITAJ10`, `MINUS50` i wygasły `LATO15`).
Każdy produkt seeda ma markę (tę z nazwy), opis i co najmniej 3 parametry po polsku, napisane per typ i model, a każdy
wariant kod produktu (SKU) i EAN z puli GS1 o prefiksie „2” (numery obiegu ograniczonego, więc bez `gtin` w odpowiedzi
sklepu).
Do tego konta testowe w Keycloak: klient w realmie `shop`, pracownicy z każdą rolą w realmie `backoffice`. Po `make up` i `make seed`
sklep ma wyglądać jak prawdziwy.

Dane w skali docelowej daje generator (`make seed-scale [PROFILE=…]`, skrypt `apps/api/bin/generate-demo`, moduł
`DemoData`; specyfikacja `docs/features/demo-data/spec.md`). Na seedzie dokłada długi ogon katalogu ze słowników po
polsku (produkty, warianty, zdjęcia z puli, ceny z historią, zakończone promocje i historyczne kody rabatowe),
oraz zamówienia z 3 lat przed chwilą odniesienia (rosnący ruch,
sezonowość działów, klienci i goście, statusy według wieku z historią działań, płatności, zwroty i anulowania, użycia
kodów), a po nich stany, rezerwacje i ruchy stanów z ostatnich 90 dni. Ładuje hurtowo (`COPY`), bez API, agregatów
i zdarzeń; te same ziarno, profil i chwila odniesienia dają te same dane (poza losowymi tokenami gości i kluczami
idempotencji), a `demo-data:verify` sprawdza spójność na końcu. Profile (`apps/api/fixtures/demo-data/profiles.yaml`):

| Profil | Pracownicy | Klienci | Produkty (ogon) | Zamówienia | Gdzie |
|---|---|---|---|---|---|
| `small` | 20 | 1 000 | 2 000 | 5 000 | testy API, lokalnie |
| `medium` | 50 | 100 000 | 1 000 000 | 1 000 000 | k3d, lokalnie, serwer demo |
| `server` | 500 | 1 000 000 | 10 000 000 | 10 000 000 | serwer demo, k3d |
| `full` | 500 | 1 000 000 | 10 000 000 | 50 000 000 | k3d |

Każdy profil, także `small`, bierze zdjęcia z prywatnej puli w R2 (dane dostępu w pliku użytkownika poza repo); testy i CI używają zdjęć lokalnych. `make seed`
po generatorze przywraca dane E2E (konta generatora w Keycloak zostają).
Wyłączone konta klientów i pracowników w Keycloak tworzy osobne polecenie (`make seed-accounts`, na serwerze `make -C infra/k8s accounts`); generator ich nie dotyka.

Na serwerze demo generator uruchamia wyłącznie `make -C infra/k8s generate` po zgodzie użytkownika (zawieszony CronJob
`demo-data`; sklep zamyka i otwiera osobno `make -C infra/k8s close` i `open`; runbook `infra/k8s/README.md`, sekcja 11). Dane w skali na serwerze nie są resetowane co noc: zastępuje je tylko
świadome ponowne generowanie albo powrót do seeda.

## Zakres MVP

1. Szkielet (walking skeleton): wszystkie usługi startują jedną komendą, logowanie przez Keycloak
   w sklepie i panelu, lista produktów ze zdjęciami przechodzi drogę Postgres → API → Elasticsearch → sklep
   (obrazy przez imgproxy), wygenerowany klient TS używany w obu frontach, pierwsza wersja danych demo.
2. Pełne CI: cały stos w GitHub Actions, testy integracyjne i E2E.
3. Projekt wizualny sklepu (kierunek w sekcji „Wygląd sklepu”): makiety strony głównej, listingu i karty produktu
   ze zdjęciami, potem docelowe tokeny i komponenty.
4. Zarządzanie katalogiem w panelu (z uploadem zdjęć), wyszukiwarka i strona produktu w sklepie (SSR, SEO),
   Varnish przed endpointami katalogu z unieważnianiem po tagach.
5. Ceny: netto/VAT/brutto, historia cen.
6. Koszyk i checkout (gość i zalogowany klient).
7. Zamówienia ze statusami: nowe → opłacone → wysłane → dostarczone, plus anulowanie i zwrot.
   E-mail z potwierdzeniem (Mailpit).
8. Płatności: dwóch udawanych dostawców za jednym interfejsem, webhooki z podpisem.
9. Rezerwacja stanów bez sprzedaży ponad stan przy równoległych zakupach.
10. Promocje i kody rabatowe, z ceną Omnibus.

## Zakres po MVP

Cel: kompletne procesy klienta i obsługi sklepu, które odwiedzający demo może przejść albo zobaczyć. Funkcja ma
wartość, gdy domyka istniejący proces, jest widoczna na demo albo pokazuje skalę i jakość wykonania. Najpierw
wykorzystujemy i domykamy to, co istnieje, zamiast budować kolejne mechanizmy. Epiki i ich kolejność są na tablicy
„Backlog sklepu”; tu jest tylko zakres, a uzasadnienie w `docs/reports/functional-completeness-audit-2026-12-05.md`.

1. Procesy zamówienia: anulowanie nieopłaconego zamówienia przez pracownika, przyjęcie zwracanego towaru na stan
   według faktycznie przyjętych sztuk (zwrot pieniędzy nie przywraca towaru na stan), płatności do zwrotu w panelu.
2. Wyszukiwarka i katalog: fasety marki i parametrów, wyszukiwanie fraz wielowyrazowych, import i eksport CSV.
3. Minimum publicznego serwisu: strona „O demo”, polityka prywatności, informacja, żeby nie podawać prawdziwych danych,
   i anonimizacja danych osobowych zamówień rzeczywistych odwiedzających po 30 dniach (wygenerowane dane demo zostają).
4. Konto klienta i obsługa: trwały link do statusu zamówienia gościa, włączenie istniejących kont klientów (edycja
   i usunięcie konta w natywnej konsoli Keycloaka), notatki i eksport zamówień w panelu.
5. Wiele magazynów: stany w więcej niż jednym magazynie; rezerwacja zostaje per wariant, a magazyn wybiera wysyłka (`docs/features/warehouses/spec.md`).
6. Odporność publicznego serwera: limity nadużyć, przetwarzanie w tle, osłony operacji, izolacja
   sekretów i sieci.
7. Faktury i korekty jako dokumenty demonstracyjne fikcyjnego sprzedawcy, jednoznacznie oznaczone jako demo i bez
   skutków prawnych, z lokalną atrapą KSeF zamiast komunikacji z Ministerstwem Finansów
   (`docs/features/invoicing/spec.md`, D0). Przed prawdziwą sprzedażą potrzebne są: prawdziwy KSeF (obowiązkowy od
   1.01.2027), retencja dokumentów do przedawnienia, decyzja o kasie fiskalnej albo zwolnieniu, tabela stawek
   sprawdzona przez księgową i reguły faktur zaliczkowych.

8. Zakres końcowy (decyzja właściciela z 2026-12-10, uzasadnienie i roadmapa w
   `docs/reports/functional-audit-recruitment-2026-12-10.md`):
   - docelowy wygląd sklepu i panelu;
   - zgłaszanie zwrotów i reklamacji przez klienta i gościa z obsługą w panelu;
   - strony informacyjne i stopka (regulamin demo bez skutków prawnych);
   - zapisane adresy i punkty odbioru z danych demo, bez integracji i mapy;
   - opinie z moderacją;
   - raport sprzedaży;
   - fasety marki i atrybutów, podpowiedzi, literówki, trafność i produkty podobne;
   - treści strony głównej i stron informacyjnych w panelu, bez CMS-a i page buildera;
   - ulubione;
   - promocje kwotowe i na kategorie, automatyczne promocje koszyka z zasadami łączenia;
   - przesunięcia międzymagazynowe (`docs/features/stock-transfers/spec.md`).

   Po jego realizacji zakres funkcjonalny jest zamrożony: dalej tylko poprawki, UX, wydajność i operacje. Poza nim
   zostają newsletter i powiadomienia o dostępności.

Wymagania wydajności i dużych wolumenów z sekcji „Wymagania niefunkcjonalne” pozostają celem; prace nad nimi są
w backlogu.

## Środowisko wdrożeniowe

Pierwsze wdrożenie poza komputerem dewelopera: jeden serwer, jeden klaster, jeden pipeline. Działa jako publiczne
demo (sklep z paskiem o symulowanych płatnościach, `noindex`, panel dla osób, którym właściciel założył konto
w realmie `backoffice`, rejestracja klientów wyłączona, potwierdzenia zamówień trafiają do Mailpit w klastrze,
a e-maile Keycloaka, w tym weryfikacja adresu klienta, wychodzą przez Brevo). Cloudflare Access przed panelem jest
opcjonalną warstwą, domyślnie wyłączoną polityką Bypass; uwierzytelnianie i autoryzacja panelu od niej nie zależą. Te ustawienia są
wartościami konfiguracji (`infra/k8s/environments/prod/values.yaml`); włączenie kont klientów to zmiana wartości po
spełnieniu warunków z CUSTOMER-ACCOUNT (#776).
Specyfikacja: `docs/features/deploy/spec.md`, uruchomienie krok po kroku: `infra/k8s/README.md`.

- **Serwer**: jeden VPS (8 vCore, 24 GB RAM, BelgiumVM) z Ubuntu 26.04 LTS, przygotowany po SSH przez `make -C infra/k8s bootstrap`.
- **Kubernetes**: k3s na jednym węźle (Traefik z k3s jako ingress, `local-path` jako storage). Własny chart
  `infra/k8s/charts/shop` na tych samych obrazach usług co `infra/docker-compose.yml`; gotowe charty tylko dla
  platformy (Argo CD, Sealed Secrets, `k8s-monitoring` z Grafana Alloy, `prometheus-operator-crds`).
- **GitOps**: Argo CD (app-of-apps w `infra/k8s/argocd/`) śledzi gałąź `deploy-images`. Zmiana w repo → Argo
  synchronizuje klaster, bez ręcznego `kubectl apply`.
- **CI**: GitHub Actions na żądanie użytkownika albo trybu nocnego (`workflow_dispatch` na `main`, nie po każdym pushu) buduje cztery
  obrazy produkcyjne (api, store, admin, elasticsearch) z bieżącego commita `main`, wypycha je do GitHub Container Registry, uruchamia smoke test na k3d na tych obrazach i dopiero
  po zielonym jednym atomowym pushem przesuwa `deploy` (fast-forward na commit z `main`) i dodaje do `deploy-images`
  snapshot: ten commit plus plik z tagiem i digestami obrazów. Obrazy są wdrażane po digeście.
- **Sekrety**: nigdy w repo w postaci jawnej; Sealed Secrets (certyfikat kontrolera w repo, klucz prywatny w kopii
  u właściciela).
- **Migracje i indeks**: osobny Job przed wdrożeniem nowej wersji, nigdy przy starcie kontenera aplikacji; dane demo
  wczytuje idempotentny Job.
- **Brzeg sieci**: Cloudflare (proxy, „Full (strict)” z certyfikatem Origin CA, cache obrazów z imgproxy, Access przed
  panelem, opcjonalny i domyślnie wyłączony); serwer przyjmuje HTTP(S) tylko od Cloudflare.
- **Kopie zapasowe**: brak; dane demo nie mają wartości biznesowej, a po utracie serwera albo dysku odtwarza je generator.
- **Logi i metryki**: Grafana Cloud (darmowy plan, stos w regionie UE, logi 14 dni), bez własnego Prometheusa i Lokiego.
  Grafana Alloy (chart `k8s-monitoring`, aplikacja Argo CD `monitoring` po `shop`) wysyła logi podów wszystkich przestrzeni,
  zdarzenia klastra i metryki z listy dozwolonych. Logi są maskowane w Alloy przed wysłaniem (hasła, tokeny, nagłówki
  `Authorization` i ciasteczka, adresy e-mail i IP, parametry zapytań Doctrine; linie `DETAIL` i `STATEMENT` Postgresa
  odrzucone), a Mailpit nie jest zbierany. Alloy czyta z klastra tylko sekret z tokenami Grafana Cloud.
- **Alerty**: reguły `PrometheusRule` w chartcie (`templates/00-alerts.yaml`, tylko `prod`), które Alloy synchronizuje do
  Grafana Cloud jako reguły zarządzane przez Grafanę (powiadomienia e-mailem): nieudane wygaszanie zamówień po terminie
  i zamykanie porzuconych płatności (CronJob `order-expiry`), nieudane pozostałe CronJoby, migracje i Job wydania, odsetek
  błędów API, zbyt długa transakcja i brak eksportera PostgreSQL, pamięć Redisa, zajęty dysk węzła, brak sygnału
  z klastra i niegotowy workload sklepu.
- **Poczta**: Brevo SMTP dla Keycloaka i (za przełącznikiem) potwierdzeń zamówień; SPF, DKIM, DMARC w Cloudflare.
- **Świadomie bez Ranchera**: przy jednym klastrze to narzut bez korzyści.

## Poza zakresem

- Rzeczywista sprzedaż i wszystko, czego wymaga tylko ona: prawdziwy operator płatności i zwroty przez jego API,
  integracje przewoźników (Paczkomaty z mapą, etykiety, statusy przesyłek), komunikacja z prawdziwym KSeF i ewidencja
  sprzedaży, prawdziwa poczta
  zamówień, prawnie wiążący regulamin sprzedaży i pouczenia konsumenckie, pełna zgodność prawna sprzedawcy, dane GPSR.
- Publiczne konta demo w panelu: wymagałyby resetu albo izolacji danych; panel pokazujemy osobom zaproszonym.
- Wiele walut, wiele języków, funkcje marketplace.

## Decyzje architektoniczne (docs/adr/)

Każda obowiązująca decyzja ma plik w `docs/adr/` z uzasadnieniem. Pliki opisują stan obecny:
zmiana decyzji to edycja, porzucenie to usunięcie. Do opisania:


- Dlaczego DDD + hexagonal w tym systemie (i gdzie to przesada).
- REST zamiast GraphQL/gRPC dla tych klientów.
- OpenAPI jako kontrakt i generowany klient TS zamiast ręcznie pisanych typów.
- Keycloak zamiast własnego serwera OAuth.
- Klienci i pracownicy jako osobne byty w osobnych realmach Keycloak, z osobnymi firewallami w API.
- Domena bez mapowania Doctrine: osobny model persystencji (rekordy z atrybutami w Infrastructure) i jawne
  mapowanie agregat ↔ rekord w repozytoriach. To założenie początkowe, nie ostateczna decyzja: po walking
  skeleton ocenimy, czy osobny model persystencji daje korzyści warte kosztu utrzymania. Jeśli okaże się zbędny,
  rozważymy bezpośrednie mapowanie agregatów przez Doctrine w XML. Wyjątek: Inventory zapisuje przez DBAL,
  a jego rekordy służą tylko za definicję schematu (uzasadnienie w `apps/api/CLAUDE.md`).
- Osobne value objecty w każdym contexcie zamiast wspólnej klasy bazowej.
- Transactional outbox dla zdarzeń domenowych.
- Elasticsearch wyłącznie jako model odczytu, z polską analizą tekstu przez wtyczkę `analysis-stempel` (własny obraz
  zamiast gotowego z rejestru).
- Model mieszany: optimistic locking i klucze idempotencji dla edycji z widoku i operacji powtarzanych przez klienta,
  krótka blokada wiersza (`SELECT … FOR UPDATE`) z decyzją w agregacie dla atomowych operacji na stanie magazynowym,
  żeby sprzedaż ponad stan była niemożliwa także przy równoległych rezerwacjach.
- Garage jako magazyn S3 i imgproxy (przetwarzanie obrazów na żądanie, format w podpisanym adresie) zamiast
  generowania miniatur przy uploadzie.
- Drzewo kategorii jako lista sąsiedztwa (`parent_id`, źródło prawdy) ze zmaterializowaną ścieżką do zapytań
  o poddrzewo, bez nested set i Gedmo Tree. Kategoria ma slug unikalny wśród rodzeństwa (nie globalnie); adres
  kategorii to ścieżka slugów od korzenia, liczona przy odczycie drzewa, bez kolumny w bazie.
- Klasa podatkowa produktu (`taxClass`) w Catalog zamiast stawki VAT; stawkę dla PL wyznacza Pricing, tabela w kodzie.
- SPX zamiast Blackfire do profilowania (darmowe, wystarczające przy tej skali).

## Praca z agentami AI

- Funkcja większa niż drobna poprawka ma specyfikację ze sprawdzalnymi wymaganiami, a każda zmiana przechodzi
  implementację, niezależny przegląd i CI. Specyfikacja zostaje w `docs/features/` i opisuje aktualne działanie
  funkcji, plan jest usuwany po jej ukończeniu.
- Dokumentacja zawsze opisuje stan obecny, bez dziennika zmian. To, co usuwamy z projektu,
  usuwamy też z dokumentacji.
- Granic architektury pilnują narzędzia (Deptrac, PHPStan, ESLint, tsc) w `make check` i w CI, a nie zaufanie
  do modelu.
- Pracę prowadzi główna sesja Claude Code ze skillami projektu, a niezależną weryfikację robią natywny przegląd
  kodu i agent `verifier` (`docs/adr/agentic-software-house.md`). Zasady pracy są w `CLAUDE.md`.
- Agenci pracują lokalnie, na pełnym stosie w Dockerze.
- Zasady wspólne są w głównym `CLAUDE.md`, zasady konkretnej aplikacji w jej własnym `CLAUDE.md`,
  żeby agent pracujący nad frontem nie dostawał w kontekście zasad Doctrine i odwrotnie.
- Koszt pracy z AI (czas, zużycie modelu) jest widoczny w lokalnej telemetrii Claude Code i analizowany na żądanie.
