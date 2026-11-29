# Enterprise AI Platform

Selbst gehostete, mandantenfähige KI-Plattform für Unternehmen: Agenten mit Freigabeprozess, private Chats, Wissensdatenbanken mit Dokumentrechten, kontrollierte Werkzeuge, Freigaben nach dem Vier-Augen-Prinzip und ein manipulationssicheres Audit-Protokoll. Die Plattform betreibt keine eigenen Modelle. Sie bindet die LLM-Provider an, die Sie selbst konfigurieren (OpenAI, Anthropic, Google Gemini, Mistral, Ollama, OpenAI-kompatible Endpunkte wie vLLM oder LM Studio).

- **Stack:** PHP 8.3–8.5 (Docker-Image: 8.5), Symfony 7.4 LTS, Symfony AI 0.15, PostgreSQL 18 mit pgvector, Doctrine ORM, Messenger, Workflow, Twig, Tailwind CSS, Stimulus, AssetMapper (kein Node.js zur Laufzeit)
- **Lizenz:** Apache-2.0 (siehe [LICENSE](LICENSE))
- **Sprache der Oberfläche:** Deutsch

## Inhalt

1. [Funktionsumfang](#funktionsumfang)
2. [Schnellstart mit Docker](#schnellstart-mit-docker)
3. [Erste Anmeldung und Einrichtung](#erste-anmeldung-und-einrichtung)
4. [Lokale Entwicklung ohne Docker](#lokale-entwicklung-ohne-docker)
5. [Tests und Qualitätssicherung](#tests-und-qualitätssicherung)
6. [Konfiguration](#konfiguration)
7. [Konsolenbefehle](#konsolenbefehle)
8. [Bekannte Grenzen](#bekannte-grenzen)
9. [Weitere Dokumentation](#weitere-dokumentation)

## Funktionsumfang

| Bereich | Umsetzung |
|---|---|
| Mandanten | Unternehmen sind vollständig getrennt (Doctrine-SQL-Filter + mandantengebundene Repository-Abfragen; fremde IDs liefern 404). Plattform-Administratoren verwalten Mandanten, sehen aber keine Mandantendaten. |
| Organisation | Hierarchische Einheiten (Bereich, Abteilung, Team …), Benutzer mit primärer Einheit und weiteren Mitgliedschaften. |
| Rechte | Rollen mit fein granularen Berechtigungen und Geltungsbereich (gesamtes Unternehmen oder eigene Einheiten inkl. Untereinheiten). Sechs Standardrollen werden pro Mandant angelegt. Niemand kann sich selbst mehr Rechte geben, als er besitzt. |
| Anmeldung | Passwort (Argon2id/bcrypt über Symfony), TOTP-Zwei-Faktor (Pflicht für Administratoren, optional für alle), Einladungen und Passwort-Reset per E-Mail mit Einmal-Token, Login-Drosselung, Sitzungen in der Datenbank. |
| Provider | Provider und Modelle pro Mandant, API-Schlüssel mit libsodium verschlüsselt (Schlüsselring mit Rotation), Datenfluss-Angaben (Datenregion, Vertragsnotizen, Freigabe für personenbezogene/vertrauliche Daten ja/nein – technisch durchgesetzt), Freigabe und Einschränkung auf Einheiten, Verbindungstest, SSRF-Schutz für Endpunkte. |
| Agenten | Formularbasierter Agent-Builder (Systemprompt, Modell, Temperatur, Wissensdatenbanken, Werkzeuge, Token-Limit, Sichtbarkeit nach Einheiten), Lebenszyklus *Entwurf → Test → Prüfung → Aktiv → Archiviert*, Vier-Augen-Freigabe, unveränderliche Versionen mit Wiederherstellung, Testchat im Entwurf. |
| Chats | Private Unterhaltungen pro Benutzer mit Quellenangaben, Werkzeug-Protokoll, Token-Erfassung, Ratenbegrenzung. Einsicht durch Administratoren nur mit Berechtigung, Begründung und Audit-Eintrag; Betroffene sehen jede Einsicht in ihrem Konto. |
| Wissen | Wissensdatenbanken pro Einheit mit Einstufung der Inhalte (allgemein, technisch, geschäftlich, personenbezogen, vertraulich). Personenbezogene/vertrauliche Inhalte gehen nur an Provider mit entsprechender Freigabe; das wird bei Veröffentlichung, Indizierung und jeder Anfrage geprüft. Dazu Upload von PDF, DOCX, ODT, TXT, Markdown, CSV, HTML; asynchrone Indizierung (Text-Extraktion, Chunking, Embeddings); hybride Suche (pgvector-Kosinus + PostgreSQL-Volltext, Reciprocal Rank Fusion). Dokumentrechte (Einschränkung auf Einheiten/Benutzer) werden **in der SQL-Abfrage** der Suche durchgesetzt. |
| Wissensvorschläge | Agenten und Benutzer können Wissen vorschlagen; Aufnahme erst nach menschlicher Prüfung (Human in the Loop). |
| Werkzeuge | `knowledge_search`, `current_datetime`, `propose_knowledge`, `send_email` (nur an erlaubte Domains, immer mit Freigabe), `ask_agent` (Agent-zu-Agent). Argumente werden gegen JSON-Schema geprüft; es wird kein Code ausgeführt. |
| Agent-zu-Agent | Nur über einen Vermittler mit expliziten Kommunikationsregeln (Quelle, Ziel, erlaubte Datenkategorien, Zweck, optional Freigabe), maximale Tiefe 1, vollständige Protokollierung. |
| Freigaben | Zentrale Freigabe-Inbox (Agenten-Veröffentlichung, E-Mail-Versand, Agent-Anfragen). Eigene Anfragen können nicht selbst entschieden werden. |
| Audit | Append-only-Protokoll mit Hash-Kette (SHA-256) und Datenbank-Triggern gegen UPDATE/DELETE; Prüfung per Oberfläche, Konsole und täglich im Scheduler; CSV-Export. |
| Nutzung und Budgets | Token-Verbrauch pro Modell, Agent und Einheit (aggregiert, keine Inhalte); optionale monatliche Token-Budgets für Unternehmen, Einheiten (inkl. Untereinheiten) und Agenten. |
| Datenschutz | Konfigurierbare Aufbewahrungsfrist für Chats, Datenexport für Benutzer (JSON), Löschung eigener Unterhaltungen. |
| Betrieb | Docker Compose (PostgreSQL + pgvector, PHP-FPM, Nginx, Worker, Scheduler), Health-Endpunkte, strikte Content-Security-Policy mit Nonces, GitHub-Actions-CI. |

## Schnellstart mit Docker

Voraussetzungen: Docker Engine 24+ mit Compose v2, ca. 2 GB RAM, ausgehender Zugriff auf Ihre LLM-Provider.

```bash
# 1. Geheimnisse erzeugen (.env.docker – wird nie überschrieben)
docker/init-env.sh https://ki.example.com      # öffentliche URL; ohne Angabe http://localhost:8080

# 2. E-Mail-Versand eintragen (für Einladungen und Passwort-Reset zwingend)
#    in .env.docker:  MAILER_DSN=smtp://benutzer:passwort@smtp.example.com:587
#                     MAILER_FROM=ki@example.com

# 3. Bauen und starten (der app-Container führt dabei die Datenbankmigrationen aus)
docker compose up -d --build

# 4. Plattform-Administrator erstellen
docker compose run --rm -e ADMIN_PASSWORD='Ein-langes-sicheres-Passwort' app \
    console app:install --email=admin@example.com --name="Plattform Admin" --password-env=ADMIN_PASSWORD
```

Ohne `--password-env` fragt `app:install` das Passwort interaktiv ab (dann `docker compose run --rm -it app console app:install …`).

Die Anwendung läuft danach auf Port 8080 (änderbar über `HTTP_PORT`). Für den Produktivbetrieb gehört ein TLS-terminierender Reverse Proxy davor – siehe [docs/operations.md](docs/operations.md#tls-und-reverse-proxy).

> **Wichtig:** Sichern Sie `.env.docker`. Ohne `APP_ENCRYPTION_KEYS` lassen sich gespeicherte API-Schlüssel und MFA-Geheimnisse nicht mehr entschlüsseln.

Der `app`-Container führt beim Start ausstehende Migrationen aus, bevor er als „healthy“ gilt; Worker, Scheduler und Nginx starten erst danach. Wer Migrationen manuell steuern will, setzt `RUN_MIGRATIONS=0` in `.env.docker` und ruft `docker compose run --rm app console doctrine:migrations:migrate` selbst auf.

## Erste Anmeldung und Einrichtung

1. **Plattform-Administrator:** Unter `/login` mit der bei `app:install` angegebenen Adresse anmelden. Beim ersten Login wird die Einrichtung der Zwei-Faktor-Anmeldung erzwungen (QR-Code mit einer TOTP-App wie Aegis, 2FAS, Google Authenticator oder 1Password scannen).
2. **Unternehmen anlegen:** *Plattformbetrieb → Unternehmen → Neues Unternehmen* (oder `console app:tenant:create`). Der angegebene Unternehmensadministrator erhält eine Einladung per E-Mail; der Konsolenbefehl gibt den Einladungslink zusätzlich aus.
3. **Unternehmensadministrator:** Einladung annehmen, Passwort setzen, MFA einrichten.
4. **Organisation:** *Administration → Organisation* (Abteilungen/Teams), dann unter *Benutzer* Personen anlegen und einladen, Rollen zuweisen.
5. **Provider:** *Administration → KI-Provider* – Provider anlegen (API-Schlüssel, Datenfluss-Angaben), freigeben, Modelle hinzufügen (Chat- und optional Embedding-Modell) und **Verbindung testen** ausführen. Ohne Embedding-Modell funktioniert die Wissenssuche als reine Volltextsuche.
6. **Wissen:** *Wissen → Neue Wissensdatenbank*, Dokumente hochladen. Der Worker indiziert sie im Hintergrund (Status wird angezeigt).
7. **Agent:** *Agenten → Neuer Agent*, im Status *Test* ausprobieren, zur Prüfung einreichen, eine zweite berechtigte Person gibt frei (abschaltbar unter *Administration → Einstellungen*).
8. **Chat:** Benutzer sehen unter *Chats* alle aktiven Agenten, die für ihre Einheit freigegeben sind.

Notfallzugang bei verlorenem zweiten Faktor: `docker compose run --rm app console app:user:reset-mfa benutzer@example.com`.

## Lokale Entwicklung ohne Docker

Voraussetzungen: PHP 8.3+ mit `pdo_pgsql`, `intl`, `sodium`, `zip`, `dom`, `mbstring`; Composer 2; PostgreSQL 16+ mit pgvector.

```bash
composer install
cp .env .env.local      # dann in .env.local anpassen:
#   APP_ENV=dev
#   APP_DEBUG=1
#   APP_SECRET=<php -r 'echo bin2hex(random_bytes(32));'>
#   APP_ENCRYPTION_KEYS=<bin/console app:secrets:generate-key>
#   DATABASE_URL="postgresql://app:app@127.0.0.1:5432/app?serverVersion=16&charset=utf8"
#   MAILER_DSN=null://null   (oder z. B. smtp://127.0.0.1:1025 für Mailpit)

bin/console doctrine:database:create --if-not-exists
bin/console doctrine:migrations:migrate -n
bin/console app:install
symfony serve            # oder: php -S 127.0.0.1:8080 -t public
bin/console messenger:consume async -vv     # zweites Terminal: Indizierung
```

`app:secrets:generate-key` funktioniert auch ohne konfigurierte Schlüssel. Das Stylesheet ist vorkompiliert (`assets/styles/app.css`). Nur wenn Sie Templates mit neuen Tailwind-Klassen ändern, brauchen Sie Node.js: `npm ci && npm run build:css`.

Lokale Modelle: Ollama auf dem Host (`http://127.0.0.1:11434`) als Provider-Typ *Ollama* anlegen. Endpunkte in privaten Netzen sind nur erlaubt, solange `APP_PROVIDER_ALLOW_PRIVATE_NETWORKS=1` gesetzt ist.

## Tests und Qualitätssicherung

```bash
# Testdatenbank (einmalig; nutzt DATABASE_URL aus .env.test bzw. .env.test.local)
bin/console doctrine:database:create --env=test --if-not-exists
bin/console doctrine:migrations:migrate --env=test -n

vendor/bin/phpunit                      # 86 Tests: Unit + funktionale Tests gegen PostgreSQL
vendor/bin/phpstan analyse              # Level 8
vendor/bin/php-cs-fixer fix --dry-run --diff
bin/console lint:container && bin/console lint:twig templates && bin/console lint:yaml config --parse-tags
bin/console doctrine:schema:validate
```

Die funktionalen Tests laufen ohne echte Provider: Ein Mock-HTTP-Client simuliert OpenAI-kompatible Antworten inklusive Tool-Calls und Fehlern. Jeder Test läuft in einer zurückgerollten Transaktion. Abgedeckt sind u. a. Mandantentrennung, Dokumentrechte in der Suche, Agent-Lebenszyklus mit Vier-Augen-Prinzip, Freigaben (auch das Verbot der Selbstfreigabe), Agent-zu-Agent-Regeln, MFA-Pflicht, Rechteausweitung über Rollen, Audit-Kette und Manipulationserkennung, Geheimnis-Verschlüsselung und SSRF-Schutz.

Die CI (`.github/workflows/ci.yaml`) führt all das auf PHP 8.4 und 8.5 gegen PostgreSQL 18 aus und baut anschließend die Docker-Images mit einem Smoke-Test.

## Konfiguration

Alle Einstellungen kommen aus Umgebungsvariablen (`.env` dokumentiert die Standardwerte, Docker nutzt `.env.docker`).

| Variable | Bedeutung |
|---|---|
| `APP_SECRET` | Symfony-Secret (CSRF, Signaturen). 32+ zufällige Bytes. |
| `APP_ENCRYPTION_KEYS` | Schlüsselring `id:base64key[,altId:altKey]`; der erste Schlüssel verschlüsselt, alle entschlüsseln. |
| `DATABASE_URL` | PostgreSQL mit pgvector-Erweiterung. |
| `MESSENGER_TRANSPORT_DSN` | Warteschlange für Indizierung und E-Mails (Standard: Doctrine-Transport). |
| `LOCK_DSN` | Sperren; bei mehreren App-Instanzen `postgresql+advisory://…` (Docker-Standard). |
| `MAILER_DSN`, `MAILER_FROM` | E-Mail-Versand (Symfony Mailer). |
| `DEFAULT_URI` | Öffentliche Basis-URL für Links in E-Mails. |
| `TRUSTED_PROXIES` | IPs/Netze, deren `X-Forwarded-For`/`-Proto` Symfony glaubt. Docker: `REMOTE_ADDR` (= das mitgelieferte Nginx, das die Werte selbst setzt). Ohne Docker: Adresse Ihres Reverse Proxys. |
| `APP_STORAGE_DIR` | Ablage der hochgeladenen Originaldokumente. |
| `APP_UPLOAD_MAX_BYTES` | Maximale Dateigröße pro Upload (Standard 20 MB). |
| `APP_PROVIDER_ALLOW_PRIVATE_NETWORKS` | `1` erlaubt Provider-Endpunkte in privaten Netzen (Ollama/vLLM im LAN), `0` blockiert sie (empfohlen bei reinen Cloud-Providern). |
| `RUN_MIGRATIONS` | Docker: `1` (Standard) führt Migrationen beim Start des `app`-Containers aus, `0` deaktiviert das. |
| `MAINTENANCE_INTERVAL_SECONDS` | Docker: Intervall des Schedulers (Standard 86400). |
| `HTTP_PORT` | Docker: veröffentlichter Port von Nginx (Standard 8080). |

Mandantenspezifische Einstellungen (MFA für alle, Vier-Augen-Prinzip, Aufbewahrungsfrist, Token-Budget, erlaubte E-Mail-Domains für `send_email`, Zeitzone) pflegt der Unternehmensadministrator unter *Administration → Einstellungen*.

## Konsolenbefehle

| Befehl | Zweck |
|---|---|
| `app:install` | Prüft Konfiguration und Speicherverzeichnis, legt den Plattform-Administrator an. |
| `app:tenant:create <name> <slug> <admin-email> <admin-name> [--no-mail]` | Legt ein Unternehmen mit Standardrollen an und lädt den Administrator ein. |
| `app:user:reset-mfa <email>` | Setzt die Zwei-Faktor-Anmeldung zurück (protokolliert). |
| `app:secrets:generate-key` | Erzeugt einen neuen Schlüssel für `APP_ENCRYPTION_KEYS`. |
| `app:secrets:rotate` | Verschlüsselt alle Geheimnisse mit dem aktiven Schlüssel neu. |
| `app:audit:verify` | Prüft die Hash-Kette; Exit-Code 1 bei Manipulation. |
| `app:maintenance` | Aufbewahrungsfristen, abgelaufene Tokens und Sitzungen bereinigen (läuft im Scheduler). |
| `app:knowledge:reindex <tenant-slug>` | Alle Dokumente neu indizieren (z. B. nach Wechsel des Embedding-Modells). |

In Docker: `docker compose run --rm app console <befehl>`.

## Bekannte Grenzen

Ehrlich und vollständig – diese Punkte sind **nicht** enthalten oder haben Einschränkungen:

- **Kein SSO** (OIDC/SAML). Anmeldung nur lokal mit Passwort + TOTP.
- **Kein externer Secret-Manager** (Vault, KMS). Schlüssel kommen aus Umgebungsvariablen.
- **Dateiablage nur lokal/Volume**, kein S3-Adapter.
- **Kein OpenTelemetry/Prometheus-Export.** Logs gehen nach stderr (Docker), Health-Endpunkte sind vorhanden.
- **Agent-Builder ist formularbasiert**, kein Drag-and-drop-Canvas.
- **Keine Code-Ausführung** und keine frei konfigurierbaren HTTP-Werkzeuge – bewusst, aus Sicherheitsgründen.
- **Keine OCR:** Gescannte PDFs ohne Textebene liefern keinen Inhalt (der Upload wird dann mit Fehlermeldung markiert).
- **Keine automatische Erkennung personenbezogener Daten.** Die Steuerung erfolgt über die Einstufung von Wissensdatenbanken, Wissensvorschlägen und Agent-zu-Agent-Anfragen sowie die Freigaben der Provider; Menschen legen sie fest. Was Benutzer selbst in den Chat tippen, geht an den Provider des Agenten. Wählen Sie für Agenten, mit denen personenbezogene Daten besprochen werden, deshalb einen entsprechend freigegebenen Provider.
- **Antworten werden nicht gestreamt**, sondern vollständig angezeigt.
- **Vektorsuche ohne ANN-Index:** Embeddings beliebiger Dimension werden exakt (sequentiell pro Wissensdatenbank) verglichen. Das ist für Zehntausende Chunks pro Mandant schnell genug; für Millionen Chunks wäre ein HNSW-Index pro Dimension nötig (siehe [ADR 0002](docs/adr/0002-chunk-store-dbal-pgvector.md)).
- **Symfony AI 0.15 ist experimentell** (keine BC-Garantie vor 1.0). Die Nutzung ist im `LlmGateway` gekapselt, damit Updates an einer Stelle angepasst werden können.
- **Getestete Umgebung:** Die Test-Suite, PHPStan und ein manueller End-to-End-Durchlauf (Einladung, MFA, Provider, Upload/Indizierung, Agent-Freigabe, Chat mit Quellen und Werkzeugen, Mandantentrennung, Audit) liefen lokal auf PHP 8.3 und PostgreSQL 16 mit pgvector, mit simuliertem LLM-Provider. Das Docker-Image (PHP 8.5, PostgreSQL 18) und echte Provider-APIs konnten in der Entwicklungsumgebung nicht ausgeführt werden; die CI baut und testet das Image bei jedem Push. Führen Sie vor dem Produktivgang einmal die CI bzw. `docker compose up` aus und testen Sie jeden Provider mit dem Verbindungstest.

## Weitere Dokumentation

- [docs/architecture.md](docs/architecture.md) – Aufbau, Datenmodell, Anfrageablauf
- [docs/security.md](docs/security.md) – Bedrohungsmodell und Schutzmaßnahmen
- [docs/operations.md](docs/operations.md) – Betrieb, Backup, Updates, Schlüsselrotation, Skalierung
- [docs/administration.md](docs/administration.md) – Handbuch für Unternehmensadministratoren
- [docs/adr/](docs/adr/) – Architekturentscheidungen
- [CHANGELOG.md](CHANGELOG.md)