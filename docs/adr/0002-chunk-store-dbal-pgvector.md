# ADR 0002: Chunk-Speicher per DBAL in PostgreSQL/pgvector

## Kontext

Wissensabschnitte brauchen Volltextsuche, Vektorsuche und Rechteprüfung auf Dokumentebene in **einer** Abfrage. Ein separater Vektorspeicher (z. B. der Store von Symfony AI oder eine eigene Vektordatenbank) müsste Rechte und Mandanten parallel pflegen. Das wäre eine zusätzliche Fehlerquelle für Datenlecks. Mandanten können außerdem Embedding-Modelle mit unterschiedlicher Dimension wählen.

## Entscheidung

Abschnitte liegen in der Tabelle `knowledge_chunk` (Spalte `embedding vector` ohne feste Dimension, `tsvector` mit GIN-Index). Zugriff erfolgt per DBAL (`ChunkStore`), nicht über das ORM. Die Suche filtert in SQL nach Mandant, Wissensdatenbank, Dokumentstatus und Dokumentrechten des Benutzers. Volltext- und Vektor-Rangfolgen werden per Reciprocal Rank Fusion kombiniert.

## Konsequenzen

- Rechte werden in derselben Abfrage durchgesetzt, die die Inhalte liefert. Unberechtigte Abschnitte verlassen die Datenbank nie.
- Ein Backup umfasst alles; es gibt keinen zweiten Speicher, der synchron gehalten werden muss.
- Ohne feste Dimension ist kein HNSW/IVFFlat-Index möglich. Die Vektorsuche vergleicht exakt innerhalb der freigegebenen Wissensdatenbanken; das ist für Zehntausende Abschnitte pro Anfrage schnell genug. Für sehr große Bestände wäre eine Partitionierung nach Embedding-Modell mit festen Dimensionen und HNSW-Indizes der nächste Schritt.