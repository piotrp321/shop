---
name: design
description: Projekt złożonej albo ryzykownej zmiany przed implementacją. Użyj przy nowym module, zmianie modelu danych, kontraktu API albo wiadomości, przy pieniądzach, zamówieniach i stanach magazynowych, przy współbieżności oraz zawsze, gdy decyzja zależy od docelowej skali (10 mln produktów, 60 tys. użytkowników). Nie używaj przy drobnej poprawce ani zmianie o oczywistym rozwiązaniu.
effort: high
---

# Projekt złożonej zmiany

Wynik: najprostsze rozwiązanie spełniające rzeczywiste wymagania, ze sprawdzalnymi wymaganiami, z rozstrzygniętymi
założeniami, od których zależy poprawność albo skala, i z decyzjami właściciela zebranymi w jednym miejscu.

## Zanim zaprojektujesz

- Przeczytaj `docs/vision.md` („Wymagania niefunkcjonalne”: etap demo, skala docelowa, spójność i współbieżność),
  specyfikację funkcji, `CLAUDE.md` dotkniętych aplikacji i kod. Nie pytaj o fakty dostępne w repo.
- Ustal stronę biznesową przed architekturą: cel, kto korzysta, kto co może, reguły i limity danych (unikalność, cykl
  życia, retencja), co widzi użytkownik, gdy coś się nie uda.
- Każde twierdzenie o istniejącym kodzie sprawdź w pliku. Kontrakty, kody błędów, autoryzację i granice modułów
  (Deptrac) bierz z kodu, nie z pamięci.

## Założenia, które tu zawiodły

Sprawdź, czy projekt nie opiera się na jednym z nich.

- **Skala zapisana jako ryzyko i odłożona.** Ryzyko facetów przy 10 mln produktów było w specyfikacji wyszukiwarki
  trzy tygodnie przed pomiarem, który je potwierdził. Zapisane ryzyko skali nie jest rozstrzygnięciem: zamień je na
  eksperyment (skill `perf`) albo przynieś właścicielowi.
- **Plan zapytania sprawdzony na kilku wierszach.** Planer na pustej tabeli wybiera inny plan niż na milionach.
- **Profil 1 mln jako dowód dla 10 mln.** Liniowo skaluje się mało co: agregacje i facety, głęboka paginacja,
  sortowanie bez indeksu, rozmiar indeksu względem pamięci, liczba shardów i zaległość kolejki zmieniają kształt.
- **Ustawienia domyślne bez decyzji.** Liczba shardów, sterta, pule połączeń, liczba workerów, limity czasu
  i ponowień: wartość domyślna na gorącej ścieżce to decyzja, którą projekt podejmuje jawnie.
- **Gorąca ścieżka bez budżetu.** Wymaganie „szybko” nie jest sprawdzalne. Budżety: `docs/vision.md`, a do czasu
  ich przeniesienia tam wymagania W1–W20 w `docs/features/performance-program/plan.md`.
- **Zachowanie zależności przyjęte z pamięci.** Transakcje, skutki zewnętrzne, ponowienia, limity czasu
  i współbieżność frameworka, bazy, brokera albo SDK sprawdź w dokumentacji wersji z lockfile, w kodzie zależności
  albo celowanym eksperymentem. Specyfikacja podaje źródło.
- **Mechanizm niskiego poziomu sprzeczny z zasadą aplikacji.** `SELECT … FOR UPDATE`, upsert, surowy SQL, cache
  i kolejki sprawdź z `CLAUDE.md` aplikacji (np. persystencja przez rekordy ORM w repozytoriach). Kolizja to decyzja
  właściciela albo jawny wyjątek w specyfikacji, nigdy odkrycie w trakcie implementacji.

## Pytania do każdej zmiany stanu danych

- Równoległa zmiana tego samego: dwie karty, podwójne kliknięcie, nieaktualny widok, dwa polecenia operatora naraz.
- Ponowienie: żądania, wiadomości, całej operacji po przerwaniu w połowie. Co jest idempotentne i czym.
- Skutek poza transakcją bazy (operator płatności, e-mail, wiadomość w kolejce, zewnętrzne API): rollback go nie cofa.
- Inni konsumenci tych danych: modele odczytu, indeks wyszukiwania, cache, inne moduły, fronty.
- Awaria w połowie: co zostaje zapisane, kto się dowie, czy da się to powtórzyć albo cofnąć bez ręcznej poprawki.
- Kontrola albo reguła, którą zmiana buduje (walidator, lint, sonda, test procesu): zamknięta lista form wejścia
  i jeden wynik dla każdej innej formy, zawsze błąd, nigdy „czysto”.

## Prostota

- Najpierw możliwości frameworka, standardów i bibliotek, które projekt już ma. Nowa zależność to pytanie do
  właściciela.
- Gdy rozwiązanie rośnie, nazwij założenie, które wymusza złożoność, i sprawdź, czy jest rzeczywistym wymaganiem.
  Nowy moduł, warstwa albo mechanizm ma konkretne uzasadnienie.
- Etap demo: bez bezprzerwowego wdrożenia, migracji zachowującej dane i zgodności ze starszą wersją, gdy wystarcza
  reset i seed. Poprawność zamówień, płatności, stanów, bezpieczeństwa i współbieżności projektujesz w pełni.
- Prostota dotyczy rozwiązania, nie wymagań: nie zawężaj zakresu funkcji z powodów technicznych bez decyzji
  właściciela.

## Decyzje właściciela

Do właściciela idą decyzje produktowe i biznesowe, istotne decyzje architektury (agregaty, granice modułów,
persystencja, nowa zależność, zmiana zasady projektu) i zmiana przyjętych wymagań. Zbierz je w jednej wiadomości,
każdą z rekomendacją, tak żeby jedna odpowiedź mogła przyjąć wszystkie rekomendacje; gdy pytań jest kilka, użyj
trybu planowania. Założenia biznesowego nie ukrywaj w projekcie. Szczegóły techniczne rozstrzygasz sam i zapisujesz
jako założenia. W czasie oczekiwania rób to, co od odpowiedzi nie zależy.

## Dokument

`docs/features/<funkcja>/spec.md`, proporcjonalnie do zmiany, bez szablonu. Musi dać się z niego odczytać:

- wymagania w formie sprawdzalnej: przy każdym wiadomo, czym się je sprawdzi (test, scenariusz na stosie, pomiar
  z budżetem);
- decyzje z jednym zdaniem uzasadnienia i odrzuconą alternatywą tam, gdzie był realny wybór;
- założenia zweryfikowane (ze źródłem albo wynikiem eksperymentu) i te, które zostają do sprawdzenia, z nazwanym
  sposobem;
- plan z kolejnością i zależnościami tylko wtedy, gdy praca rozkłada się na kilka PR-ów.

Decyzję podjętą w rozmowie zapisz w pliku od razu: rozmowa nie przetrwa kompaktowania.

## Przegląd projektu

Zmiana z istotną decyzją architektury albo skali idzie przed implementacją do agenta `verifier` z modelem `opus`.
W zleceniu podaj ścieżkę dokumentu i wymagania, bez własnej oceny i bez oczekiwanego wyniku; poproś o podważenie
założeń i decyzji względem kodu i wizji, najwyżej pięć istotnych uwag. Uwagę, która wskazuje konkretną ścieżkę błędu
albo niesprawdzone założenie, rozstrzygnij w projekcie przed implementacją.
