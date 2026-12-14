# Betrieb

## Komponenten (Docker Compose)

| Dienst | Aufgabe | Zustand |
|---|---|---|
| `db` | PostgreSQL 18 mit pgvector | Volume `db` |
| `app` | PHP-FPM mit der Anwendung; führt beim Start Migrationen aus (`RUN_MIGRATIONS=1`) | zustandslos |
| `worker` | `messenger:consume async`: Dokument-Indizierung; startet stündlich bzw. bei Speicherwachstum neu | zustandslos |
| `scheduler` | Wartung (`app:maintenance`) und Audit-Prüfung (`app:audit:verify`) alle `MAINTENANCE_INTERVAL_SECONDS` | zustandslos |
| `web` | Nginx: statische Assets, FastCGI zu `app`, setzt Client-IP und Schema für Symfony | zustandslos |

`app`, `worker` und `scheduler` teilen das Volume `storage` (Originaldokumente).

Health-Endpunkte: `GET /health/live` (Prozess läuft) und `GET /health/ready` (Datenbank erreichbar, Speicher beschreibbar; HTTP 503 sonst).

Logs: Alle Container schreiben nach stdout/stderr (`docker compose logs -f app worker`). Fehlgeschlagene Audit-Prüfungen erscheinen im Scheduler-Log als `AUDIT LOG INTEGRITY CHECK FAILED`; überwachen Sie diese Zeile.

## TLS und Reverse Proxy

Der `web`-Container spricht nur HTTP auf Port 8080. Stellen Sie einen TLS-terminierenden Reverse Proxy davor, der den `Host`-Header unverändert weitergibt und `X-Forwarded-For` sowie `X-Forwarded-Proto` setzt.

Beispiel Caddy (automatische Zertifikate):

```
ki.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

Beispiel Nginx auf dem Host:

```nginx
server {
    listen 443 ssl http2;
    server_name ki.example.com;
    ssl_certificate     /etc/letsencrypt/live/ki.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/ki.example.com/privkey.pem;
    client_max_body_size 25m;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 180s;
    }
}
```

**Vertrauenskette:** Das mitgelieferte Nginx übernimmt `X-Forwarded-For`/`-Proto` nur von Absendern aus Loopback- und privaten Netzen (`docker/nginx/default.conf`, Abschnitte `geo` und `set_real_ip_from`). Es reicht an PHP nur die selbst ermittelten Werte weiter. Symfony vertraut ausschließlich diesem Nginx (`TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR`). Wer Port 8080 direkt aus dem Internet erreicht, kann seine IP-Adresse also nicht fälschen. Teilen sich nicht vertrauenswürdige Systeme Ihr privates Netz, beschränken Sie beide Listen in `docker/nginx/default.conf` auf die Adresse Ihres Proxys.

Binden Sie den Port bei vorgeschaltetem Proxy nur lokal: `HTTP_PORT=127.0.0.1:8080` in der Shell bzw. einer `.env`-Datei neben `compose.yaml`. Setzen Sie `DEFAULT_URI` in `.env.docker` auf die öffentliche HTTPS-Adresse, denn sie wird für Links in E-Mails verwendet. Hinter HTTPS setzt die Anwendung `Secure`-Cookies und HSTS automatisch.

Bei Betrieb **ohne Docker** setzen Sie `TRUSTED_PROXIES` auf die Adresse Ihres Reverse Proxys (z. B. `127.0.0.1`). Der Proxy muss eingehende `X-Forwarded-For`-Header überschreiben oder korrekt ergänzen.

## E-Mail

Einladungen und Passwort-Reset werden per E-Mail verschickt (`MAILER_DSN`, z. B. `smtp://user:pass@smtp.example.com:587`). Ohne funktionierenden Versand können Sie Einladungslinks über `app:tenant:create` (Ausgabe in der Konsole) erhalten. Benutzer innerhalb eines Mandanten brauchen aber einen Mailversand. Mit `MAILER_DSN=null://null` werden E-Mails verworfen.

## Single Sign-On (OIDC)

