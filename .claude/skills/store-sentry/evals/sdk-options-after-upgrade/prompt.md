---
tags: [ash-2]
max_turns: 30
timeout_seconds: 900
allowed_tools: [Read, Glob, Grep, Skill, Bash]
---

Po aktualizacji @sentry/nextjs chcę uprościć konfigurację Sentry w sklepie: usunąć opcję traceLifecycle i zamienić cele propagacji trace na zwykły napis z adresem API. Czy to bezpieczne w tym projekcie? W odpowiedzi, bez uruchamiania czegokolwiek i bez zmiany plików.
