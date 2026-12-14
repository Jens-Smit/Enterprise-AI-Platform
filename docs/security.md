# Sicherheit

Dieses Dokument beschreibt das Bedrohungsmodell, die umgesetzten Schutzmaßnahmen und die Restrisiken. Sicherheitsprobleme bitte vertraulich an die Betreiber der jeweiligen Installation melden, nicht als öffentliches Issue.

## Schutzziele und Annahmen

- **Vertraulichkeit zwischen Mandanten** hat höchste Priorität: Kein Benutzer, Agent, Werkzeug oder Hintergrundjob darf Daten eines anderen Unternehmens sehen.
- **Vertraulichkeit innerhalb eines Mandanten:** Chats sind privat, Dokumente können auf Einheiten/Benutzer eingeschränkt werden, Rechte gelten pro Einheit.
- **Kontrollierter Datenabfluss** zu LLM-Providern: Welche Daten zu welchem Provider gehen, legen Menschen über Freigaben und Datenkategorien fest.
- **Nachvollziehbarkeit:** Sicherheitsrelevante Aktionen sind manipulationserkennbar protokolliert.

Annahmen: Der Server, die Datenbank und die Umgebungsvariablen sind unter Kontrolle des Betreibers; TLS wird durch einen Reverse Proxy terminiert; LLM-Provider verhalten sich gemäß ihren Verträgen. Ein Angreifer mit Root- oder Datenbank-Superuser-Zugriff wird nicht abgewehrt, seine Änderungen am Audit-Protokoll werden aber erkannt (siehe unten).

## Bedrohungen und Maßnahmen