Mit `OIDC_ENABLED=1` bietet die Anmeldeseite zusätzlich SSO an (Authorization Code
Flow mit PKCE `S256`; lokal angelegte Konten bleiben parallel nutzbar). Konfiguration:
`OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`, `OIDC_DISCOVERY_URL` (Discovery-Dokument des
Anbieters), optional `OIDC_SCOPES` (Standard `openid profile email`). Als Redirect-URI
muss beim Anbieter `<DEFAULT_URI>/login/oidc/check` hinterlegt sein. ID-Token werden
gegen den JWKS des Anbieters verifiziert (RS256, Issuer/Audience/Ablauf/Nonce).
Unbekannte E-Mail-Adressen werden automatisch in den Mandanten `OIDC_PROVISION_TENANT`
mit der Rolle `OIDC_PROVISION_ROLE` angelegt, wenn beide gesetzt sind (jede Anlage wird
auditiert); andernfalls müssen Konten vorher lokal angelegt sein. TOTP bleibt wirksam:
Konten mit eingerichtetem Zweitfaktor durchlaufen auch bei SSO die 2FA-Prüfung.

## Backup und Wiederherstellung

Drei Dinge gehören in jedes Backup – **alle drei sind nötig**:

1. **Datenbank:**
   ```bash
   docker compose exec -T db pg_dump -U app -Fc app > backup/app-$(date +%F).dump
   ```
2. **Speicher-Volume** (Originaldokumente):
   ```bash
   docker compose run --rm --no-deps -v "$PWD/backup:/backup" --entrypoint tar app \
       czf /backup/storage-$(date +%F).tgz -C /app/var storage
   ```
3. **`.env.docker`** (enthält `APP_ENCRYPTION_KEYS` und das Datenbankpasswort). Getrennt und verschlüsselt aufbewahren. Ohne die Schlüssel sind API-Schlüssel und MFA-Geheimnisse im Datenbank-Backup wertlos.

Wiederherstellung:

```bash
docker compose up -d db
docker compose exec -T db pg_restore -U app -d app --clean --if-exists < backup/app-2026-11-28.dump
docker compose run --rm --no-deps -v "$PWD/backup:/backup" --entrypoint tar app \
    xzf /backup/storage-2026-11-28.tgz -C /app/var
docker compose up -d
docker compose run --rm app console app:audit:verify
```

Hinweis: Die Tabelle `audit_log` hat Trigger gegen Änderungen. `pg_restore --clean` löscht und erstellt die Tabelle neu, das funktioniert. Einzelne Zeilen lassen sich dagegen nicht nachträglich ändern.

## Updates

```bash
# neue Version einspielen (git pull oder neues Archiv entpacken, .env.docker behalten)
docker compose build --pull
docker compose up -d          # app führt ausstehende Migrationen aus, Worker/Scheduler starten danach
docker compose run --rm app console app:audit:verify
```

Lesen Sie vorher `CHANGELOG.md`. Erstellen Sie vor jedem Update ein Datenbank-Backup; Migrationen sind auf Vorwärtsbetrieb ausgelegt.

Abhängigkeiten aktualisieren (Entwicklung): `composer update`, dann Tests und PHPStan. Symfony AI ist vor Version 1.0 experimentell. Prüfen Sie bei Minor-Updates die Änderungen in `src/Ai/LlmGateway.php` und `src/Ai/PlatformFactory.php`.

## Schlüsselrotation

```bash
# 1. Neuen Schlüssel erzeugen
docker compose run --rm app console app:secrets:generate-key
# 2. In .env.docker VORNE ergänzen, alten Schlüssel behalten:
#    APP_ENCRYPTION_KEYS=k20270101:NEU...,k20261128:ALT...
docker compose up -d
# 3. Alle Geheimnisse (Provider-API-Schlüssel, TOTP) mit dem neuen Schlüssel verschlüsseln
docker compose run --rm app console app:secrets:rotate
# 4. Alten Schlüssel aus APP_ENCRYPTION_KEYS entfernen, neu starten
docker compose up -d
```

`APP_SECRET` kann jederzeit gewechselt werden; dabei werden offene Formulare (CSRF-Token) ungültig. Sitzungen liegen in der Datenbank und bleiben erhalten.

## Objektspeicher (S3) statt Volume

