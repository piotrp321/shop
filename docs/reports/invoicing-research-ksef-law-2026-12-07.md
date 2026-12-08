# Fakturowanie w Polsce dla sklepu internetowego: KSeF 2.0, prawo, biblioteki (stan na 7.12.2026)

Raport badawczy na potrzeby specyfikacji modułu Invoicing (Symfony 8, PHP 8.5). To nie jest porada podatkowa: tezy
oznaczone HIPOTEZA i decyzje o zwolnieniu z kasy oraz o metodzie liczenia VAT warto potwierdzić z księgową albo
doradcą podatkowym.

Oznaczenia:

- **OBSERWACJA**: wprost z cytowanego źródła (oficjalnego, chyba że zaznaczono inaczej).
- **HIPOTEZA**: wniosek, interpretacja albo informacja ze źródła wtórnego, której nie potwierdziłem w źródle oficjalnym.
- **[może być nieaktualne]**: stan prawny albo techniczny w ruchu (projekt ustawy, zapowiedź, wersja API).

Uwaga o tekstach ustaw: nie udało się wyciągnąć tekstu z PDF tekstu jednolitego ustawy o VAT (Dz.U. 2026 poz. 1263,
stan na 26.08.2026). Brzmienie art. 106b/106e/106i/106j/112 przytaczam za tekstem jednolitym Dz.U. 2025 poz. 775
w serwisie infor.pl (z naniesionymi zmianami KSeF). Przed zapisaniem w specyfikacji cytatów warto je porównać z
[Dz.U. 2026 poz. 1263](https://eli.gov.pl/eli/DU/2026/1263/ogl).

---

## 1. KSeF 2.0

### 1.1 Harmonogram obowiązku

- **OBSERWACJA.** 1.02.2026: KSeF 2.0 produkcyjnie, obowiązek dla podatników ze sprzedażą w 2024 r. > 200 mln zł
  (z VAT); od tej daty FA(3) zastępuje FA(2). 1.04.2026: obowiązek dla pozostałych podatników z wyjątkiem
  najmniejszych (sprzedaż dokumentowana fakturami ≤ 10 000 zł brutto miesięcznie).
  [ksef.podatki.gov.pl – Podstawy prawne i kluczowe terminy](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/podstawy-prawne-oraz-kluczowe-terminy/)
  (zmodyfikowano 29.05.2026), [Etapy wdrożenia](https://ksef.podatki.gov.pl/etapy-wdrozenia-ksef).
- **OBSERWACJA.** 1.01.2027: obowiązek dla ostatniej grupy (≤ 10 000 zł/mies. oraz faktury z kas rejestrujących);
  koniec uznawania paragonu z NIP do 450 zł za fakturę uproszczoną; płatność za fakturę z KSeF (czynni podatnicy VAT,
  MPP) wymaga podania numeru KSeF albo identyfikatora zbiorczego.
  [podatki.gov.pl – Ostatni etap wdrożenia KSeF, zmiany od 1.01.2027](https://www.podatki.gov.pl/aktualnosci/ostatni-etap-wdrozenia-ksef-zmiany-od-1-stycznia-2027-r)
  (16–17.11.2026).
- **HIPOTEZA (dla sklepu).** Sklep o sprzedaży fakturowanej > 10 000 zł/mies. ma obowiązek KSeF dla faktur B2B już
  od 1.04.2026; mniejszy od 1.01.2027. Właściwe wymaganie w spec: „moduł musi działać w KSeF od dnia uruchomienia”.

Podstawy prawne (OBSERWACJA, ta sama strona MF): ustawa z 16.06.2023 (Dz.U. 2023 poz. 1598), ustawa z 5.08.2025
(Dz.U. 2025 poz. 1203, fazowanie terminów), rozporządzenie MFiG z 12.12.2025 w sprawie korzystania z KSeF
(Dz.U. 2025 poz. 1815), rozporządzenie z 7.12.2025 o przypadkach bez obowiązku faktur ustrukturyzowanych
(Dz.U. 2025 poz. 1742), rozporządzenie z 7.12.2025 zmieniające rozporządzenie o wystawianiu faktur (Dz.U. 2025
poz. 1740).

### 1.2 Kary

- **OBSERWACJA.** Kary pieniężne z art. 106ni ustawy o VAT: do 100% podatku z faktury wystawionej poza KSeF mimo
  obowiązku, do 18,7% należności, gdy podatku nie wykazano. Pierwotnie miały obowiązywać od 1.01.2027.
  [KPMG – alert 17.09.2026](https://kpmg.com/pl/pl/wiedza/podatki/alert-podatkowy-przedluzenie-odroczenia-kar-za-bledy-w-stosowaniu-ksef-do-konca-2027-r.html),
  [ksef.podatki.gov.pl – Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/).
- **OBSERWACJA [może być nieaktualne].** Ustawa odraczająca kary do 31.12.2027 (czyli kary od 2028 r.): uchwalona
  przez Sejm, przyjęta bez poprawek przez Senat na 69. posiedzeniu (26.11.2026). Podpisu Prezydenta i publikacji
  w Dz.U. nie potwierdziłem.
  [podatki.biz – 69. posiedzenie Senatu](https://www.podatki.biz/artykuly/zakonczylo-sie-69-posiedzenie-senatu-przyjeto-m-in-ustawe-odraczajaca-kary-za-bledy-w-ksef_16_64588.htm),
  [tvp.info](https://www.tvp.info/96345774/sejm-uchwalil-ustawe-odraczajaca-do-konca-2027-r-kary-za-bledy-w-ksef),
  [podatki.gov.pl (projekt w Sejmie, 16.11.2026)](https://www.podatki.gov.pl/aktualnosci/ostatni-etap-wdrozenia-ksef-zmiany-od-1-stycznia-2027-r).
- **OBSERWACJA.** Odroczenie kar nie znosi obowiązku; KKS (art. 62) i zwykłe sankcje VAT działają; KAS sprawdza
  faktury wystawiane poza KSeF. (KPMG, j.w.)

### 1.3 Struktura FA(3)

OBSERWACJA z oficjalnego schematu XSD
[crd.gov.pl/wzor/2025/06/25/13775/schemat.xsd](http://crd.gov.pl/wzor/2025/06/25/13775/schemat.xsd)
(namespace `http://crd.gov.pl/wzor/2025/06/25/13775/`) i strony
[Struktura logiczna FA(3)](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/struktura-logiczna-fa-3/)
(zmodyfikowano 16.11.2026). Broszura:
[broszura FA(3) (PDF)](https://ksef.podatki.gov.pl/media/0ivha0ua/broszura-informacyjna-dotyczaca-struktury-logicznej-fa-3.pdf);
porównanie z FA(2):
[projektowane zmiany FA(3) vs FA(2)](https://ksef.podatki.gov.pl/media/itgkjatt/projektowane-zmiany-w-fa-3-w-porownaniu-do-fa-2-v06-05-2025.pdf).

- Sekcje: `Naglowek`, `Podmiot1` (sprzedawca), `Podmiot2` (nabywca), `Podmiot3` (inne podmioty, do 100),
  `PodmiotUpowazniony`, `Fa` (dane faktury), `Stopka`, opcjonalnie `Zalacznik` (wymaga zgłoszenia w e-US).
- `RodzajFaktury`: `VAT` (podstawowa), `KOR` (korygująca), `ZAL` (zaliczkowa), `ROZ` (rozliczeniowa, art. 106f
  ust. 3, czyli „końcowa”), `UPR` (uproszczona, art. 106e ust. 5 pkt 3), `KOR_ZAL`, `KOR_ROZ`.
- Nabywca bez identyfikatora (konsument): `Podmiot2/DaneIdentyfikacyjne/BrakID = 1`. W `Podmiot2` w FA(3) są
  obowiązkowe znaczniki `JST` i `GV` (1/2: jednostka podrzędna JST, członek grupy VAT). Pola `NrKlienta`,
  `IDNabywcy` opcjonalne.
- Stawki `P_12`: `23`, `22`, `8`, `7`, `5`, `4`, `3`, `0 KR`, `0 WDT`, `0 EX`, `zw`, `oo`, `np I`, `np II`.
- Kwoty: typ `TKwotowy` = max 2 miejsca po przecinku (sumy `P_13_x`, `P_14_x`, `P_15`); `TKwotowy2` = do 8 miejsc
  (ceny jednostkowe `P_9A`/`P_9B`). Wiersze `FaWiersz` do 10 000.
- Ceny brutto: `P_9B` (cena jednostkowa brutto) i `P_11A` (wartość brutto) „w przypadku zastosowania art. 106e
  ust. 7 i 8”; `P_11Vat` = kwota podatku w pozycji (art. 106e ust. 10).
- `FP` = „Faktura, o której mowa w art. 109 ust. 3d ustawy” (faktura do paragonu); `TP` = powiązania nabywca–dostawca.
- Korekta: `PrzyczynaKorekty`, `TypKorekty` (1 data faktury pierwotnej, 2 data korekty, 3 inna),
  `DaneFaKorygowanej` (do 50 000; `NrKSeF=1` + `NrKSeFFaKorygowanej` albo `NrKSeFN=1` dla faktury spoza KSeF),
  `OkresFaKorygowanej` (rabat okresowy, art. 106j ust. 3), `NrFaKorygowany`, `Podmiot1K`, `Podmiot2K`,
  `P_15ZK` (korekty zaliczek).
- Zaliczki: `ZaliczkaCzesciowa` (do 31), `FakturaZaliczkowa` (do 100 odwołań w fakturze rozliczeniowej).
- Płatność: `Platnosc/Zaplacono`, `DataZaplaty`, `FormaPlatnosci`, `RachunekBankowy` (do 100). `WZ` (numery WZ, do 1000).
- **OBSERWACJA (dok. Fakturowni, źródło wtórne).** Opisy dodatkowe `DodatkowyOpis` mają limit 256 znaków.
  [fakturownia/API KSeF.md](https://github.com/fakturownia/API/blob/master/KSeF.md)

### 1.4 Numer KSeF

- **OBSERWACJA.** 35 znaków: `NIP(10)-RRRRMMDD(8)-część techniczna(12 hex)-CRC8(2 hex)`, np.
  `5265877635-20250826-0100001AF629-AF`; CRC-8 wielomian 0x07, init 0x00.
  [CIRFMF/ksef-api – faktury/numer-ksef.md](https://github.com/CIRFMF/ksef-api/blob/main/faktury/numer-ksef.md)
  (repozytorium `CIRFMF/ksef-docs` przekierowuje na `CIRFMF/ksef-api`).
- **OBSERWACJA.** Data otrzymania faktury przez nabywcę w KSeF = data nadania numeru KSeF; dla nabywców z art. 106gb
  ust. 4 (konsumenci, zagraniczni, bez NIP) = data faktycznego otrzymania poza KSeF.
  [ksef.podatki.gov.pl – Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/)

### 1.5 Kody QR na wizualizacji

OBSERWACJA: [CIRFMF/ksef-api – kody-qr.md](https://github.com/CIRFMF/ksef-api/blob/main/kody-qr.md).

- **KOD I** (weryfikacja i pobranie faktury, zawsze na wizualizacji):
  `https://qr.ksef.mf.gov.pl/invoice/{NIP sprzedawcy}/{DD-MM-RRRR z P_1}/{SHA-256 pliku XML w Base64URL}`
  (TE: `qr-test.ksef.mf.gov.pl`, DEMO: `qr-demo.ksef.mf.gov.pl`). Etykieta pod kodem: numer KSeF, a gdy jeszcze go
  nie ma: `OFFLINE`.
- **KOD II** (tylko faktury offline, potwierdza wystawcę):
  `{baza}/certificate/{typ kontekstu}/{wartość}/{NIP sprzedawcy}/{nr seryjny certyfikatu}/{SHA-256 faktury}/{podpis}`;
  podpis RSASSA-PSS SHA-256 (klucz ≥ 2048) albo ECDSA P-256; wymaga **certyfikatu KSeF typu Offline**
  (certyfikat typu Authentication nie może być użyty). Etykieta: `CERTYFIKAT`.
- Kody zgodne z ISO/IEC 18004:2024, generowane lokalnie; normatywnego rozmiaru dokument nie podaje.
- **OBSERWACJA.** Faktura z numerem KSeF udostępniana poza KSeF ma jeden kod QR z numerem KSeF; offline przed
  wysyłką: dwa kody. Krajowemu podatnikowi z NIP faktury offline nie wydaje się poza KSeF, można wydać
  „potwierdzenie transakcji” z dwoma kodami (nie jest fakturą).
  [Tryb offline – niedostępność](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryb-offline-niedostepnosc-ksef/),
  [Tryb offline i kody QR](https://ksef.podatki.gov.pl/ksef-news/tryb-offline-i-kody-qr/) (27.04.2026).

### 1.6 Tryby offline

| Tryb | Podstawa | Kiedy | Termin przesłania do KSeF |
|---|---|---|---|
| offline24 | art. 106nda | dobrowolnie, dowolna przyczyna (np. brak sieci) | najpóźniej następny dzień roboczy po wystawieniu |
| offline – niedostępność | art. 106nh | niedostępność ogłoszona w BIP MF (prace serwisowe) | następny dzień roboczy po zakończeniu niedostępności |
| awaria | art. 106nf | awaria ogłoszona w BIP i w oprogramowaniu interfejsowym | 7 dni roboczych od zakończenia awarii |
| awaria całkowita | art. 106ng | ogłoszona w mediach | nie przesyła się; faktury bez kodów QR |

- **OBSERWACJA.** [Tryb offline24](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryb-offline24/),
  [Tryb offline – niedostępność](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryb-offline-niedostepnosc-ksef/)
  (obie zmodyfikowane 06.02.2026), [Awaria całkowita](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/awaria-calkowita),
  [Tryby szczególne](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryby-szczegolne-wystawiania-faktur/).
- **OBSERWACJA.** Data wystawienia = `P_1` (także gdy faktura online trafia do KSeF później). Gdy awaria wystąpi
  między wystawieniem offline24 a wysyłką, termin wydłuża się do 7 dni roboczych od końca awarii. Korekta faktury
  offline24 wymaga najpierw nadania numeru KSeF fakturze pierwotnej. (Tryb offline24, j.w.)
- **OBSERWACJA.** Komunikaty o niedostępności i awariach publikuje API „Latarnia” (publiczne, bez autoryzacji),
  kategorie `MAINTENANCE`, `FAILURE`, `TOTAL_FAILURE`.
  [CIRFMF/ksef-latarnia](https://github.com/CIRFMF/ksef-latarnia)
- **OBSERWACJA (dok. techniczna).** Odrzucenie faktury offline przez KSeF: dokumentacja przewiduje „korektę
  techniczną”. [CIRFMF/ksef-api – offline/korekta-techniczna.md](https://github.com/CIRFMF/ksef-api/blob/main/offline/korekta-techniczna.md)
  (treści nie analizowałem szczegółowo; HIPOTEZA: obejmuje ponowne przesłanie poprawionego XML z tym samym
  numerem faktury).

### 1.7 Uwierzytelnianie

OBSERWACJA: [CIRFMF/ksef-api – uwierzytelnianie.md](https://github.com/CIRFMF/ksef-api/blob/main/uwierzytelnianie.md).

1. `POST /auth/challenge` (challenge ważny 10 min).
2. Jedna z metod:
   - XAdES: podpisany dokument `AuthTokenRequest` (kwalifikowany podpis/pieczęć, Profil Zaufany, **certyfikat KSeF**)
     → `POST /auth/xades-signature`;
   - **token KSeF**: `{token}|{timestampMs}` szyfrowany RSA-OAEP SHA-256 kluczem publicznym KSeF → `POST /auth/ksef-token`.
3. `GET /auth/{referenceNumber}` (asynchronicznie, odpytywanie), potem `POST /auth/token/redeem` (jednorazowo) →
   `accessToken` (kilkanaście minut) + `refreshToken` (do 7 dni), `POST /auth/token/refresh`.

- Certyfikat KSeF (niekwalifikowany, wydawany przez KSeF) jest zalecany na produkcji (bez OCSP/CRL). Typy:
  Authentication i Offline (ten drugi do KODU II).
- **OBSERWACJA [w ruchu].** API 2.10.0/2.10.1: nowe endpointy tokenów `/tokens/rev2` z okresem ważności
  i zatwierdzaniem (`/tokens/{ref}/approve`); na PROD od 1.01.2027; stare endpointy tokenów wycofane 30.09.2027;
  stare `GET /auth/{ref}` i `/auth/sessions` wspierane do 15.06.2027. API 2.11.0 (PROD 10.12.2026): ograniczenie
  certyfikatu KSeF do jednego kontekstu od 1.01.2027.
  [CIRFMF/ksef-api – api-changelog.md](https://github.com/CIRFMF/ksef-api/blob/main/api-changelog.md)

### 1.8 Sesje, UPO, szyfrowanie

OBSERWACJA: [sesja-interaktywna.md](https://github.com/CIRFMF/ksef-api/blob/main/sesja-interaktywna.md),
[sesja-wsadowa.md](https://github.com/CIRFMF/ksef-api/blob/main/sesja-wsadowa.md).

- Faktura szyfrowana AES-256-CBC (PKCS#7), klucz symetryczny szyfrowany RSAES-OAEP SHA-256 kluczem publicznym MF.
- Sesja interaktywna: `POST /sessions/online` (kod formularza FA(3), zaszyfrowany klucz) → `referenceNumber`,
  ważna 12 h; `POST /sessions/online/{ref}/invoices` (zaszyfrowany XML + SHA-256 i rozmiar przed/po szyfrowaniu);
  weryfikacja asynchroniczna; `POST /sessions/online/{ref}/close` → generowanie zbiorczego UPO. Wiele sesji naraz
  w jednym uwierzytelnieniu.
- Sesja wsadowa: jedna paczka ZIP z wieloma fakturami (podzielona na części), wysyłka części bez limitów żądań.
- UPO: per faktura i zbiorcze dla sesji (n1ebieski/ksef-php-client ma endpointy „Sessions Invoices Upo” i
  „Sessions Upo”, patrz rozdz. 6).
- `GET /invoices/ksef/{ksefNumber}` zwraca od 2.10.1 nagłówki `x-ms-meta-acquisition-date`,
  `x-ms-meta-permanent-storage-date`, `x-ms-meta-hash` (changelog j.w.).

### 1.9 Limity API

- **OBSERWACJA.** Limity per kontekst, domyślne na PROD (dok. z 14.09.2026)
  [limity-api.md](https://github.com/CIRFMF/ksef-api/blob/main/limity/limity-api.md):

| Operacja | req/s | req/min | req/h |
|---|---|---|---|
| `POST /sessions/online` | 10 | 30 | 120 |
| `POST /sessions/online/{ref}/invoices` | 10 | 30 | **180** |
| `POST /sessions/batch` | 10 | 20 | 60 |
| status faktury w sesji | 30 | 120 | 1200 |
| `GET /invoices/ksef/{nr}` | 8 | 16 | 64 |
| `POST /invoices/query/metadata` | 8 | 16 | 20 |
| pozostałe (domyślnie) | 10 | 30 | 120 |

- Przekroczenie: HTTP 429 + `Retry-After`, powtarzane przekroczenia wydłużają blokadę, możliwa blokada podmiotu/IP.
- TE: limity 10× wyższe, sterowalne (`/testdata/rate-limits`); DEMO = PROD.
- Limity rozmiarów (dok. 26.08.2026) [limity.md](https://github.com/CIRFMF/ksef-api/blob/main/limity/limity.md):
  faktura 1 MB (z załącznikiem 3 MB), 10 000 faktur w sesji, 500 faktur w identyfikatorze zbiorczym; bieżące limity
  kontekstu: `GET /limits/context`.
- Indywidualne zwiększenie limitów: wniosek z załącznikiem.
  [Dostosowanie limitów API – komunikat](https://ksef.podatki.gov.pl/komunikaty-techniczne/dostosowanie-limitow-api-ksef-20-do-indywidualnych-potrzeb-komunikat-dla-integratorow/)
- **HIPOTEZA (skala sklepu).** 180 faktur/h w sesji interaktywnej to ok. 4 300/dobę. Przy wizji 60 tys. użytkowników
  i fakturach głównie na żądanie to zwykle wystarcza, ale szczyty (wyprzedaże, korekty masowe po zwrotach) wymagają
  kolejki z ograniczeniem tempa, obsługi 429/`Retry-After` i trybu wsadowego dla zaległości. MF sam zaleca wsadowy
  tryb, gdy limity interaktywne są regularnie osiągane (załącznik do wniosku o zwiększenie limitów).

### 1.10 Środowiska

**OBSERWACJA.** [srodowiska.md](https://github.com/CIRFMF/ksef-api/blob/main/srodowiska.md):

| | API docs | Dane | Uwagi |
|---|---|---|---|
| TEST (TE, wersje RC) | https://api-test.ksef.mf.gov.pl/docs/v2 | fikcyjne, współdzielone między integratorami | certyfikat self-signed, losowe NIP-y |
| DEMO (przedprodukcja) | https://api-demo.ksef.mf.gov.pl/docs/v2 | fikcyjne | limity jak PROD |
| PROD | https://api.ksef.mf.gov.pl/docs/v2 | prawnie wiążące | SLA |

Oficjalne klienty MF: C# [ksef-client-csharp](https://github.com/CIRFMF/ksef-client-csharp), Java
[ksef-client-java](https://github.com/CIRFMF/ksef-client-java); generator wizualizacji PDF (TypeScript, MIT)
[ksef-pdf-generator](https://github.com/CIRFMF/ksef-pdf-generator). Oficjalnego klienta PHP nie ma.

### 1.11 Dostępność faktur dla nabywcy, przechowywanie w KSeF

- **OBSERWACJA.** Nabywca z NIP otrzymuje fakturę przez KSeF (data otrzymania = nadanie numeru). Kod QR daje
  dostęp anonimowy (bez logowania). Faktury w KSeF przechowywane 10 lat od końca roku wystawienia (art. 112aa).
  [ksef.podatki.gov.pl – szkolenie IAS (PDF)](https://ksef.podatki.gov.pl/media/3szp43d2/ksef-szkolenie-dla-branzy-franczyzobiorcy-ias-warszawa.pdf),
  [Pytania i odpowiedzi KSeF 2.0](https://ksef.podatki.gov.pl/pytania-i-odpowiedzi-ksef-20).

---

## 2. Faktury dla konsumentów (B2C) i paragony

### 2.1 Czy B2C idzie do KSeF

- **OBSERWACJA.** Faktury dla osób fizycznych nieprowadzących działalności nie podlegają obowiązkowi KSeF
  (art. 106ga ust. 2 pkt 4), ale sprzedawca może je wystawiać w KSeF dobrowolnie. Konsumentowi przekazuje się je
  w uzgodniony sposób (art. 106gb ust. 4), np. wydruk albo PDF z kodem QR i numerem KSeF.
  [ksef.podatki.gov.pl – Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/),
  [Podstawy prawne i kluczowe terminy](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/podstawy-prawne-oraz-kluczowe-terminy/),
  [infor.pl, 23.03.2026 (wtórne)](https://ksiegowosc.infor.pl/podatki/vat/faktura/7529636,faktury-dla-konsumentow-w-2026-r-czy-mozna-wystawiac-w-ksef-jak-przekazac-nabywcy.html).
- **OBSERWACJA.** Gdy faktura B2C jest w KSeF, dokumentem jest XML w KSeF; PDF jest wizualizacją i musi mieć kod QR.
  (infor.pl, j.w.; kody QR: rozdz. 1.5)
- **HIPOTEZA.** Sposób doręczenia (e-mail z PDF, konto klienta) warto zapisać w regulaminie sklepu i zebrać
  akceptację przed zakupem (infor.pl zaleca). Faktura elektroniczna poza KSeF wymaga akceptacji odbiorcy
  (art. 106n ust. 1) – akceptacja regulaminu to praktyka rynkowa, nie potwierdzałem w źródle oficjalnym.

### 2.2 Faktura na żądanie, faktura bez żądania

- **OBSERWACJA.** Art. 106b ust. 3: na żądanie nabywcy podatnik wystawia fakturę, jeśli żądanie zgłoszono w ciągu
  3 miesięcy od końca miesiąca dostawy albo otrzymania zapłaty. Konsumentowi faktura należy się zasadniczo tylko na
  żądanie. [infor.pl – tekst jednolity ustawy o VAT](https://www.infor.pl/akt-prawny/DZU.2025.167.0000775,ustawa-o-podatku-od-towarow-i-uslug.html),
  [infor.pl, 23.03.2026](https://ksiegowosc.infor.pl/podatki/vat/faktura/7529636,faktury-dla-konsumentow-w-2026-r-czy-mozna-wystawiac-w-ksef-jak-przekazac-nabywcy.html).
- **HIPOTEZA.** Wystawienie faktury konsumentowi bez żądania jest dopuszczalne (brak zakazu), ale nie zwalnia z
  ewidencji na kasie, jeśli sklep nie korzysta ze zwolnienia (rozdz. 2.4). Wymaga potwierdzenia z księgową.
- **HIPOTEZA.** Wewnątrzwspólnotowa sprzedaż na odległość rozliczana w OSS/IOSS jest wyłączona z KSeF (OBSERWACJA:
  „Transakcje IOSS i OSS nieunijny są wyłączone z obowiązkowego KSeF”,
  [Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/));
  zakres dla OSS unijnego i obowiązek faktury w OSS sprawdzić w rozporządzeniu Dz.U. 2025 poz. 1742.

### 2.3 Faktura do paragonu

- **OBSERWACJA.** Art. 106b ust. 5: przy sprzedaży zaewidencjonowanej na kasie fakturę dla **podatnika** wystawia
  się tylko, gdy paragon zawiera jego NIP; ust. 6: naruszenie = dodatkowe zobowiązanie 100% VAT z faktury.
  Art. 106h: przy fakturze do paragonu podatnik zachowuje paragon (albo numer dokumentu i numer unikatowy kasy dla
  paragonu elektronicznego). (tekst jednolity, infor.pl, j.w.)
- **OBSERWACJA.** Do 31.12.2026 paragon z NIP do 450 zł brutto (100 EUR) jest fakturą uproszczoną (art. 106e ust. 5
  pkt 3) i nie idzie do KSeF; od 1.01.2027 nie jest i do paragonu z NIP wystawia się fakturę w KSeF.
  [Podstawy prawne i kluczowe terminy](https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/podstawy-prawne-oraz-kluczowe-terminy/),
  [podatki.gov.pl – zmiany od 1.01.2027](https://www.podatki.gov.pl/aktualnosci/ostatni-etap-wdrozenia-ksef-zmiany-od-1-stycznia-2027-r).
- **OBSERWACJA.** W FA(3) faktura do paragonu ma znacznik `FP` (art. 109 ust. 3d); w JPK_V7 ujmowana osobno, nie
  zwiększa podatku należnego (sprzedaż jest w raporcie kasy).
  XSD j.w.; [jpk.info.pl (wtórne, 30.07.2026)](https://jpk.info.pl/faktury/e-faktura-ustrukturyzowana-ksef/paragon-nip/);
  [infor.pl – skarbówka o FP dla konsumenta](https://ksiegowosc.infor.pl/podatki/vat/jpk-vat/7554826,skarbowka-wyjasnia-jak-ujac-w-ewidencji-vat-jpk-vat-z-deklaracja-fakture-do-paragonu-wystawiona-w-ksef-na-zadanie-konsumenta-albo-rolnika-ryczaltowego.html).
- **HIPOTEZA.** Konsument może żądać faktury do paragonu (bez NIP na paragonie, bo art. 106b ust. 5 dotyczy tylko
  podatników); taka faktura może iść do KSeF dobrowolnie ze znacznikiem `FP`.
- **Wniosek dla sklepu.** Jeśli sklep ewidencjonuje sprzedaż na kasie, checkout musi pytać o NIP **przed**
  wydrukiem paragonu (firma bez NIP na paragonie nie dostanie faktury).

### 2.4 Kasa fiskalna w sprzedaży wysyłkowej

- **OBSERWACJA.** Rozporządzenie MF z 17.12.2024 w sprawie zwolnień z obowiązku ewidencji przy zastosowaniu kas
  (Dz.U. 2024 poz. 1902, zmienione Dz.U. 2026 poz. 420 od 31.03.2026), obowiązuje do 31.12.2027.
  **Załącznik, część II, poz. 41**: dostawa towarów w systemie wysyłkowym (pocztą lub kurierem), jeśli dostawca
  otrzyma całą zapłatę za pośrednictwem poczty, banku lub SKOK na rachunek, a z ewidencji i dowodów zapłaty wynika,
  jakiej czynności i jakiego nabywcy (z adresem) dotyczy.
  [Dz.U. 2024 poz. 1902 (eli.gov.pl, HTML)](https://eli.gov.pl/api/acts/DU/2024/1902/text.html),
  [Dz.U. 2026 poz. 420](https://eli.gov.pl/eli/DU/2026/420/ogl).
- **OBSERWACJA.** Zwolnienie nie obejmuje towarów z § 4 ust. 1 pkt 1, m.in.: komputery, tablety, konsole,
  elektronika (TV, telefony, smartwatche), sprzęt fotograficzny, nośniki danych, wyroby tytoniowe, alkohol > 1,2%,
  perfumy, paliwa. (Dz.U. 2024 poz. 1902, j.w.)
- **HIPOTEZA.** Płatności przez bramki (PayU, Przelewy24, BLIK, karta) mieszczą się w zwolnieniu, jeśli da się
  przypisać wpłatę do zamówienia (interpretacja KIS 0111-KDIB3-2.4012.174.2020.2.MN wg komentarzy; za pobraniem
  przez kuriera – interpretacje rozbieżne). Odbiór osobisty wyłącza „system wysyłkowy”.
  [ifirma.pl](https://www.ifirma.pl/kasa-fiskalna/platnosc-przelewem-a-zwolnienie-z-kasy-fiskalnej/),
  [poradnikprzedsiebiorcy.pl – PayU](https://poradnikprzedsiebiorcy.pl/-czy-platnosc-przez-payu-zwalnia-z-kasy-fiskalnej),
  [rp.pl – pobranie](https://pro.rp.pl/podatki/art3350971-vat-forma-zaplaty-pozwoli-sklepom-internetowym-uniknac-kasy-fiskalnej).
  **Wymaganie dla modułu:** ewidencja musi wiązać płatność (identyfikator operatora i wypłaty zbiorczej) z zamówieniem
  i nabywcą. Decyzja „kasa czy zwolnienie” zależy od asortymentu i form płatności sklepu (pytanie do właściciela).

---

## 3. Elementy faktury, terminy, korekty, numeracja

Źródło brzmienia przepisów: tekst jednolity ustawy o VAT (Dz.U. 2025 poz. 775) w
[infor.pl](https://www.infor.pl/akt-prawny/DZU.2025.167.0000775,ustawa-o-podatku-od-towarow-i-uslug.html)
(OBSERWACJA, chyba że zaznaczono).

### 3.1 Elementy (art. 106e ust. 1)

Data wystawienia; **kolejny numer nadany w ramach jednej lub więcej serii, który w sposób jednoznaczny identyfikuje
fakturę** (pkt 2); imiona i nazwiska lub nazwy i adresy sprzedawcy i nabywcy; NIP sprzedawcy; NIP nabywcy (gdy jest
podatnikiem); data dostawy/zapłaty, jeśli inna niż data wystawienia; nazwa towaru/usługi; miara i ilość; cena
jednostkowa netto; opusty i obniżki, w tym za wcześniejszą zapłatę, jeśli nie są w cenie jednostkowej (pkt 10);
wartość netto; stawka (pkt 12); suma netto per stawka; kwota podatku od sumy netto per stawka (pkt 14); kwota należności
ogółem (pkt 15); „mechanizm podzielonej płatności” przy kwocie > 15 000 zł brutto i towarach z zał. 15 (pkt 18a);
podstawa zwolnienia przy `zw`; inne oznaczenia szczególne (metoda kasowa, odwrotne obciążenie, samofakturowanie).

- **HIPOTEZA.** Numeracja: jedna seria na sprzedawcę albo kilka (np. osobna dla korekt, zaliczek, offline);
  ciągłość w serii, bez luk ani duplikatów. Numer nadaje sprzedawca (pole `P_2`), niezależnie od numeru KSeF.
  W KSeF nie ma „anulowania” – numer raz użyty w przyjętej fakturze zostaje.

### 3.2 Terminy (art. 106i)

- Ogólnie: do 15. dnia miesiąca następującego po miesiącu dostawy (ust. 1).
- Zapłata przed dostawą (zaliczka/przedpłata): do 15. dnia miesiąca po miesiącu otrzymania zapłaty (ust. 2).
- Nie wcześniej niż 60 dni przed dostawą albo otrzymaniem zapłaty (ust. 7); wyjątek dla usług ciągłych z okresem
  rozliczeniowym (ust. 8).
- **HIPOTEZA (sklep).** W e-commerce z przedpłatą obowiązek podatkowy powstaje zwykle z dostawą, ale zapłata
  przed dostawą rodzi obowiązek podatkowy z chwilą otrzymania zapłaty (art. 19a ust. 8). Przy przedpłacie w jednym
  miesiącu i wysyłce w następnym faktura na żądanie B2B dokumentuje zapłatę (rodzaj `ZAL`) albo, jeśli wystawiana po
  dostawie, jedną fakturę `VAT`. Do potwierdzenia z księgową, bo wpływa na model zdarzeń.

### 3.3 Faktura zaliczkowa i rozliczeniowa (art. 106f)

- **OBSERWACJA (XSD).** `ZAL` = faktura dokumentująca zapłatę przed czynnością oraz faktura z art. 106f ust. 4
  (gdy zaliczka obejmuje całą zapłatę, faktura zaliczkowa wystarcza, nie wystawia się końcowej); `ROZ` = faktura
  z art. 106f ust. 3 (końcowa: wartość pomniejszona o zaliczki, z odwołaniem do faktur zaliczkowych
  `FakturaZaliczkowa`).

### 3.4 Korekty (art. 106j, art. 29a ust. 13)

- Przypadki (art. 106j ust. 1): zmiana podstawy/podatku (rabat, obniżka), zwrot towarów i opakowań, zwrot całości
  lub części zapłaty, pomyłka w dowolnej pozycji. Elementy (ust. 2): numer i data korekty, **numer KSeF faktury
  korygowanej** (pkt 2a, gdy nadano), dane z faktury korygowanej, kwota korekty per stawka albo prawidłowa treść
  pozycji; ust. 2a: wyrazy „FAKTURA KORYGUJĄCA”/„KOREKTA” i przyczyna (opcjonalnie). Ust. 3: korekta zbiorcza
  rabatu za okres (`OkresFaKorygowanej`).
- **OBSERWACJA.** W okresie obowiązkowego KSeF korekty wystawia się w KSeF, także do faktur pierwotnie wystawionych
  poza KSeF. Korekta in minus w KSeF obniża podstawę w okresie wystawienia, bez potwierdzenia odbioru, bo nabywca
  otrzymuje ją w KSeF. [Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/).
- **HIPOTEZA.** Art. 29a ust. 13 wymaga dokumentacji uzgodnienia z nabywcą warunków obniżenia podstawy; art. 29a
  ust. 15 pkt 5 wyłącza ten warunek dla korekt wystawionych w KSeF (wg [prawo.pl](https://www.prawo.pl/podatki/jak-skorygowac-faktury-in-minus-z-ksef,531766.html)
  i [fakturaxl.pl](https://www.fakturaxl.pl/ksef-zmiany-w-wystawianiu-faktur-korygujacych)); dokładne brzmienie
  sprawdzić w Dz.U. 2026 poz. 1263, bo przy korektach spoza KSeF (np. B2C poza KSeF) dokumentacja dalej jest potrzebna.
  [Interpelacja 17096](https://api.sejm.gov.pl/sejm/term10/interpellations/17096/body).
- **OBSERWACJA (XSD).** Korekta danych nabywcy: `Podmiot2K` z pełnymi danymi z faktury korygowanej. **Błędnego NIP
  nabywcy nie koryguje się** – wymagana korekta do zera i nowa faktura na właściwego nabywcę. To samo dla błędnego
  NIP sprzedawcy (`Podmiot1K`).
- **OBSERWACJA.** Noty korygujące nie są wystawiane w KSeF.
  [Wystawianie i otrzymywanie faktur](https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/).
- **Anulowanie.** HIPOTEZA (zgodna z praktyką MF i dostawców): faktury przyjętej w KSeF nie da się anulować ani
  usunąć; błąd = korekta (np. do zera). Fakturownia: „wszelkie korekty realizowane są wyłącznie poprzez wystawienie
  faktur korygujących zgodnie z zasadami KSeF” ([KSeF.md](https://github.com/fakturownia/API/blob/master/KSeF.md)).
  Faktura B2C wystawiona poza KSeF może być anulowana tylko, jeśli nie trafiła do obrotu (praktyka; HIPOTEZA).

---

## 4. Zaokrąglenia, rabaty, wysyłka, stawki

- **OBSERWACJA.** Art. 106e ust. 11: kwoty podatku w złotych, zaokrąglane do pełnych groszy (< 0,5 gr pomija się,
  ≥ 0,5 gr w górę). Art. 106e ust. 7: kwotę podatku można obliczyć od wartości brutto wg wzoru
  `KP = (WB × SP) / (100 + SP)` (wzór w ustawie w formie grafiki; HIPOTEZA co do zapisu); ust. 8: wtedy zamiast ceny
  i wartości netto można podać cenę i wartość brutto; ust. 9: suma netto = brutto − podatek, osobno per stawka;
  ust. 10: można podać kwotę podatku per pozycja i zsumować. (tekst jednolity, infor.pl, j.w.)
- **OBSERWACJA (XSD).** FA(3) obsługuje obie metody: netto (`P_9A`, `P_11`) i brutto (`P_9B`, `P_11A`), opcjonalnie
  podatek per wiersz `P_11Vat`. Sumy `P_13_x`/`P_14_x`/`P_15` – 2 miejsca po przecinku; ceny jednostkowe do 8.
- **HIPOTEZA (rekomendacja dla sklepu B2C).** Sklep pokazuje ceny brutto (wymóg informacji o cenie dla konsumenta),
  więc spójna metoda to „od brutto per stawka” (ust. 7–9): suma brutto per stawka → VAT = round(brutto × s / (100+s))
  → netto = brutto − VAT. Daje to zgodność kwoty do zapłaty z koszykiem co do grosza. Metoda musi być jedna dla
  faktury, korekty i paragonu; kwoty liczy API (zasada projektu), front tylko wyświetla.
- **Rabaty.** OBSERWACJA: opusty podaje się osobno (pkt 10), chyba że są w cenie jednostkowej. HIPOTEZA: kod
  rabatowy na całe zamówienie trzeba rozłożyć na pozycje (proporcjonalnie do wartości, per stawka), bo podatek liczy
  się per stawka; rozkład z resztą groszową przypisaną deterministycznie (np. do największej pozycji).
- **Koszty dostawy.** HIPOTEZA (utrwalona praktyka interpretacyjna, źródła wtórne): wysyłka towaru to świadczenie
  pomocnicze, ma stawkę towaru; przy różnych stawkach dzieli się proporcjonalnie do wartości towarów.
  [podatki.biz](https://www.podatki.biz/artykuly/stawka-vat-dla-kosztow-przesylki_4_54528.htm),
  [infor.pl](https://ksiegowosc.infor.pl/podatki/vat/stawki-vat/753371,Koszty-wysylki-towarow-stawka-VAT.html),
  [ifirma.pl – przykład proporcji](https://www.ifirma.pl/blog/jak-najkorzystniej-rozliczyc-koszty-wysylki-towaru/).
  Interpretacje indywidualne wiążą tylko wnioskodawcę.
- **Stawki.** OBSERWACJA (XSD): 23, 8, 5, 0 (KR/WDT/EX), zw (z podstawą zwolnienia), oo, np I/II; historyczne 22/7/4/3
  do korekt. Stawka jest atrybutem produktu (pozycji), nie zamówienia.

---

## 5. Retencja i RODO

- **OBSERWACJA.** Art. 112: ewidencje i dokumenty przechowuje się do upływu terminu przedawnienia zobowiązania
  podatkowego. Art. 112a: faktury przechowuje się wg okresów, z dostępem dla organów. **Art. 112aa: faktury
  ustrukturyzowane są przechowywane w KSeF 10 lat od końca roku wystawienia; do nich nie stosuje się art. 112 i 112a**;
  jeśli 10 lat upływa przed przedawnieniem, trzeba je przechowywać poza KSeF do przedawnienia.
  (tekst jednolity, infor.pl, offset art. 108–114; [KSeF przechowa faktury 10 lat – infor.pl](https://ksiegowosc.infor.pl/wiadomosci/5658241,KSeF-przechowa-faktury-przez-10-lat.html))
- **OBSERWACJA (ustawa).** Przedawnienie zobowiązania podatkowego: 5 lat od końca roku kalendarzowego, w którym
  upłynął termin płatności podatku (art. 70 § 1 Ordynacji podatkowej), z możliwością zawieszenia i przerwania biegu.
  [Ordynacja podatkowa – ISAP](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU19971370926).
- **HIPOTEZA (wymaganie dla modułu).** Faktury B2C wystawione poza KSeF sklep przechowuje sam co najmniej do końca
  6. roku od wystawienia (VAT za grudzień płatny w styczniu), z zapasem na zawieszenie biegu przedawnienia. Faktury
  w KSeF przechowuje MF, ale sklep i tak trzyma XML, numer KSeF, hash i UPO (dowód, wizualizacja, ponowna wysyłka
  konsumentowi). Zwrot/reklamacja i rachunkowość (ustawa o rachunkowości – 5 lat dla dowodów księgowych) mogą
  wydłużać okresy.
- **OBSERWACJA (RODO).** Art. 6 ust. 1 lit. c (przetwarzanie niezbędne do wypełnienia obowiązku prawnego) i art. 17
  ust. 3 lit. b (prawo do usunięcia nie ma zastosowania, gdy przetwarzanie jest niezbędne do wywiązania się
  z obowiązku prawnego). [RODO – EUR-Lex](https://eur-lex.europa.eu/eli/reg/2016/679/oj).
- **HIPOTEZA (projekt).** Przy żądaniu usunięcia konta:
  - **nie wolno** anonimizować ani usuwać danych z wystawionych faktur i korekt (nabywca: imię i nazwisko/nazwa,
    adres, NIP; pozycje, kwoty, daty, numer, numer KSeF, XML, UPO) – podstawa: art. 6 ust. 1 lit. c, 17 ust. 3 lit. b,
    art. 112/112a; dane te trzeba też ograniczyć do celu (dostęp tylko dla ról księgowych);
  - **można** anonimizować dane zamówienia niebędące częścią faktury ani dowodem zapłaty: e-mail, telefon,
    adres dostawy (jeśli inny niż na fakturze), notatki, historię koszyka, konto klienta, zgody marketingowe;
    dowód zapłaty potrzebny do zwolnienia z kasy (poz. 41) i rozliczeń trzeba zachować przez okres przedawnienia;
  - po upływie okresu retencji dane faktur poza KSeF usuwa się (zadanie okresowe), w KSeF ich nie usuniemy.
  - Faktura B2C w KSeF przekazuje dane konsumenta do systemu MF na 10 lat – to legalne (dobrowolne wystawienie
    w KSeF), ale warto to wymienić w klauzuli informacyjnej (odbiorca danych: MF/KAS).

---

## 6. Biblioteki i narzędzia PHP

### 6.1 Klienci KSeF 2.0 (Packagist, stan 7.12.2026)

Dane z [Packagist API](https://packagist.org/search.json?q=ksef) i GitHub API (OBSERWACJA):

| Pakiet | Licencja | PHP | Ostatnie wydanie | Pobrania | Uwagi |
|---|---|---|---|---|---|
| [n1ebieski/ksef-php-client](https://github.com/N1ebieski/ksef-php-client) | MIT | ^8.4 (gałąź 2.x), 1.x: 8.1+ | 2.2.0, 6.12.2026 (103 wydania) | 181 tys., 94 gwiazdki | pełne API 2.0, FA(3) i FA_RR(1) jako DTO, XAdES (RSA i EC), token, certyfikat KSeF, CSR, sesje online i wsadowe (async), UPO, kody QR (KOD I i II, adapter endroid/qr-code), offline, PDF przez zewnętrzny CLI Node; PSR-18/PSR-16; zależności: cuyz/valinor, phpseclib, krowinski/bcmath-extended; praktycznie jeden opiekun (865 z ~890 commitów) |
| [intermedia/ksef-api-v2](https://github.com/tommekk83/ksef-api-v2) | MIT | >=8.2 | v0.11.5, 7.01.2026 | 4 tys. | wygenerowany (Speakeasy), od stycznia bez wydań – nie nadąża za API 2.8–2.11 |
| [intermedia/ksef-fa3](https://github.com/tommekk83/ksef-fa3) | MIT | ^8.1 | v1.0.3, 10.11.2026 | 5,5 tys. | tylko modele FA(3), serializacja XML, walidacja XSD |
| [b44x/ksef-php](https://github.com/b44x/ksef-php) | MIT | ^8.2 | v0.12.1, 11.10.2026 | ~800 | framework-agnostic SDK, PSR, młody |
| [nozugroup/ksef-client-php](https://github.com/nozugroup/ksef-client-php) | MIT | ^8.2 | 0.1.0, 3.05.2026 | ~400 | cienki wrapper, jedno wydanie |

- **OBSERWACJA.** n1ebieski README: tabela wsparcia (2.x = PHP 8.4+, wszystkie zmiany; 1.x = PHP 8.1+, krytyczne
  zmiany KSeF), PDF faktury i UPO przez [n1ebieski/ksef-pdf-generator](https://github.com/N1ebieski/ksef-pdf-generator)
  (fork narzędzia TypeScript MF – wymaga Node w obrazie), integracja z cache Symfony (`Psr16Cache`).
- **HIPOTEZA (ryzyka).** Bus factor 1; API KSeF zmienia się co kilka tygodni (2.8 → 2.11 we wrześniu–grudniu 2026,
  wycofania 15.06.2027 i 30.09.2027) – potrzebna kontrola wersji i testy kontraktowe na TE/DEMO. Kryptografię
  (AES, RSA-OAEP, XAdES, podpis KODU II) lepiej brać z biblioteki niż pisać samemu.

### 6.2 PDF i QR

| Pakiet | Licencja | PHP | Uwagi |
|---|---|---|---|
| [dompdf/dompdf](https://packagist.org/packages/dompdf/dompdf) 3.1.6 | LGPL-2.1 | ^7.1 \|\| ^8.0 | HTML/CSS → PDF w PHP, CSS 2.1 + część 3; wystarczy na fakturę |
| [mpdf/mpdf](https://packagist.org/packages/mpdf/mpdf) 8.3.2 | **GPL-2.0-only** | do ~8.6 | lepsze CSS i fonty, ale GPL (copyleft) |
| [tecnickcom/tcpdf](https://packagist.org/packages/tecnickcom/tcpdf) 7.0.29 | LGPL-3.0+ | >=8.2 | API rysowania, nie HTML-first |
| [gotenberg/gotenberg-php](https://packagist.org/packages/gotenberg/gotenberg-php) 3.11 | MIT | ^8.3 | klient usługi Gotenberg (Chromium w kontenerze) – nowa usługa w compose i chartcie |
| [endroid/qr-code](https://packagist.org/packages/endroid/qr-code) 6.3.0 | MIT | **^8.5** | adapter gotowy w n1ebieski; PNG wymaga `ext-gd`, SVG nie |
| [chillerlan/php-qrcode](https://packagist.org/packages/chillerlan/php-qrcode) 6.0.1 | MIT/Apache-2.0 | ^8.2 | alternatywa |

(OBSERWACJA: wersje i licencje z Packagist.) HIPOTEZA: dompdf + endroid/qr-code (SVG) to najprostszy wariant bez
nowej usługi; Gotenberg tylko przy wymaganiach typograficznych. Oficjalny generator MF (TypeScript) daje wizualizację
zgodną z MF, ale wymaga Node w obrazie API.

### 6.3 NIP, Biała lista, VIES

- **NIP (OBSERWACJA – powszechnie znany algorytm; źródło wtórne):** 10 cyfr, wagi 6,5,7,2,3,4,5,6,7, suma mod 11 =
  cyfra kontrolna; wynik 10 = NIP nieprawidłowy.
  [Wikipedia – NIP](https://pl.wikipedia.org/wiki/Numer_identyfikacji_podatkowej). Walidacja sumy kontrolnej nie
  potwierdza, że podmiot istnieje.
- **Biała lista (OBSERWACJA)** [gov.pl – API Wykazu podatników VAT](https://www.gov.pl/web/kas/api-wykazu-podatnikow-vat.)
  (wersja 31.0, 5.11.2026): **od 15.10.2026 nowy adres** `https://wykazpodatnikowvat.mf.gov.pl/api/`
  (test: `wykazpodatnikowvat-test.mf.gov.pl/api/`), stary `wl-api.mf.gov.pl` obsługiwany do 1.12.2026 (już
  wygaszony [może wymagać sprawdzenia]). Limity: `search` 100 zapytań/dzień po maks. 30 podmiotów; `check` 5000
  podmiotów; API WL2 (`/api2`) 50 000 zapytań/dzień; po przekroczeniu blokada do 0:00. Bez klucza API.
  HIPOTEZA: dla sklepu wystarczy sprawdzenie statusu VAT przy zapisie NIP w koncie/kasie, z cache (dane dzienne).
- **VIES (HIPOTEZA – źródła wtórne):** REST `https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number`
  (test: `check-vat-test-service`), spec Swagger na ec.europa.eu; potrzebne tylko przy WDT (stawka `0 WDT`) dla
  nabywców z UE. [packagist – rocketfellows/vies-vat-validation-php-sdk-rest](https://packagist.org/packages/rocketfellows/vies-vat-validation-php-sdk-rest),
  [Your Europe – VIES](https://europa.eu/youreurope/vies_en).

---

## 7. Zewnętrzne systemy fakturowe i ERP

| System | KSeF | API faktur/korekt/PDF | Sandbox | Koszt (orientacyjnie) | Źródło |
|---|---|---|---|---|---|
| **Fakturownia** | tak, automatyczna wysyłka (`gov_save_and_send`, `send_to_ksef`), status `gov_status`, numer `gov_id`, błędy `gov_error_messages`, offline24 wykrywany z `issue_date`, kody QR na wizualizacji | REST: `POST /invoices.json` (`kind`: vat, advance, final, correction z `correction_before/after`), `GET /invoices/{id}.pdf`, `send_by_email` | tryb DEMO KSeF w koncie (`demo_processing`, `demo_ok`) | 0 zł (3 faktury/mies.) do 83,46 zł netto/mies.; API i KSeF we wszystkich planach | [github fakturownia/API](https://github.com/fakturownia/API), [KSeF.md](https://github.com/fakturownia/API/blob/master/KSeF.md) (push 16.11.2026), [cennik](https://fakturownia.pl/cennik) |
| **inFakt** | tak (wysyłka, status, zbiorczo, import z KSeF) | REST v3 `api.infakt.pl/api/v3`, klucz API, korekty w dokumentacji | tak, środowisko testowe z limitami | cennik API niepodany | [infakt.pl/developers](https://www.infakt.pl/developers/), [docs.infakt.pl](https://docs.infakt.pl) |
| **wFirma** | tak; faktury z API automatycznie do KSeF przy utworzeniu; właściciel klucza API musi mieć certyfikat KSeF w wFirma; brak szkiców przez API | REST, dokumentacja doc.wfirma.pl | brak danych | brak danych | [pomoc.wfirma.pl – API](https://pomoc.wfirma.pl/-api-interfejs-dla-programistow), [problemy z integracją KSeF](https://pomoc.wfirma.pl/-jak-rozwiazac-problemy-z-integracja-ksef-w-systemie-wfirma-pl) |
| **iFirma** | tak, wysyłka przy zapisie faktury (też z API) | API (HMAC), dokumentacja endpointów nieznaleziona; wrapper [miwaniec/ifirma-api](https://github.com/miwaniec/ifirma-api) | brak danych | brak danych | [ifirma.pl/ksef](https://www.ifirma.pl/ksef/), [API dla e-commerce](https://www.ifirma.pl/ecommerce/integracje/api-dla-e-commerce/) |
| **Comarch ERP Optima / XL** | tak (Optima od 2026.4.1/2026.5.1; płatna usługa Comarch KSeF po okresie bezpłatnym; DEMO i PROD) | publicznego REST do wystawiania faktur nie znalazłem (HIPOTEZA: integracja przez partnerów/EDI) | – | licencja + usługa KSeF | [pomoc.comarch.pl – Optima KSeF](https://pomoc.comarch.pl/optima/pl/2026_5/index.php/dokumentacja/krajowy-system-e-faktur-ksef/), [XL185](https://pomoc.comarch.pl/xl/index.php/dokumentacja/xl185-krajowy-system-e-faktur-ksef-eksport/) |
| **Subiekt nexo (Sfera)** | tak, natywnie (wg źródeł wtórnych) | Sfera = SDK .NET na Windows przy lokalnej instalacji (HIPOTEZA) | – | licencja nexo PRO + Sfera (źródła wtórne, rozbieżne ceny) | [kluczesoft.pl (wtórne)](https://kluczesoft.pl/pomoc/poradnik/ksef-subiekt) |
| **enova365** | tak (moduł KSeF) | API/WebAPI (HIPOTEZA) | – | brak danych | [enova.pl – KSeF Q&A (PDF)](https://enova.pl/content/uploads/2024/02/ksef-qa-pytania-i-kategorie-prawne-enova365-wersja-do-internetu.pdf) |
| **Symfonia** | tak; Symfonia KSeF Plus ma własne API dla zewnętrznych systemów | API KSeF Plus | – | brak danych | [symfonia.pl/oprogramowanie/ksef](https://symfonia.pl/oprogramowanie/ksef/) |

HIPOTEZA: chmurowe systemy (Fakturownia, inFakt) mają API gotowe do integracji ze sklepem i sandbox; ERP desktopowe
(Optima, Subiekt, enova, Symfonia) to zwykle integracja przez partnerów, nie bezpośrednio z API sklepu. Dane
o ERP pochodzą głównie z materiałów marketingowych i partnerów – przed decyzją potrzebna weryfikacja u dostawcy.

---

## 8. Wnioski dla specyfikacji (HIPOTEZY projektowe)

1. **Decyzja główna (właściciel):** własna integracja z KSeF (moduł Invoicing w API + biblioteka klienta) albo
   delegacja do systemu fakturowego (np. Fakturownia API: KSeF, QR, PDF, offline24, korekty, ~10–85 zł/mies.).
   Delegacja: mniej kodu i ryzyka zmian API KSeF, ale zależność zewnętrzna, limity dostawcy, dane klientów u
   podmiotu przetwarzającego (umowa powierzenia). Własna: pełna kontrola, ale utrzymanie zmian KSeF (kilka wydań na
   kwartał) i certyfikatów.
2. **Jeśli własna:** `n1ebieski/ksef-php-client` ^2 (MIT, PHP 8.4+, najpełniejszy i aktywny) za portem domeny
   (np. `KsefGateway`), żeby wymiana biblioteki nie ruszała domeny; wysyłka asynchroniczna (Messenger) z kolejką
   ograniczającą tempo (180/h, 429 + `Retry-After`), idempotencja po numerze faktury i hashu XML, przechowanie XML,
   SHA-256, numeru KSeF, UPO; tryb offline24 jako zachowanie przy niedostępności (wysyłka do następnego dnia
   roboczego, monitor Latarni); certyfikat KSeF typu Authentication i typu Offline w sekretach.
3. **Model domeny:** Invoice (seria + kolejny numer, typ VAT/ZAL/ROZ/KOR/KOR_ZAL/KOR_ROZ, FP, metoda brutto),
   CorrectionInvoice odwołująca się do numeru KSeF, brak usuwania/anulowania po wysłaniu; kwoty w groszach
   (int) albo brick/money, zaokrąglenie wg art. 106e ust. 11 w jednym miejscu.
4. **B2C:** zdecydować (właściciel), czy faktury konsumenckie też wysyłać do KSeF (jedna ścieżka, przechowanie
   10 lat po stronie MF, kod QR) czy poza KSeF (PDF e-mailem, własna retencja). HIPOTEZA: jedna ścieżka przez KSeF
   jest prostsza.
5. **Kasa vs zwolnienie (właściciel + księgowa):** zależy od asortymentu (elektronika wyklucza poz. 41) i form
   płatności (pobranie). Jeśli kasa: NIP przed paragonem, faktury FP, przechowanie danych paragonu.
6. **Nowe zależności** (klient KSeF, PDF, QR, ewentualnie Node albo Gotenberg) wymagają zgody właściciela
   (zasada projektu); Gotenberg/Node oznacza zmianę compose i chartu.

---

## Lista źródeł

Oficjalne (MF, KAS, Dz.U., UE):

- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/podstawy-prawne-oraz-kluczowe-terminy/
- https://ksef.podatki.gov.pl/etapy-wdrozenia-ksef
- https://www.podatki.gov.pl/aktualnosci/ostatni-etap-wdrozenia-ksef-zmiany-od-1-stycznia-2027-r
- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryb-offline24/
- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryb-offline-niedostepnosc-ksef/
- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/tryby-szczegolne-wystawiania-faktur/
- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/awaria-calkowita
- https://ksef.podatki.gov.pl/ksef-news/tryb-offline-i-kody-qr/
- https://ksef.podatki.gov.pl/ksef-news/wystawianie-i-otrzymywanie-faktur/
- https://ksef.podatki.gov.pl/informacje-ogolne-ksef-20/struktura-logiczna-fa-3/
- http://crd.gov.pl/wzor/2025/06/25/13775/schemat.xsd
- https://ksef.podatki.gov.pl/media/0ivha0ua/broszura-informacyjna-dotyczaca-struktury-logicznej-fa-3.pdf
- https://ksef.podatki.gov.pl/media/itgkjatt/projektowane-zmiany-w-fa-3-w-porownaniu-do-fa-2-v06-05-2025.pdf
- https://ksef.podatki.gov.pl/pytania-i-odpowiedzi-ksef-20
- https://ksef.podatki.gov.pl/media/3szp43d2/ksef-szkolenie-dla-branzy-franczyzobiorcy-ias-warszawa.pdf
- https://ksef.podatki.gov.pl/komunikaty-techniczne/dostosowanie-limitow-api-ksef-20-do-indywidualnych-potrzeb-komunikat-dla-integratorow/
- https://github.com/CIRFMF/ksef-api (dawniej ksef-docs): README, uwierzytelnianie.md, sesja-interaktywna.md,
  sesja-wsadowa.md, kody-qr.md, srodowiska.md, limity/limity.md, limity/limity-api.md, faktury/numer-ksef.md,
  offline/korekta-techniczna.md, api-changelog.md
- https://github.com/CIRFMF/ksef-latarnia
- https://github.com/CIRFMF/ksef-client-csharp, https://github.com/CIRFMF/ksef-client-java,
  https://github.com/CIRFMF/ksef-pdf-generator
- https://eli.gov.pl/eli/DU/2026/1263/ogl (tekst jednolity ustawy o VAT, 2026)
- https://eli.gov.pl/eli/DU/2025/775 (tekst jednolity ustawy o VAT, 2025)
- https://eli.gov.pl/api/acts/DU/2024/1902/text.html (zwolnienia z kas), https://eli.gov.pl/eli/DU/2026/420/ogl
- https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU19971370926 (Ordynacja podatkowa)
- https://api.sejm.gov.pl/sejm/term10/interpellations/17096/body
- https://www.gov.pl/web/kas/api-wykazu-podatnikow-vat.
- https://eur-lex.europa.eu/eli/reg/2016/679/oj (RODO)
- https://europa.eu/youreurope/vies_en

Wtórne (komentarze, media, dostawcy):

- https://www.infor.pl/akt-prawny/DZU.2025.167.0000775,ustawa-o-podatku-od-towarow-i-uslug.html (tekst ustawy)
- https://kpmg.com/pl/pl/wiedza/podatki/alert-podatkowy-przedluzenie-odroczenia-kar-za-bledy-w-stosowaniu-ksef-do-konca-2027-r.html
- https://www.podatki.biz/artykuly/zakonczylo-sie-69-posiedzenie-senatu-przyjeto-m-in-ustawe-odraczajaca-kary-za-bledy-w-ksef_16_64588.htm
- https://www.tvp.info/96345774/sejm-uchwalil-ustawe-odraczajaca-do-konca-2027-r-kary-za-bledy-w-ksef
- https://ksiegowosc.infor.pl/podatki/vat/faktura/7529636,faktury-dla-konsumentow-w-2026-r-czy-mozna-wystawiac-w-ksef-jak-przekazac-nabywcy.html
- https://ksiegowosc.infor.pl/podatki/vat/jpk-vat/7554826,skarbowka-wyjasnia-jak-ujac-w-ewidencji-vat-jpk-vat-z-deklaracja-fakture-do-paragonu-wystawiona-w-ksef-na-zadanie-konsumenta-albo-rolnika-ryczaltowego.html
- https://jpk.info.pl/faktury/e-faktura-ustrukturyzowana-ksef/paragon-nip/
- https://ksiegowosc.infor.pl/wiadomosci/5658241,KSeF-przechowa-faktury-przez-10-lat.html
- https://www.prawo.pl/podatki/jak-skorygowac-faktury-in-minus-z-ksef,531766.html
- https://www.fakturaxl.pl/ksef-zmiany-w-wystawianiu-faktur-korygujacych
- https://www.ifirma.pl/kasa-fiskalna/platnosc-przelewem-a-zwolnienie-z-kasy-fiskalnej/
- https://poradnikprzedsiebiorcy.pl/-czy-platnosc-przez-payu-zwalnia-z-kasy-fiskalnej
- https://pro.rp.pl/podatki/art3350971-vat-forma-zaplaty-pozwoli-sklepom-internetowym-uniknac-kasy-fiskalnej
- https://www.podatki.biz/artykuly/stawka-vat-dla-kosztow-przesylki_4_54528.htm
- https://ksiegowosc.infor.pl/podatki/vat/stawki-vat/753371,Koszty-wysylki-towarow-stawka-VAT.html
- https://www.ifirma.pl/blog/jak-najkorzystniej-rozliczyc-koszty-wysylki-towaru/
- https://pl.wikipedia.org/wiki/Numer_identyfikacji_podatkowej
- https://packagist.org/search.json?q=ksef; https://github.com/N1ebieski/ksef-php-client;
  https://github.com/N1ebieski/ksef-pdf-generator; https://github.com/tommekk83/ksef-api-v2;
  https://github.com/tommekk83/ksef-fa3; https://github.com/b44x/ksef-php; https://github.com/nozugroup/ksef-client-php
- https://packagist.org/packages/dompdf/dompdf, https://packagist.org/packages/mpdf/mpdf,
  https://packagist.org/packages/tecnickcom/tcpdf, https://packagist.org/packages/gotenberg/gotenberg-php,
  https://packagist.org/packages/endroid/qr-code, https://packagist.org/packages/chillerlan/php-qrcode
- https://packagist.org/packages/rocketfellows/vies-vat-validation-php-sdk-rest
- https://github.com/fakturownia/API, https://github.com/fakturownia/API/blob/master/KSeF.md, https://fakturownia.pl/cennik
- https://www.infakt.pl/developers/
- https://pomoc.wfirma.pl/-api-interfejs-dla-programistow,
  https://pomoc.wfirma.pl/-jak-rozwiazac-problemy-z-integracja-ksef-w-systemie-wfirma-pl
- https://www.ifirma.pl/ksef/, https://www.ifirma.pl/ecommerce/integracje/api-dla-e-commerce/
- https://pomoc.comarch.pl/optima/pl/2026_5/index.php/dokumentacja/krajowy-system-e-faktur-ksef/,
  https://pomoc.comarch.pl/xl/index.php/dokumentacja/xl185-krajowy-system-e-faktur-ksef-eksport/
- https://kluczesoft.pl/pomoc/poradnik/ksef-subiekt
- https://enova.pl/content/uploads/2024/02/ksef-qa-pytania-i-kategorie-prawne-enova365-wersja-do-internetu.pdf
- https://symfonia.pl/oprogramowanie/ksef/
