# KASA-FIXES: odroczone uwagi kasy i koszyka

Mały epik ze zgłoszeń #865, #887, #898, #899, #902, #910. Zakres: sklep (koszyk, kasa) i test współbieżności API.
Poza zakresem: nagłówek sklepu (sesja naprawy #1397), Elasticsearch, panel, limit BFF → API (PR #1398, OPS-GUARDS).
Ceny, sumy i wynik zamówienia liczy wyłącznie API; wygląd według Framo Megastore 1.

Stan sprawdzony na `origin/develop` `bebe0cac6` (2026-12-12), w kodzie; pozycje UX oznaczone „do odtworzenia”
sprawdza się na stosie na początku etapu 2, a pozycja, której nie da się odtworzyć, wypada z powodem w opisie PR.

## Pozycje

| Nr | Pozycja | Stan na develop | Decyzja |
|----|---------|-----------------|---------|
| K1 | #865a: żądania przeglądarki → BFF bez limitu czasu | `placeOrder` i zapisy koszyka (`src/api/client.ts`, `fetch("/api/...")`) bez `signal`. #1398 ogranicza tylko BFF → API (15 s, 503), więc zawieszone połączenie przeglądarka → BFF (sieć, ingress) dalej blokuje ekran | **Robimy.** Jeden wspólny limit przeglądarki (np. 20 s, powyżej limitu BFF) w helperze żądań koszyka i kasy; przekroczenie = wynik niepewny: kasa używa istniejącej ścieżki ponowienia z tym samym `Idempotency-Key` i nie twierdzi, że zamówienie nie powstało; koszyk zwalnia kolejkę zapisów i blokadę Web Locks, pokazuje komunikat w istniejącym regionie statusu i odczytuje koszyk od nowa. Pola nie tracą wartości. Nie dublujemy #1398 |
| K2 | #865b: linki wyjścia z kasy aktywne w trakcie składania | Linki „Zaloguj się”, „Wróć do koszyka”, „Przejdź do koszyka” (`CheckoutPage.tsx` ok. 1147–1362) nie zależą od `submitting` | **Robimy:** w trakcie składania linki kasy są nieaktywne (`aria-disabled`, bez nawigacji) tym samym mechanizmem co pola. Nagłówek bez zmian (inna sesja; zamówienie i tak widać w potwierdzeniu i historii) |
| K3 | #887: odpowiedź usunięcia przesuwa wiersze pod kursorem, „Usuń” trafia w inną pozycję | Bez zmian od zgłoszenia (`CartPage.tsx` stosuje odpowiedź od razu) | **Robimy wariant najprostszy:** usunięta pozycja zachowuje miejsce w liście (wiersz-zaślepka „Usunięto …”) do końca serii usunięć (brak kolejnego zapisu w kolejce), potem lista się zwija. Bez „Cofnij” (nowa funkcja). Test E2E sondą z #882 sprawdza, że trafia właściwa pozycja |
| K4 | #898: stan próby zamówienia jako jeden jawny stan | `CheckoutPage.tsx` urósł do 1952 linii, nadal `running` (ref), `submitting`, `readingAccount`, `codeBusy`, `pending`; brak `useReducer` | **Robimy** wydzielenie hooka próby zamówienia z jawnymi stanami (`idle`, `placing`, `reading-changes`, `reading-buyer`, `stale`), bez zmiany zachowania; naprawia okno „klik między odpowiedzią a renderem” (QA F6). Kryterium: istniejące testy kasy przechodzą bez zmiany asercji. Największe ryzyko epiku, dlatego `verifier` |
| K5 | #899: testy współbieżności wykonują jedną gałąź wyniku | `PlaceOrderConcurrencyTest.php`: O5, O8–O10, O12 nadal bez wymuszenia kolejności (`ROUNDS = 5`) | **Robimy:** kolejność wymuszona blokadą wiersza koszyka z połączenia kontrolnego, każdy scenariusz ma rundy obu gałęzi i test to sprawdza. Tylko testy API |
| K6 | #902.1: wygasła sesja pokazuje całą kasę z aktywnym przyciskiem | `showExpired` ustawia tylko komunikat | **Robimy:** po 401 kasa pokazuje sam komunikat z linkiem logowania, bez formularza i przycisku |
| K7 | #902.2: lista zmian po 409 jednej wagi, teksty inne niż w podsumowaniu | Do odtworzenia | **Robimy:** zmiany produktów oddzielone od pozycji podsumowania, te same teksty co podsumowanie („Darmowa”) |
| K8 | #902.3: podsumowanie po nieudanym odczycie bez oznaczenia nieaktualności; „Spróbuj ponownie” nie wskazuje przycisku | Częściowo: `CODE_NOT_REMOVED` wskazuje przycisk; ogólny odczyt do odtworzenia | **Robimy** oznaczenie nieaktualnego podsumowania i tekst wskazujący przycisk, tam gdzie go brak |
| K9 | #902.4: „kwota się zmieniła” bez różnicy | Do odtworzenia | **Robimy:** gdy stan wrócił do pokazanego, komunikat mówi, że podsumowanie odświeżono bez zmian |
| K10 | #902.5: zmiana tekstu niepewnego wyniku w `role="note"` bez ogłoszenia | Do odtworzenia (obecnie `Alert` ma `role="alert"`, regiony `role="status"`) | **Robimy,** jeśli się odtworzy: zmiana trafia do regionu `aria-live` |
| K11 | #902.6: koszyk po zamówieniu z innej karty kończy się „Pozycja została już usunięta” | `LINE_GONE` bez wariantu zamówienia | **Robimy:** pusty koszyk po zamówieniu z innej karty mówi, że zamówienie złożono, z linkiem do historii lub potwierdzenia, jeśli BFF to wie (znacznik kupującego); inaczej tylko neutralny komunikat o pustym koszyku |
| K12 | #902.7: ostrzeżenie o niepewnej próbie zostaje po próbie, która nic nie złożyła | Do odtworzenia; 503 z limitu #1398 też jest niepewne, więc ostrzeżenie zostaje słusznie, dopóki ponowienie z tym samym kluczem nie da odpowiedzi | **Robimy tylko część:** ostrzeżenie znika po ponowieniu, które dało rozstrzygającą odpowiedź API. 503 bez odpowiedzi API dalej jest niepewne (nie wiadomo, czy złożyło) |
| K13 | #910.1: brak trzech przypadków strażnika ostrzeżenia | `aboveTheForm` już nie istnieje, logika w komponencie | **Robimy** te trzy przypadki jako testy Vitest po K4 (na nowym hooku) |
| K14 | #910.2: „Nie udało się złożyć zamówienia” dla odrzuceń bez `detail` | `SUBMIT_FAILED` nadal (`CheckoutPage.tsx:128`, 785–1074) | **Robimy:** nieznana odpowiedź 4xx bez `detail` traktowana jak wynik niepewny (ponowienie z tym samym kluczem), nie „nie udało się” |
| — | #910.3: test dymny drukuje 200 znaków koszyka | **Już naprawione:** `infra/k8s/smoke/checks.py` nie odpytuje koszyka | Zamykamy z dowodem |
| — | #910.4: dodatkowy odczyt Redisa w `GET /auth/session` | Zgłoszenie samo mówi „bez działania do pomiaru” | **Wycinamy:** pomiar obciążenia nie jest w tym epiku (PERF wstrzymany) |

## Weryfikacja (etap 2)

Testy sklepu (Vitest) i API (integracyjne Ordering dla K5), `make check`, pełne e2e `STORE_MODE=production` po
odtworzeniu kontenera `store`, sprawdzenie na stosie (skill `qa`: 375 px, klawiatura, `aria-live`, zawieszone żądanie
dla K1, sonda przeplotu dla K3), `/code-review medium` w niezależnym subagencie, `verifier` (zamówienia: K1, K4, K14).