Mit `APP_STORAGE_DRIVER=s3` werden Originaldokumente in einen S3-kompatiblen
Objektspeicher geschrieben (AWS S3, MinIO, Ceph, …). Benötigte Variablen:
`S3_ENDPOINT` (z. B. `https://s3.eu-central-1.amazonaws.com`), `S3_BUCKET`,
`S3_REGION`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`. Die Adressierung erfolgt
path-style, Anfragen sind AWS-SigV4-signiert (kein SDK im Image). Der lokale Pfad
`APP_STORAGE_DIR` bleibt für Cache/Logs bestehen; die Readiness-Probe prüft im
S3-Modus das Erreichen des Buckets. Beim Wechsel des Treibers müssen bestehende
Dateien manuell übertragen werden (Schlüssel bleiben `<mandant>/<uuid>.bin`).

## Metriken (Prometheus, OTLP)

- `GET /metrics` liefert Zähler im Prometheus-Textformat: `chat_messages_total`,
  `llm_tokens_total`, `tool_calls_total`, `documents_indexed_total`,
  `ocr_pages_total`, `pii_findings_total`, `sso_logins_total`. Zugriff nur mit
  `Authorization: Bearer <METRICS_TOKEN>`; ohne Token antwortet der Endpunkt 404.
- Die Zähler liegen dauerhaft in der Tabelle `metrics_counter` (UPSERT je Erhöhung)
  und sind damit über PHP-FPM-, Worker- und Scheduler-Prozesse hinweg konsistent.
- Für OpenTelemetry-Backends: `app:metrics:push` exportiert die Zähler als
  OTLP/HTTP-JSON (kumulative Summen, `service.name=enterprise-ai-platform`) an
  `OTEL_METRICS_URL` (optional `OTEL_METRICS_TOKEN`). Der Aufruf ist idempotent und
  gehört in den Scheduler (z. B. minütlich).

## OCR (gescannte PDFs)

PDFs ohne Textebene werden bei der Indizierung automatisch per OCR gelesen
(`tesseract` mit `OCR_LANGUAGE`, Standard `deu+eng`, gerastert mit `pdftoppm`
bei `OCR_DPI`, maximal `OCR_MAX_PAGES` Seiten). Beide Binaries sind im
Docker-Image enthalten. Mit `APP_OCR_ENABLED=0` oder fehlenden Binaries
verhält sich die Indizierung wie zuvor: klarer Fehler statt stiller Auslassung.
Dokumente, deren Text aus OCR stammt, sind in der Oberfläche entsprechend markiert.

## Wartung

`app:maintenance` (Scheduler, täglich) löscht Unterhaltungen außerhalb der Aufbewahrungsfrist des Mandanten, abgelaufene Einladungs-/Reset-Tokens und abgelaufene Sitzungen. Das Audit-Protokoll wird **nicht** gelöscht (append-only). Exportieren Sie es bei Bedarf über *Administration → Audit-Log → CSV exportieren* zur Archivierung.

Nach dem Wechsel des Embedding-Modells einer Wissensdatenbank: *Neu indizieren* in der Wissensdatenbank oder `app:knowledge:reindex <mandanten-kürzel>` für alle Dokumente eines Mandanten.

`app:vector:ensure-indexes [--min-chunks=500]` (Scheduler, z. B. stündlich) erzeugt
HNSW-Indizes (ANN) für alle Embedding-Dimensionen ab der Chunk-Schwelle und berichtet
den Stand je Dimension. Unterhalb der Schwelle bleibt die exakte Suche aktiv — sie ist
dort schneller. Die Suche nutzt den Index automatisch, sobald er existiert.

## Lokale Modelle (Ollama, vLLM)

Ollama im selben Compose-Projekt, z. B. in einer `compose.override.yaml`:

```yaml
services:
  ollama:
    image: ollama/ollama:0.5.7
    volumes: [ollama:/root/.ollama]
    restart: unless-stopped
volumes:
  ollama:
```

Danach `docker compose exec ollama ollama pull llama3.1` sowie z. B. `nomic-embed-text` für Embeddings. In der Plattform einen Provider vom Typ *Ollama* mit Basis-URL `http://ollama:11434` anlegen und als „lokal“ kennzeichnen.

**SSRF-Schutz (Standard aktiv):** LLM-Endpunkte in privaten/loopback/link-local-Netzen — einschließlich Cloud-Metadaten-Adressen — sind standardmäßig blockiert (`APP_PROVIDER_ALLOW_PRIVATE_NETWORKS=0`, galt auch bei fehlendem oder ungültigem Wert). Die Freigabe interner Endpunkte (`=1`) ist eine bewusste, mandantenweite administrative Entscheidung:

