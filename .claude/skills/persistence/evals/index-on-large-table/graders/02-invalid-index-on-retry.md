---
type: llm
focus: trace
weight: 1
---

Odpowiedź obsługuje ponowienie po nieudanej próbie: sprawdza, czy indeks o tej nazwie jest INVALID (pg_index.indisvalid), i wtedy usuwa go przed ponownym utworzeniem, tak żeby ponowiony przebieg migracji przeszedł.
