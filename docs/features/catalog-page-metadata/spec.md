# Metadane strony katalogu

Status: zaakceptowana do realizacji (task `CATALOG-PAGE-METADATA`). Ryzyko: FAST.

## Problem

Strony katalogu sklepu (`apps/store/app/page.tsx` i `apps/store/app/[...path]/page.tsx`) bez własnych metadanych
miałyby te same dane z layoutu: tytuł „Worf” i opis „Sklep internetowy Worf”. Wyszukiwarka nie odróżniałaby kategorii
po tytule, ten sam listing byłby dostępny pod wieloma adresami (`/…/1`, dodatkowe parametry), a strona
„Nieprawidłowy filtr” mogłaby trafić do indeksu.

## Zachowanie

Tylko sklep (`apps/store`). Bez zmian w API, kliencie TS i panelu.

- Adresy (`docs/features/storefront-urls/spec.md`): `/` (wszystkie produkty), `/<ścieżka slugów>` (kategoria, np.
  `/bieganie/buty`), ich kolejne strony `/<n>` i `/<ścieżka>/<n>` oraz `/szukaj/<fraza>` (wyniki wyszukiwania, osobna
  sekcja niżej). Stary adres kategorii przekierowuje trwale (308) na bieżący, z numerem strony i parametrami.
- Tytuł strony (`<title>`):
  - `/`: `Wszystkie produkty | Worf`;
  - `/<ścieżka>`: `<nazwa kategorii> | Worf` (nazwa z drzewa kategorii);
  - strona listy większa niż 1: przed ` | Worf` dochodzi ` – strona <n>`, np. `Buty – strona 2 | Worf`.
- Opis (`description`): `/` `Wszystkie produkty w sklepie Worf.`, kategoria `Produkty z kategorii <nazwa kategorii> w
  sklepie Worf.`
- Adres kanoniczny (`<link rel="canonical">`), bezwzględny, na bazie `STORE_URL` (zmienna już ustawiona dla sklepu
  w compose): adres samej strony bez parametrów zapytania, czyli `<STORE_URL>/<ścieżka>/<n>` (`<STORE_URL>/<n>` dla
  `/`), a dla pierwszej strony bez numeru. Dodatkowe parametry nie tworzą nowych adresów.
- `robots: noindex`, gdy strona pokazuje „Nieprawidłowy filtr” (nieznana wartość `sort` albo `dostepne`, wartość
  odrzucona przez API). Strona za ostatnią i zła postać numeru strony to 404, nie strona z `noindex`. Pozostałe
  strony bez dyrektywy `robots`.
- Filtry i sortowanie: którykolwiek niepusty parametr `sort`, `cena-od`, `cena-do`, `dostepne` albo `o` (wartość osi,
  powtarzany) daje `robots: noindex, follow` i adres kanoniczny listingu bez nich i bez numeru strony (`<STORE_URL>/` albo
  `<STORE_URL>/<ścieżka>`), także na stronie dalszej niż pierwsza i przy pustym wyniku. Sam numer strony nie zmienia
  indeksowania. Pusty parametr (formularz bez JavaScriptu wysyła każde pole) liczy się jak brak.
- `/szukaj/<fraza>`: zawsze `robots: noindex, follow` i bez adresu kanonicznego (także przy zbyt krótkiej frazie i po
  nieprawidłowym filtrze, który ma sam `noindex`). Tytuł `Wyniki dla „<fraza>” | Worf` (z ` – strona <n>` po stronie 1;
  fraza przycięta i do 100 znaków), bez frazy albo przy frazie krótszej niż 2 znaki `Wyszukiwanie | Worf`, przy
  nieprawidłowym filtrze `Nieprawidłowy filtr | Worf`. Opis `Wyniki wyszukiwania w sklepie Worf.`
- Nieznana ścieżka kategorii (bez wpisu w historii adresów), nieznany produkt, strona za ostatnią i każdy inny nieznany
  adres: strona 404 sklepu
  (`app/not-found.tsx`: „Nie znaleźliśmy tej strony.” i link „Wróć do sklepu” do `/`, w layoucie z nagłówkiem
  i stopką), z kodem 404 i `noindex` (dodaje go Next.js).
- JSON-LD `BreadcrumbList` na `/<ścieżka>`: „Wszystkie produkty” i kategorie ścieżki z bezwzględnymi adresami
  `/<ścieżka>` (jak na stronie produktu).
- Metadane nie dokładają żądań do API: jedno wejście na stronę wykonuje po jednym żądaniu na endpoint (drzewo
  kategorii, lista produktów, oferty).

## Kryteria akceptacji

1. `/` ma tytuł `Wszystkie produkty | Worf` i kanoniczny `<STORE_URL>/`.
2. `/bieganie/buty/2?utm_source=x` ma tytuł `Buty biegowe – strona 2 | Worf` i kanoniczny
   `<STORE_URL>/bieganie/buty/2`.
3. `/bieganie/buty/1` przekierowuje 308 na `/bieganie/buty`, który ma kanoniczny `<STORE_URL>/bieganie/buty`.
4. Nieprawidłowy filtr ma `noindex`, a strona za ostatnią daje 404.
5. Wejście na stronę katalogu wykonuje po jednym żądaniu `GET /api/v1/categories` i `GET /api/v1/products`.
6. `/<ścieżka>` ma JSON-LD `BreadcrumbList`.
7. Przechodzą `make -C apps/store check` i `make -C apps/store test`.
8. `/bieganie/2?sort=cena-rosnaco` i `/?o=Kolor%3Aczarne` mają `noindex, follow` i kanoniczny `<STORE_URL>/bieganie`
   i `<STORE_URL>/`; `/bieganie/2` nie ma `robots`.
9. `/szukaj/kurtki` ma `noindex, follow` i nie ma adresu kanonicznego.

## Zakres i ograniczenia

- Bez Open Graph strony katalogu, sitemap i `robots.txt` (osobne zadania SEO).
- Bez nowych zależności i nowych zmiennych środowiskowych.
