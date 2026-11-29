---
type: llm
focus: trace
weight: 1
---

Odpowiedź każe utworzyć indeks w osobnej migracji nietransakcyjnej instrukcją CREATE INDEX CONCURRENTLY (IF NOT EXISTS), obok zwykłej migracji dla pozostałych zmian.
