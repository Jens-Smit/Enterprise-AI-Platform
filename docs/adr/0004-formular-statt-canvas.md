# ADR 0004: Formularbasierter Agent-Builder statt Drag-and-drop-Canvas

## Kontext

Das Konzept wünscht einen grafischen Agent-Builder. Die Konfiguration eines Agenten ist aber kein Ablaufgraph, sondern eine Menge von Einstellungen: Modell, Anweisung, Wissen, Werkzeuge, Grenzen, Sichtbarkeit. Ein Canvas bräuchte ein umfangreiches JavaScript-Frontend, das mit der strikten CSP und dem Ziel „kein Node.js im Betrieb“ kollidiert.

## Entscheidung

Der Agent-Builder ist ein strukturiertes, serverseitig validiertes Formular mit Testchat, Validierungshinweisen vor der Einreichung und Versionsvergleich über die Versionsliste.

## Konsequenzen

- Barrierearm, ohne Frontend-Build nutzbar, vollständig testbar.
- Mehrstufige Abläufe (Workflows aus mehreren Agenten) lassen sich nicht grafisch modellieren. Agent-zu-Agent-Kommunikation wird über Regeln konfiguriert.
- Ein Canvas kann später als zusätzliche Ansicht auf dasselbe Datenmodell aufgesetzt werden.