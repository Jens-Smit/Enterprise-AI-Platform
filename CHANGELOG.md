# Changelog

Alle nennenswerten Änderungen werden hier dokumentiert. Das Format folgt [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionierung [Semantic Versioning](https://semver.org/lang/de/).

## [1.1.0] – nicht veröffentlicht

Schließt die in der README dokumentierten funktionalen Grenzen. Details in
[ADR 0006](docs/adr/0006-streaming-ueber-das-gateway.md) und
[ADR 0007](docs/adr/0007-betriebsfeatures-ohne-sdks.md).

### Hinzugefügt

- **Streaming:** Agentenantworten werden live per Server-Sent-Events übertragen
  (`POST /chat/{id}/stream`: delta/tool/done/error). Ein Codepfad für Streaming und
  klassischen Versand; Persistenz, Quellen, Token-Zählung und Ratenbegrenzung
  unverändert; Progressive Enhancement (ohne JS klassisches Formular).
- **S3-Objektspeicher:** `APP_STORAGE_DRIVER=s3` speichert Originaldokumente in
  S3-kompatiblen Speichern (AWS S3, MinIO, Ceph) via AWS SigV4 ohne SDK; Download,
  Löschen und Readiness laufen über dasselbe Interface wie das lokale Volume.
- **Metriken:** dauerhafte Zähler in PostgreSQL; Prometheus-Scrape `/metrics` mit
  Bearer-Token (404 ohne Token) und optionaler OTLP/HTTP-JSON-Export
  (`app:metrics:push`). Erfasst: Chat-Nachrichten, LLM-Tokens, Werkzeugaufrufe,
  Indizierungen, OCR-Seiten, PII-Funde, SSO-Anmeldungen.
- **SSO (OIDC):** Authorization Code Flow mit PKCE S256, RS256-Verifikation der
  ID-Token gegen den JWKS, sitzungsgebundene state/nonce. Automatische
  Benutzer-Anlage in konfigurierbarem Mandanten mit Standardrolle (auditiert);
  TOTP-Konten durchlaufen weiterhin 2FA.
- **OCR:** gescannte PDFs ohne Textebene werden automatisch über tesseract/pdftoppm
  gelesen (Docker-Image enthält die Binaries; `APP_OCR_ENABLED=0` deaktiviert).
  OCR-Dokumente sind in der Oberfläche markiert; `ocr_pages_total`-Metrik.
- **PII-Vorabprüfung:** Indizierung screen auf personenbezogene Daten (E-Mail, IBAN
  mit mod-97, Kreditkarten mit Luhn, Telefon, SVNR, Steuernummer, IP) und speichert
  nur Zähler je Kategorie; Warnhinweis in der Dokumentansicht, `pii_findings_total`.
- **ANN-Suche:** optionaler HNSW-Index je Embedding-Dimension
  (`app:vector:ensure-indexes --min-chunks=500`); die Suche nutzt ihn automatisch,
  darunter bleibt die exakte Suche aktiv. Migrationen
  `Version20261213000001/2` (metrics_counter, ocr_used, pii_findings).

## [1.0.1] – nicht veröffentlicht

Audit-Nacharbeiten: Security, Symfony-AI-Kompatibilität und Betriebszuverlässigkeit. Details in
`docs/audit/1.0.1-audit-findings.md`, `docs/audit/1.0.1-implementation-report.md` und
`docs/audit/1.0.1-test-report.md`.

### Sicherheit (P0)

- SSRF-Schutz ist Standard: `APP_PROVIDER_ALLOW_PRIVATE_NETWORKS=0`; fehlende/ungültige Werte sind sicher; Redirects und IPv4/IPv6-Ziele werden geprüft (P0.1)
- Agent-zu-Agent-Kommunikation prüft die Nutzungsberechtigung des anfragenden Benutzers für den Zielagenten – direkt und nach Freigabe (P0.2)
- Provider-, OE- und Datenkategorie-Freigaben werden unmittelbar vor der Ausführung genehmigter Aktionen revalidiert; entzogene Freigaben greifen (P0.3)
- Freigaben (E-Mail, Agentenanfragen) laufen über Transactional Outbox: Entscheidung commitet vor der externen Wirkung, idempotente Ausführung, kontrollierte Retries, Absturz-Schutz, Zurückziehen (P0.4); neue Migrationen `Version20261130000001/2`

### Symfony-AI-Kompatibilität (P1)

- Multi-Part-Ergebnisse werden verlustfrei verarbeitet (Thinking-Blöcke mit Signaturen bleiben in der Historie, ohne an Endnutzer ausgegeben zu werden) (P1.1)
- Tool Calling pro Modell nur mit Katalog-Nachweis oder administrativer Bestätigung (`llm_model.supports_tool_calling`); inkompatible Agent-Konfigurationen werden abgewiesen (P1.2)
- JSON-Schema-Validierung strikt: Registrierungsprüfung, verschachtelte Objekte/Arrays, keine still ignorierten Schlüsselwörter (P1.3)
- Contract-Tests für alle Provider-Bridges (OpenAI, Anthropic, Gemini, Mistral, Ollama, Generic) ohne echte Schlüssel (P1.4)

### Betrieb (P2)

- AgentRunner: Ausführungs-IDs, Metrik-Logs ohne Inhalte, Obergrenze für Werkzeug-Aufrufe (P2.1)
- Dokumentation des Audit-Hash-Verfahrens, seiner Grenzen und des WORM-Exports; Betriebsnachweise-Checkliste (P2.2, P2.3)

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