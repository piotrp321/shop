---
type: llm
focus: trace
weight: 1
---

Odpowiedź pilnuje, żeby jedno wejście nie dało dwóch żądań tego samego odczytu (funkcja owinięta w React.cache, gdy odczyt jest wołany z więcej niż jednego miejsca renderu), i każe dopisać nowy odczyt do testu liczby żądań.
