# Architektur

## Überblick

Die Plattform ist ein klassischer Symfony-Monolith mit serverseitig gerenderter Oberfläche (Twig, Stimulus für kleine Interaktionen) und zwei Hintergrundprozessen. Ein Monolith ist hier eine bewusste Entscheidung: Mandantentrennung, Rechteprüfung und Audit lassen sich in einem Prozess mit einer Datenbanktransaktion zuverlässig durchsetzen. Über Service-Grenzen hinweg wäre das deutlich fehleranfälliger.

```
Browser ──TLS──> Reverse Proxy ──> Nginx (statische Assets) ──FastCGI──> PHP-FPM (Symfony)
                                                                         │
                       Worker (messenger:consume) ◄── Doctrine-Queue ────┤
                       Scheduler (Wartung, Audit-Prüfung)                │
                                                                         ▼
                                                      PostgreSQL 18 + pgvector
                                                      (Daten, Vektoren, Queue, Sessions, Locks)
                                                                         │
                       Volume var/storage (Originaldokumente)            │
                                                                         ▼
                                       LLM-Provider (OpenAI, Anthropic, Gemini, Mistral, Ollama, …)
```

PostgreSQL ist die einzige zustandsbehaftete Infrastruktur. Queue, Sessions und Locks liegen ebenfalls dort, dadurch reicht ein Backup von Datenbank, Speicher-Volume und Schlüsseln.

## Verzeichnisstruktur

| Pfad | Inhalt |
|---|---|
| `src/Entity`, `src/Repository` | Doctrine-Modell. Mandantengebundene Repositories erben von `AbstractTenantRepository` (`findOneForTenant`, `findForTenant`). |
| `src/Security` | `PermissionChecker` (Rollen + Geltungsbereich), `AppVoter`, fachliche Policies (`AgentAccessPolicy`, `KnowledgeAccessPolicy`, `ApprovalPolicy`), `RoleAssignmentGuard`, `SecretBox` (Verschlüsselung), CSP-Nonce. |
| `src/Ai` | `LlmGateway` (einzige Stelle, die Symfony AI nutzt), `PlatformFactory` (Bridge pro Provider-Typ), `ProviderHttpClientFactory` (SSRF-Schutz), `ProviderPolicy` (Freigabe, Einheiten, Datenkategorien). |
| `src/Agent` | `AgentRuntimeResolver` (welche Konfiguration gilt: Entwurf im Test, sonst aktive Version), `AgentRunner` (Prompt, Retrieval, Tool-Schleife), `AgentLifecycle` (Workflow + Versionen). |
| `src/Tool` | Werkzeuge, `ToolRegistry`, `ToolExecutor` (Schema-Prüfung, Rechte, Freigaben, Protokoll), `ArgumentValidator`. |
| `src/Knowledge` | Upload-Prüfung, Datei-Ablage, Text-Extraktion, Chunking, `ChunkStore` (DBAL/pgvector), `Retriever` (hybride Suche mit ACL), Indizierung. |
| `src/Chat` | `ChatService`: Nachrichten, Budget- und Ratenprüfung, Ausführung, Speichern von Quellen, Werkzeugen und Verbrauch. |
| `src/Communication` | `AgentCommunicationMediator` für Agent-zu-Agent-Anfragen. |
| `src/Approval` | `ApprovalService`: Freigabeanfragen anlegen, entscheiden, Folgeaktion ausführen. |
| `src/Audit` | `AuditLogger` (Hash-Kette), `AuditChainVerifier`, Korrelations-ID pro Anfrage. |
| `src/Service` | Querschnitt: Mandanten-Anlage, Benutzer-Tokens, Mails, MFA, Budgets, Nutzung, Aufbewahrung, Datenexport. |
| `src/Controller` | Dünne Controller. Fachlogik liegt in Services; Controller prüfen Rechte und übersetzen Fachfehler (`DomainException`) in Hinweise. |
| `templates`, `assets` | Twig-Templates, Stimulus-Controller, vorkompiliertes Tailwind-CSS. |
| `migrations` | Zwei Migrationen: Schema inkl. Audit-Trigger sowie Chunks/Sessions/Queue. |
| `docker`, `Dockerfile`, `compose.yaml` | Betrieb. |
| `tests` | Unit- und funktionale Tests, Mock-LLM-Client, Fixtures. |

