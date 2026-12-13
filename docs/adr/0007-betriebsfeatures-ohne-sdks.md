# ADR 0007: Betriebs- und Auth-Funktionen ohne SDK-Abhängigkeiten

## Kontext

Die dokumentierten Grenzen „kein S3-Adapter", „kein OpenTelemetry/Prometheus-Export" und
„kein SSO" sollen geschlossen werden. Für alle drei existieren schwergewichtige SDKs
(AWS SDK für PHP, OpenTelemetry SDK, OAuth2/OID2-Client-Bibliotheken). Die Plattform
betont aber ein schlankes, auditierbares Image ohne Node.js und mit so wenigen
Abhängigkeiten wie möglich; die Aws-/OTel-SDKs brächten hunderte MB Abhängigkeiten und
eigene Transport-Schichten mit eigenen SSRF-, Timeout- und Fehlerverhalten mit.

## Entscheidung

Die drei Funktionen werden mit dem vorhandenen Symfony-HttpClient und Bordmitteln
implementiert, jeweils auf das beschränkt, was die Plattform tatsächlich braucht:

- **S3:** `S3Storage` spricht PUT/GET/DELETE/HEAD auf einem S3-kompatiblen Endpunkt
  (path-style). Signierung mit AWS Signature V4 in einer eigenen, kleinen Klasse
  (`S3RequestSigner`), die gegen den offiziellen AWS-Beispielvektor getestet ist.
  Schlüssel bleiben server-generiert; injizierte Schlüssel werden abgewiesen.
- **Metriken:** Zähler liegen in PostgreSQL (`metrics_counter`, UPSERT je Erhöhung) und
  sind damit über Prozesse hinweg konsistent und restartfest — ohne Redis-Sidecar.
  Der Prometheus-Endpunkt rendert das Textformat selbst; der OTLP-Export schreibt das
  kleine JSON-Protokoll (kumulative Summen) selbst und läuft als idempotentes
  Scheduler-Kommando.
- **OIDC-SSO:** Authorization Code Flow mit PKCE S256; ID-Token werden gegen den JWKS
  des Anbieters verifiziert (RS256 via OpenSSL, DER/PEM aus Modulus/Exponent der JWK).
  Discovery und JWKS sind gecacht; state/nonce sind einmalig und sitzungsgebunden.

## Konsequenzen

- Keine neuen Composer-Abhängigkeiten; Imagegröße und Angriffsfläche bleiben gleich.
  Transport-Verhalten (Timeouts, Redirects) bleibt vollständig in Plattform-Hand.
- Der Funktionsumfang ist absichtlich minimal: S3 ohne Multipart/Presign, OTLP ohne
  Traces/Logs (nur Metrics), OIDC ohne SAML und ohne spezielle IdP-Workarounds.
  Erweiterungen sind an genau einer Stelle zu ergänzen.
- Korrektheit ist durch Vektortests abgesichert (SigV4-Beispielvektor von AWS,
  RS256-Fluss gegen einen simulierten IdP mit echtem Schlüsselpaar).