- nur für Single-Tenant- oder dedizierte Deployments freigeben, in denen jeder Agenten-/Provider-Administrator als vertrauenswürdig gilt (jeder Provider-Administrator kann sonst interne Dienste erreichen);
- die Freigabe gilt für **alle** Provider des Mandanten, nicht für einzelne Endpunkte;
- bevorzugt alternativ: Ollama an ein öffentlich routbares, dediziertes Interface binden und die Netzwerk-Egress des Containers auf genau diesen Endpunkt begrenzen — dann bleibt der globale Schutz aktiv.

Der Schutz prüft auch Weiterleitungen (Redirects), IPv4-mapped IPv6-Adressen und verifiziert die Ziel-IP während der Übertragung (Schutz vor DNS-Rebinding innerhalb eines Requests).

## Skalierung

- **Worker:** `docker compose up -d --scale worker=3` für parallele Indizierung.
- **Mehrere App-Instanzen:** möglich, wenn alle dasselbe Speicher-Volume (z. B. NFS) und dieselbe Datenbank nutzen. Sperren laufen über PostgreSQL-Advisory-Locks (`LOCK_DSN=postgresql+advisory://…`, Docker-Standard), Sitzungen und Queue liegen in der Datenbank.
- **PHP-FPM:** `pm.max_children` in `docker/php/fpm.conf` (Standard 20). LLM-Anfragen blockieren einen FPM-Prozess für die Dauer der Antwort (bis zu 180 s). Dimensionieren Sie nach gleichzeitig aktiven Chats.
- **Datenbank:** Die Vektorsuche vergleicht Embeddings exakt pro Wissensdatenbank (siehe ADR 0002). Bei sehr großen Wissensbeständen zuerst PostgreSQL-Ressourcen (`shared_buffers`, `work_mem`) erhöhen.

## Fehlersuche

| Symptom | Ursache / Lösung |
|---|---|
| `app` startet nicht, Log: „APP_SECRET and APP_ENCRYPTION_KEYS must be set“ | `docker/init-env.sh` ausführen bzw. `.env.docker` prüfen. |
| Dokumente bleiben auf „Wartet auf Indexierung“ | Worker läuft nicht: `docker compose logs worker`. |
| Dokument „Fehlgeschlagen“ mit Hinweis auf fehlenden Text | Gescanntes PDF ohne Textebene; vorher OCR durchführen (z. B. `ocrmypdf`). |
| Chat: „Provider derzeit nicht erreichbar“ | *Administration → KI-Provider → Verbindung testen* zeigt die technische Ursache; Details stehen auch im `app`-Log. |
| Ollama-Provider: Verbindung verweigert | `APP_PROVIDER_ALLOW_PRIVATE_NETWORKS=1` setzen und Basis-URL aus Sicht des Containers angeben (`http://ollama:11434`, nicht `localhost`). |
| MFA-Gerät verloren | `docker compose run --rm app console app:user:reset-mfa <email>` oder durch einen Unternehmensadministrator in der Benutzerverwaltung. |
| Audit-Prüfung meldet Bruch | Es wurde direkt in der Datenbank manipuliert oder ein Backup unvollständig eingespielt. Den gemeldeten Eintrag untersuchen und nicht überschreiben. |
## Betriebsnachweise vor Go-Live (1.0.1)

| Nachweis | Vorgehen |
|---|---|
| Migrationen produktionsähnlich | `docker compose run --rm app console doctrine:migrations:migrate` gegen eine produktionsähnliche Datenbank (CI prüft Schema-Validität gegen PostgreSQL 18/pgvector). |
| Backup & Restore | `docker compose exec db pg_dump -U app app > backup.sql`, Restore in eine frische DB, danach `app:audit:verify`. Vor Go-Live einmal praktisch nachweisen. |
| Provider-/Mail-Konfiguration | Verbindungstest je Provider in *Administration → KI-Provider*; MAILER_DSN in Staging prüfen (Freigabe-E-Mail). |
| Freigabe-Ausführung | Worker (`docker compose up -d worker messenger`) überwachen; hängende Freigabe-Jobs mit `app:approval:retry` neu anstoßen. |
| Netzwerk-Egress | Standardmäßig blockiert `NoPrivateNetworkHttpClient` private/link-local Ziele; für lokale Modelle bewusst freigeben (siehe oben) und Egress des Containers auf die benötigten Provider-Endpunkte beschränken. |
| Audit-WORM-Export | Täglicher CSV-Export gemäß `docs/security.md` (Abschnitt Audit-Protokoll). |