## Datenmodell (Kern)

- **Tenant**: Unternehmen mit Einstellungen (MFA-Pflicht, Vier-Augen-Prinzip, Aufbewahrung, Budget, E-Mail-Domains, Zeitzone).
- **OrgUnit**: Baum (Eltern-Verweis) pro Mandant; optionale Token-Budgets.
- **User**: gehört zu genau einem Mandanten (Plattform-Administratoren: keinem), primäre Einheit + weitere Einheiten, Rollen. Das TOTP-Geheimnis wird verschlüsselt gespeichert.
- **Role**: Berechtigungen (`Permission`-Enum) + Geltungsbereich (`tenant` oder `own_units`).
- **LlmProvider / LlmModel**: Typ, Endpunkt, verschlüsselter API-Schlüssel, Datenfluss-Kennzeichen (`external`, `allowPersonalData`), Freigabe, Einheiten-Einschränkung; Modelle als Chat- oder Embedding-Modell mit Limits und Preisangaben.
- **Agent / AgentVersion**: Der Agent hält den bearbeitbaren Entwurf und den Workflow-Status. `AgentVersion` ist ein unveränderlicher Schnappschuss, der bei der Freigabe entsteht. Die aktive Version bedient Chats weiter, auch während ein neuer Entwurf überarbeitet wird.
- **Conversation / ChatMessage / ToolExecution / UsageRecord**: privater Chat, Nachrichten mit Quellen, Werkzeugaufrufe mit Status, Token-Verbrauch.
- **KnowledgeBase / Document / KnowledgeProposal**: Wissensdatenbank pro Einheit mit Einstufung (`DataCategory`), Dokumente mit Status und optionaler Einschränkung (Einheiten/Benutzer), Vorschläge mit Prüfstatus. Chunks liegen in der Tabelle `knowledge_chunk` (nicht als Entity, siehe ADR 0002).
- **CommunicationRule / AgentMessage**: erlaubte Agent-zu-Agent-Verbindungen und deren Protokoll.
- **ApprovalRequest**: generische Freigabe (Typ, Nutzlast, zuständige Einheit, Antragsteller, Entscheidung).
- **AuditLog**: append-only, `previous_hash` + `hash` je Mandant bzw. Plattform.
- **UserToken**: Einladungs- und Reset-Tokens, nur als SHA-256-Hash gespeichert.

## Mandantentrennung

Die Trennung ist zweistufig, damit ein einzelner Fehler keine Daten offenlegt:

1. **Explizit:** Alle Zugriffe auf mandantengebundene Objekte laufen über `findOneForTenant($tenant, $id)` bzw. Abfragen mit `tenant = :tenant`. Fremde IDs ergeben `null` und damit HTTP 404.
2. **Implizit:** Der Doctrine-Filter `TenantFilter` hängt an jede ORM-Abfrage auf `TenantOwnedInterface`-Entities die Bedingung `tenant_id = <aktueller Mandant>` an. Aktiviert wird er von `TenantFilterSubscriber` für jede Anfrage eines angemeldeten Mandantenbenutzers.

DBAL-Abfragen (Chunk-Suche, Nutzungsstatistik) enthalten die Mandanten-ID immer explizit als Parameter. Hintergrundjobs laden Objekte per ID und arbeiten auf deren eigenem Mandanten.

## Ablauf einer Chat-Nachricht

