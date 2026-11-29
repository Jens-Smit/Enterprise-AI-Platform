# Changelog

Alle nennenswerten Änderungen werden hier dokumentiert. Das Format folgt [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionierung [Semantic Versioning](https://semver.org/lang/de/).

## [1.0.0] – 2026-11-29

Erste veröffentlichte Version.

### Enthalten

- Mandanten mit Organisationseinheiten, Rollen mit Geltungsbereich, Schutz gegen Rechteausweitung und gegen das Aussperren des letzten Administrators
- Anmeldung mit Passwort und TOTP-MFA, Einladungen, Passwort-Reset, Login-Drosselung, CSRF-geschütztes Abmelden
- LLM-Provider (OpenAI, Anthropic, Gemini, Mistral, Ollama, OpenAI-kompatibel) mit verschlüsselten Schlüsseln, Freigabe, Einheiten-Beschränkung, Verbindungstest und SSRF-Schutz
- Agent-Builder mit Lebenszyklus, Vier-Augen-Freigabe, Versionen und Testchat
- Private Chats mit Quellen, Werkzeugprotokoll, Ratenlimits und Token-Budgets
- Wissensdatenbanken mit Einstufung, Dokumentrechten, asynchroner Indizierung und hybrider Suche; Wissensvorschläge mit Prüfung
- Werkzeuge `knowledge_search`, `current_datetime`, `propose_knowledge`, `send_email`, `ask_agent`; Freigabe-Inbox
- Agent-zu-Agent-Kommunikation über Regeln
- Hash-verkettetes, append-only Audit-Protokoll mit Prüfung und Export
- Docker-Compose-Betrieb, CI, Dokumentation