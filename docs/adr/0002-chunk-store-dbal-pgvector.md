# ADR 0002: Chunk-Speicher per DBAL in PostgreSQL/pgvector

## Kontext

Wissensabschnitte brauchen Volltextsuche, Vektorsuche und Rechteprüfung auf Dokumentebene in **einer** Abfrage. Ein separater Vektorspeicher (z. B. der Store von Symfony AI oder eine eigene Vektordatenbank) müsste Rechte und Mandanten parallel pflegen. Das wäre eine zusätzliche Fehlerquelle für Datenlecks. Mandanten können außerdem Embedding-Modelle mit unterschiedlicher Dimension wählen.

## Entscheidung

Abschnitte liegen in der Tabelle `knowledge_chunk` (Spalte `embedding vector` ohne feste Dimension, `tsvector` mit GIN-Index). Zugriff erfolgt per DBAL (`ChunkStore`), nicht über das ORM. Die Suche filtert in SQL nach Mandant, Wissensdatenbank, Dokumentstatus und Dokumentrechten des Benutzers. Volltext- und Vektor-Rangfolgen werden per Reciprocal Rank Fusion kombiniert.

## Konsequenzen

- Rechte werden in derselben Abfrage durchgesetzt, die die Inhalte liefert. Unberechtigte Abschnitte verlassen die Datenbank nie.
- Ein Backup umfasst alles; es gibt keinen zweiten Speicher, der synchron gehalten werden muss.
- Die Spalte bleibt ohne feste Dimension; statt Partitionierung trägt seit 1.1 ein partieller Ausdrucksindex pro Dimension die ANN-Suche: `hnsw_embedding_<dims>` über `(embedding::vector(<dims>)) vector_cosine_ops WHERE embedding_dims = <dims>`, erzeugt ab einer Chunk-Schwelle durch `app:vector:ensure-indexes`. Unterhalb der Schwelle (und ohne Index) vergleicht die Vektorsuche exakt innerhalb der freigegebenen Wissensdatenbanken; die Abfrage schaltet automatisch auf den Index-Ausdruck um, sobald der Index existiert (vom Planner per EXPLAIN verifiziert).