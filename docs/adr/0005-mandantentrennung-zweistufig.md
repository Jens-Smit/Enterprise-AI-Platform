# ADR 0005: Zweistufige Mandantentrennung in einer gemeinsamen Datenbank

## Kontext

Optionen waren eine Datenbank pro Mandant, ein Schema pro Mandant, PostgreSQL Row Level Security oder eine gemeinsame Datenbank mit Mandantenspalte.

## Entscheidung

Eine gemeinsame Datenbank mit `tenant_id` auf allen mandantengebundenen Tabellen. Die Trennung erfolgt (1) explizit in jeder Abfrage (`findOneForTenant`, Mandant als Parameter in DBAL-Abfragen) und (2) implizit durch einen Doctrine-SQL-Filter, der für alle Anfragen angemeldeter Mandantenbenutzer aktiv ist. Funktionale Tests rufen jede Route mit IDs eines fremden Mandanten auf.

## Konsequenzen

- Einfacher Betrieb (eine Datenbank, ein Migrationslauf, ein Backup).
- Fehler in einer Ebene werden von der anderen abgefangen.
- Keine Isolation auf Datenbankebene. Für Mandanten mit Anforderung an physische Trennung ist eine eigene Installation vorgesehen (die Plattform ist leichtgewichtig genug dafür).