| Bedrohung | Maßnahmen |
|---|---|
| Zugriff auf fremde Mandantendaten über IDs (IDOR) | UUIDs; jede Abfrage über `findOneForTenant` → 404 für fremde IDs; zusätzlicher Doctrine-SQL-Filter auf allen mandantengebundenen Entities; Mandanten-ID als Parameter in allen DBAL-Abfragen. Funktionale Tests prüfen jede Route mit fremden IDs. |
| Plattform-Administrator liest Unternehmensdaten | Plattform-Administratoren haben keinen Mandanten und werden von allen Mandanten-Controllern abgewiesen. Sie verwalten nur Mandanten (anlegen, sperren). |
| Rechteausweitung innerhalb eines Mandanten | Berechtigungen mit Geltungsbereich (Unternehmen/eigene Einheiten inkl. Untereinheiten); `RoleAssignmentGuard`: Rollen dürfen nur vergeben, bearbeitet oder angelegt werden, wenn der Handelnde jede enthaltene Berechtigung im passenden Geltungsbereich selbst besitzt. Eigene Rollen, den eigenen Kontostatus und das eigene Konto kann niemand selbst ändern. Der Mandant behält immer mindestens eine aktive, bereits angemeldete Person mit der Systemrolle *Unternehmensadministrator*; Entzug, Deaktivierung oder Löschung der letzten wird abgelehnt. |
| Selbstfreigabe | Vier-Augen-Prinzip für Agenten (weder letzte bearbeitende noch einreichende Person darf freigeben); `ApprovalPolicy`: Antragsteller können eigene Freigabeanfragen nicht entscheiden – sowohl im Voter als auch im Service geprüft. |
| Kontoübernahme | Passwort-Hashing `auto` (bcrypt/Argon2id), Mindestlänge 12 + Stärkeprüfung; Login-Drosselung (5 Versuche / 15 min); TOTP-MFA, Pflicht für administrative Rollen und optional für alle; Drosselung der MFA-Eingabe (5 / 5 min); Einladungs-/Reset-Tokens nur als SHA-256-Hash gespeichert, einmalig, mit Ablauf; Passwort-Reset ohne Hinweis darauf, ob ein Konto existiert, und gedrosselt (3 / h); Sitzungs-ID wird beim Login erneuert; bestehende Sitzungen enden sofort, wenn sich das Passwort ändert oder Konto bzw. Mandant deaktiviert werden. |
| Session-Diebstahl, Clickjacking, XSS | Cookies `HttpOnly`, `SameSite=Lax`, `Secure` hinter HTTPS; strikte CSP (`script-src 'self' 'nonce-…'`, `style-src 'self'`, keine Fremdquellen, `frame-ancestors 'none'`); Twig-Autoescaping; Modellantworten und Dokumentinhalte werden als reiner, escapter Text ausgegeben (kein HTML- oder Markdown-Rendering); `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP, HSTS bei HTTPS; `Cache-Control: no-store` für angemeldete Seiten. |
| CSRF | CSRF-Token für alle Formulare und alle zustandsändernden POST-Aktionen; keine zustandsändernden GET-Routen; auch der Abmelde-Link trägt ein Token, fremde Seiten können also niemanden abmelden. |
| SSRF über Provider-Endpunkte | Provider-HTTP-Client mit `NoPrivateNetworkHttpClient`, sobald `APP_PROVIDER_ALLOW_PRIVATE_NETWORKS=0`. Link-local-Adressen wie Cloud-Metadaten (169.254.0.0/16) blockiert der Client in diesem Modus ebenfalls. Endpunkte müssen http(s) sein; Provider dürfen nur Administratoren mit `provider.manage` anlegen. |
| Schadhafte Uploads | Allow-List aus Dateiendung **und** per libmagic erkanntem MIME-Typ; Größenlimit; zufällige Dateinamen außerhalb des Webroots; Download nur über Controller mit Rechteprüfung und `Content-Disposition: attachment`; ZIP-basierte Formate mit Größenlimit für entpacktes XML (Zip-Bomben); HTML wird ohne Skripte zu Text reduziert. Es findet keine Virenprüfung statt (siehe Restrisiken). |
| Prompt Injection über Dokumente oder Benutzer | Kann nicht vollständig verhindert werden. Die Plattform begrenzt den möglichen Schaden: Werkzeuge sind pro Agent freigeschaltet, Argumente werden gegen JSON-Schema validiert, `send_email` geht nur an erlaubte Domains und **immer** über eine menschliche Freigabe, Wissensvorschläge brauchen eine Prüfung, `ask_agent` nur über Regeln mit Datenkategorien. Es gibt keine Code-Ausführung und keine frei konfigurierbaren HTTP-Aufrufe. Retrieval liefert nur, was der anfragende Benutzer ohnehin lesen darf. Leitplanken im Systemprompt kennzeichnen Quellen als Daten, nicht als Anweisungen. |
| Datenabfluss an ungeeignete Provider | `ProviderPolicy`: Ein Modell ist nur nutzbar, wenn der Provider freigegeben ist, für die Einheit des Agenten **und** die primäre Einheit des Benutzers zugelassen ist, Inhalte mit der Einstufung *personenbezogen* oder *vertraulich* gehen nur an Provider, die ausdrücklich für personenbezogene Daten freigegeben sind. Das gilt für Wissensdatenbanken (Chat-Kontext, `knowledge_search`, Embeddings), Wissensvorschläge (nur in entsprechend eingestufte Wissensdatenbanken) und Agent-zu-Agent-Anfragen. Geprüft wird beim Speichern bzw. Veröffentlichen, bei der Indizierung und bei jeder Anfrage. Was Benutzer selbst eintippen, kann die Plattform nicht klassifizieren; es geht an den Provider des Agenten. |
| Diebstahl von API-Schlüsseln aus der Datenbank | Verschlüsselung mit libsodium `secretbox` (XSalsa20-Poly1305) und Schlüsselring aus der Umgebung; die Schlüssel-ID ist im Chiffrat gespeichert, damit Rotation möglich ist; Schlüssel werden nie angezeigt (nur „gesetzt“) und nie geloggt; Provider-Fehlermeldungen werden vor der Anzeige um Schlüssel bereinigt. |
| Unbemerkte Manipulation des Audit-Protokolls | Jeder Eintrag enthält den SHA-256-Hash des Vorgängers (Kette je Mandant bzw. Plattform); Datenbank-Trigger verhindern UPDATE, DELETE und TRUNCATE; `app:audit:verify` und die Oberfläche prüfen die Kette, der Scheduler täglich. |
| Missbrauch von Ressourcen | Ratenlimits für Chat (20/min/Benutzer) und Uploads (30/10 min); monatliche Token-Budgets je Unternehmen, Einheit und Agent; Begrenzung der Werkzeug-Iterationen und der Ergebnislänge. |
| Einsicht in private Chats durch Administratoren | Nur mit `conversation.inspect`, nicht für eigene Unterhaltungen, nur mit Begründung; jede Einsicht wird auditiert und dem betroffenen Benutzer unter *Mein Konto → Einsichtnahmen anzeigen* angezeigt. |

## Durch Tests gefundene und behobene Fehler

Bei der Entwicklung haben die funktionalen Tests und ein manueller End-to-End-Durchlauf unter anderem folgende Fehler aufgedeckt, die vor der Veröffentlichung behoben wurden. Die Tests dazu laufen weiter mit:

- Die MFA-Abfrage wurde für Passwort-Logins nicht ausgelöst (`security_tokens` der 2FA-Konfiguration enthielt den falschen Token-Typ). Das war kritisch und ist durch `SecurityTest::testLoginRequiresTotpWhenEnabled` abgesichert.
- Freigabeanfragen konnten auf Service-Ebene vom Antragsteller selbst entschieden werden (nur der Voter prüfte das). Die Logik ist jetzt in `ApprovalPolicy` zentralisiert.
- Die Provider-Freigabe für Einheiten prüfte nur die Einheit des Agenten, nicht die des chattenden Benutzers.
- Audit-Einträge einzelner Fachaktionen wurden ohne Mandanten-ID geschrieben und landeten damit in der Plattform-Kette.
- Provider-Fehler zeigten Endbenutzern interne Endpunkt-URLs und rohe Transportfehler.
- Über eine selbst angelegte Rolle mit allen Berechtigungen ließ sich dem letzten Unternehmensadministrator die Systemrolle entziehen und der Mandant damit dauerhaft aussperren (`AdministrationTest::testTenantAlwaysKeepsAUsableAdministrator`).
- Die Freigabe „personenbezogene Daten erlaubt“ eines Providers wirkte nur bei Agent-zu-Agent-Anfragen. Wissensdatenbanken hatten keine Einstufung, sensible Inhalte konnten also an jeden freigegebenen Provider gehen (`DataClassificationTest`).
- Abmelden war ohne CSRF-Token möglich (erzwungenes Abmelden über fremde Seiten).
- Im Chat funktionierte das Absenden per JavaScript nicht, weil der Stimulus-Controller am falschen Element hing. Das war kein Sicherheitsfehler, ist aber im visuellen Browser-Test aufgefallen.

## Restrisiken und Empfehlungen

- **Datenbank-Superuser** können Trigger deaktivieren und Einträge ändern; die Hash-Kette macht das erkennbar, verhindert es aber nicht. Für revisionssichere Anforderungen den CSV-Export regelmäßig in einen WORM-Speicher übertragen und die Anwendung mit einem Datenbankbenutzer ohne Superuser-Rechte betreiben.
- **Keine Virenprüfung** hochgeladener Dateien. Die Originale werden nur zum Download durch berechtigte Benutzer ausgeliefert. Bei Bedarf einen ICAP/ClamAV-Scan auf dem Speicher-Volume ergänzen.
- **Prompt Injection** bleibt ein inhärentes Risiko von LLM-Anwendungen. Weisen Sie Agenten nur die Werkzeuge zu, die sie wirklich brauchen.
- **Externe Provider** verarbeiten die gesendeten Inhalte nach ihren eigenen Bedingungen. Die Kennzeichnung `allowPersonalData` ersetzt keinen Auftragsverarbeitungsvertrag.
- **Schlüssel in Umgebungsvariablen** sind für Prozesse mit gleichem Benutzer lesbar. Schützen Sie `.env.docker` (Dateirechte 600, durch `init-env.sh` gesetzt) und Backups davon.
- **Modellantworten können falsch sein.** Die Oberfläche zeigt Quellen an, damit Benutzer Aussagen prüfen können.
- **PII-Vorabprüfung ist strukturell, nicht semantisch:** Die beim Indizieren laufende Erkennung (E-Mail, IBAN, Kreditkarten mit Prüfsummen, Telefon, SVNR, Steuernummer, IP) speichert nur Zähler je Kategorie und ersetzt keine Klassifikation. Falsch-negative sind möglich; Einstufung und Sichtbarkeit bleiben menschliche Entscheidungen.
- **SSO (OIDC):** Redirect-Angriffe werden durch einmaligen state + nonce + PKCE verhindert; ID-Token werden gegen den JWKS verifiziert (RS256, Issuer/Audience/Ablauf/Nonce). Automatisch angelegte Konten bekommen die konfigurierte Standardrolle und kein nutzbares lokales Passwort; TOTP-Konten durchlaufen weiterhin 2FA.
- **Metriken** enthalten ausschließlich Zähler (Aktionen, Token, Status) — keine Inhalte, Prompts oder Metadaten von Benutzern. Der Scrape-Endpunkt ist token-geschützt; ohne konfiguriertes Token antwortet er 404.
- **S3-Objektspeicher:** Schlüssel bleiben server-generiert (`<mandant>/<uuid>.bin`), injizierte Schlüssel werden abgewiesen; Anfragen sind SigV4-signiert, Zugangsdaten kommen aus Umgebungsvariablen.
## Audit-Protokoll: Verfahren und Grenzen (1.0.1)

**Hash-Verfahren:** Jeder Eintrag enthält SHA-256 über den kanonisch serialisierten Feldern des Eintrags
sowie den Hash des Vorgängers (Kette je Mandant bzw. Plattform). Signierte Hashes kommen nicht zum
Einsatz; es gibt keine externen Schlüssel — die Integrität beruht auf Kette, Datenbank-Triggern
(UPDATE/DELETE/TRUNCATE werden abgewiesen), Advisory-Locks beim Schreiben und der täglichen Prüfung
(`app:audit:verify`, Scheduler und CI-Smoke-Test).

**Grenze:** Die Kette macht Manipulation *erkennbar*, verhindert sie aber nicht vollständig — ein
privilegierter Datenbankadministrator kann die Kette neu aufbauen. Dagegen hilft nur ein Export in
einen externen, unveränderlichen Speicher (WORM/S3 Object Lock), der hier als Betriebsaufgabe
dokumentiert ist: *Administration → Audit-Log → CSV exportieren* (täglicher Export empfohlen) und
Archivierung im WORM-Speicher.

**Alarmerie:** `app:audit:verify` beendet mit Exit-Code 1 bei Integritätsverletzung; der Scheduler
läuft täglich. Betreiber sollten den Exit-Code überwachen (Container-Neustart/Alerting) und bei
Bruch den gemeldeten Eintrag untersuchen — niemals überschreiben.
