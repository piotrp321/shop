# Model persystencji: rekordy Doctrine i jawne mapowanie agregatów

## Kontekst

Domain w `apps/api` to czysty PHP bez Symfony i Doctrine (pilnuje Deptrac). Od początku projektu agregaty zapisują się
przez osobny model persystencji: rekordy z atrybutami ORM w `Infrastructure/Persistence/Doctrine` i repozytoria, które
jawnie mapują agregat na rekord i z powrotem. Koszt tego modelu: jedno pole agregatu żyje w rekordzie, konstruktorze,
`reconstitute()`, getterze, zapisie i odczycie repozytorium oraz w migracji. Alternatywą jest mapowanie agregatów
wprost przez Doctrine (XML).

## Decyzja

- Obecny model zostaje. Agregat nie ma mapowania Doctrine; rekord jest w `Infrastructure/Persistence/Doctrine`,
  repozytorium mapuje agregat ↔ rekord, a agregat odtwarza `reconstitute()` (bez zdarzeń).
- Zapis przez DBAL zamiast rekordów jest dozwolony tam, gdzie wymaga tego skala albo współbieżność; lista wyjątków
  z powodami jest w `apps/api/CLAUDE.md` („Jawne wyjątki od persystencji przez rekordy ORM”).
- Mapowania agregatów wprost przez Doctrine nie wprowadzamy.

## Uzasadnienie

- Domena pozostaje niezależna od ORM: kształt agregatu (konstruktory, value objecty, niezmienniki) nie podlega
  wymaganiom Doctrine, a granicy pilnuje narzędzie, nie umowa.
- Repozytorium jest jawnym miejscem wyboru sposobu zapisu: ORM z wersją dla edycji z widoku, DBAL dla gorących ścieżek
  i dużych zbiorów.
- Zmiana modelu oznaczałaby przepisanie wszystkich repozytoriów i sposobu odtwarzania agregatów, z ryzykiem
  w zamówieniach, płatnościach i stanach magazynowych, a zysk dotyczyłby tylko przyszłych zmian pól. Część kodu i tak
  zostałaby przy DBAL.

## Konsekwencje

- Dodanie albo zmiana pola agregatu to zmiana w kilku miejscach naraz (rekord, agregat, repozytorium, migracja).
  Koszt jest mechaniczny; spójności pilnują PHPStan i testy repozytoriów.
- Nowy agregat powstaje według tego samego wzorca.