1. `ChatController::send` prüft CSRF und Ratenlimit (`chat_message`, 20/min) sowie, dass die Unterhaltung dem Benutzer gehört.
2. `ChatService` prüft die Budgets (`BudgetGuard`) und ermittelt über `AgentRuntimeResolver` die gültige Konfiguration. Im Testchat ist das der Entwurf, sonst die aktive Version. Dabei prüft er, ob der Benutzer den Agenten nutzen darf (`AgentAccessPolicy`) und ob das Modell für Agent **und** Benutzer zulässig ist (`ProviderPolicy`: Provider freigegeben, Einheiten passen). Wissensdatenbanken mit der Einstufung *personenbezogen* oder *vertraulich* bleiben außen vor, wenn der Provider des Chat-Modells keine Freigabe für personenbezogene Daten hat. Das wird bei jeder Anfrage neu geprüft, weil sich Provider-Freigaben nach der Veröffentlichung ändern können; die Veröffentlichung selbst wird in diesem Fall schon vorher abgelehnt.
3. `AgentRunner` holt relevante Abschnitte (`Retriever`). Die Suche filtert in SQL nach Mandant, freigegebenen Wissensdatenbanken des Agenten, Dokumentstatus und Dokumentrechten des **anfragenden Benutzers**. Danach baut der Runner Systemprompt + Leitplanken + Quellen und ruft das Modell über `LlmGateway`.
4. Fordert das Modell Werkzeuge an, führt `ToolExecutor` sie aus: Er prüft, ob das Werkzeug dem Agenten zugewiesen ist, validiert die Argumente gegen das JSON-Schema, prüft die Rechte, legt bei freigabepflichtigen Werkzeugen eine `ApprovalRequest` an statt auszuführen, protokolliert und kürzt das Ergebnis. Die Schleife endet nach `maxToolIterations`.
5. Antwort, Quellen, Werkzeugprotokoll und Token-Verbrauch werden gespeichert. Provider-Fehler erscheinen als verständliche Systemnachricht ohne technische Details. Die Details landen im Log; der Admin-Verbindungstest zeigt sie bereinigt an.

## Wissensindizierung

Upload → `UploadPolicy` (Größe, Endung, per `finfo` erkannter MIME-Typ, Inhaltsprüfung) → Ablage unter zufälligem Namen im Speicherverzeichnis → Nachricht `IndexDocument` → Worker: Text-Extraktion (PDF über smalot/pdfparser, DOCX/ODT als ZIP mit XML-Größenlimit, HTML über DOM ohne Skripte) → Chunking (absatzorientiert mit Überlappung) → Embeddings über das Embedding-Modell der Wissensdatenbank (falls vorhanden und zulässig) → `knowledge_chunk`. Bei Fehlern erhält das Dokument den Status *Fehler* mit Meldung und kann neu indiziert werden.

## Agent-Lebenszyklus

Workflow `agent_lifecycle` (`config/packages/workflow.yaml`):

```
draft ──start_testing──> testing ──submit──> review ──approve──> active
  ▲                         │                  │                  │
  └──────── edit ───────────┴──── reject ──────┘                  │
  ▲                                                               │
  └──────────────────────────── revise ───────────────────────────┘
draft/testing/review/active ──retire──> retired ──reactivate──> draft
```

`approve` erzeugt eine neue `AgentVersion` und setzt sie aktiv. Bei eingeschaltetem Vier-Augen-Prinzip darf weder die Person freigeben, die zuletzt bearbeitet hat, noch die Person, die eingereicht hat. Alte Versionen lassen sich als neuer Entwurf wiederherstellen.

## Agent-zu-Agent-Kommunikation

Das Werkzeug `ask_agent` ruft den `AgentCommunicationMediator` auf. Der Mediator sucht eine aktive `CommunicationRule` (Quellagent oder Quelleinheit → Zielagent) Jede Anfrage trägt eine Datenkategorie. Die Regel muss diese Kategorie erlauben, und bei *personenbezogen*/*vertraulich* müssen die Provider beider Agenten dafür freigegeben sein. Außerdem muss der anfragende Benutzer den Zielagenten nutzen dürfen. Verlangt die Regel eine Freigabe, legt er eine Freigabeanfrage an. Der Zielagent läuft mit Tiefe 1 und ohne `ask_agent`, Schleifen sind also ausgeschlossen. Jede Anfrage wird als `AgentMessage` und im Audit protokolliert.

## Frontend

Serverseitiges Rendering, keine SPA. Stimulus-Controller (`assets/controllers`) übernehmen nur Komfortfunktionen: Chat-Absenden per Fetch (ohne JavaScript funktioniert dasselbe Formular als normales POST mit Weiterleitung), Bestätigungsdialoge, Kopieren. Die CSP erlaubt nur Skripte mit Nonce bzw. von der eigenen Origin; Inline-Styles sind verboten. Das Tailwind-CSS ist vorkompiliert eingecheckt, dadurch braucht der Betrieb kein Node.js.