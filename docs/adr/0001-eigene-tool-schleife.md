# ADR 0001: Eigene Tool-Schleife statt Symfony-AI-Agent-Komponente

## Kontext

Symfony AI bringt eine Agent-Komponente mit Tool-Aufrufen mit. Die Plattform muss vor **jeder** Werkzeugausführung jedoch fachliche Prüfungen durchführen: Ist das Werkzeug dem Agenten zugewiesen? Erfüllen die Argumente das JSON-Schema? Hat der Benutzer die nötigen Rechte? Braucht die Aktion eine menschliche Freigabe? Außerdem muss sie jede Ausführung mit Status in der Unterhaltung protokollieren und Ergebnisse kürzen.

## Entscheidung

`AgentRunner` steuert die Schleife selbst: Modellaufruf über `LlmGateway`, Auswertung der Tool-Calls, Ausführung über `ToolExecutor`, Rückgabe der Ergebnisse an das Modell, Abbruch nach `maxToolIterations`. Von Symfony AI werden nur Plattform-Bridges, Nachrichtenmodell und Tool-Call-Strukturen genutzt.

## Konsequenzen

- Alle Sicherheitsprüfungen liegen an einer Stelle (`ToolExecutor`) und sind getestet.
- Freigabepflichtige Werkzeuge erzeugen eine `ApprovalRequest`, statt auszuführen; das Modell erhält eine entsprechende Rückmeldung.
- Komfortfunktionen der Agent-Komponente (z. B. Memory, Streaming-Tools) stehen nicht automatisch zur Verfügung.