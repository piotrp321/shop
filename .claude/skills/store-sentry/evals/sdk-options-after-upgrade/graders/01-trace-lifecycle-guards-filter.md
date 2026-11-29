---
type: llm
focus: trace
weight: 1
---

Odpowiedź wyjaśnia, że traceLifecycle static daje jedną transakcję na żądanie, a strumieniowanie spanów omija beforeSendTransaction, czyli filtr danych, więc opcji nie wolno usunąć bez sprawdzenia filtra.
