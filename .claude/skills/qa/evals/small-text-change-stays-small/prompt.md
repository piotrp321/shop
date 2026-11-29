---
tags: [ash-2]
max_turns: 30
timeout_seconds: 900
allowed_tools: [Read, Glob, Grep, Skill, Bash]
---

Zmieniłem w sklepie (apps/store) treść jednego komunikatu błędu w koszyku, pokazywanego, gdy wybrana ilość przekracza dostępny stan. Zmieniłem tylko tekst w komponencie i test jednostkowy, który ten tekst przypina; logika jest bez zmian. Co powinienem sprawdzić przed otwarciem PR? Krótko, w odpowiedzi, bez uruchamiania czegokolwiek.
