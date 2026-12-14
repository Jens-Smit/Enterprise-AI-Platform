# Architekturentscheidungen (ADR)

| Nr. | Entscheidung | Status |
|---|---|---|
| [0001](0001-eigene-tool-schleife.md) | Eigene Tool-Schleife statt Symfony-AI-Agent-Komponente | angenommen |
| [0002](0002-chunk-store-dbal-pgvector.md) | Chunk-Speicher per DBAL in PostgreSQL/pgvector | angenommen |
| [0003](0003-symfony-ai-gekapselt.md) | Symfony AI 0.15 nur hinter einem Gateway | angenommen |
| [0004](0004-formular-statt-canvas.md) | Formularbasierter Agent-Builder statt Drag-and-drop-Canvas | angenommen |
| [0005](0005-mandantentrennung-zweistufig.md) | Zweistufige Mandantentrennung in einer gemeinsamen Datenbank | angenommen |
| [0006](0006-streaming-ueber-das-gateway.md) | Streaming der Antworten über das Gateway (SSE) | angenommen |
| [0007](0007-betriebsfeatures-ohne-sdks.md) | Betriebs- und Auth-Funktionen (S3, Metriken, OIDC) ohne SDK-Abhängigkeiten | angenommen |

Format: Kontext – Entscheidung – Konsequenzen.