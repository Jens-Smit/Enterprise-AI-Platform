# ADR 0006: Streaming der Antworten über das Gateway

## Kontext

Benutzer warten bei langen Agentenantworten auf das vollständige Ergebnis. Symfony AI 0.15
unterstützt Streaming (`stream`-Option, `StreamResult` mit Deltas und Token-Verbrauch),
aber die Plattform verarbeitet Antworten synchron und rendert sie am Stück. Zwar kapselt
ADR 0003 alle Modellaufrufe im `LlmGateway` — die Werkzeug-Schleife (ADR 0001) muss aber
auch mitten im Stream Werkzeug-Aufrufe erkennen und fortsetzen können, und Budgets sowie
Nutzungsstatistiken brauchen weiterhin verlässliche Token-Zahlen.

## Entscheidung

Streaming bleibt hinter dem Gateway: `LlmGateway::chatStream()` gibt einen faulen
`StreamedChatResponse` zurück, der erst bei der Iteration die Anfrage startet;
Provider-Fehler während des Streams werden wie in `guard()` in verständliche
`LlmException` übersetzt (ohne Secrets). `AgentRunner::runStream()` treibt die
Werkzeug-Schleife mit Deltas und liefert Ereignisse (Text-Chunks, Werkzeug-Aktivität);
`AgentRunner::run()` erschöpft denselben Stream — es gibt genau einen Codepfad. Der
Chat-Controller bietet `POST /chat/{id}/stream` (Server-Sent-Events; delta/tool/done/error)
mit denselben CSRF- und Ratenbegrenzungen wie der klassische Endpunkt; die persistierte
Antwort entsteht erst nach Abschluss mit Quellen, Werkzeug-Protokoll und Token-Zählung.
Die Oberfläche rendert Deltas als reine Textknoten und ersetzt sie durch das finale
servergerenderte HTML; ohne JavaScript funktioniert das klassische Formular weiter.

## Konsequenzen

- Antworten fühlen sich schnell an, ohne dass Persistenz, Quellen oder Abrechnung
  geschwächt werden: Teilwörter werden nie persistiert, nur die fertige Antwort.
- Token-Verbrauch stammt aus der Stream-Metadaten (deferred `TokenUsage`-Listener der
  Bridges), Budgets und Statistiken zählen exakt wie zuvor.
- Abgebrochene Verbindungen hinterlassen eine konsistente Unterhaltung: Die
  Benutzernachricht ist sofort gespeichert, die Antwort fehlt dann ersichtlich.
- Ein zusätzlicher Transport (SSE) muss betrieben werden (Proxy-Buffering deaktiviert);
  Fallback ist das klassische POST-Formular.
