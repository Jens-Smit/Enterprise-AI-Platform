# Handbuch für Unternehmensadministratoren

Dieses Handbuch beschreibt die Einrichtung und Pflege eines Unternehmens (Mandanten) in der Plattform. Die Menüpunkte stehen in der Seitenleiste unter *Administration*; welche davon sichtbar sind, hängt von Ihren Berechtigungen ab.

## Rollen und Berechtigungen

Jede Rolle besteht aus Berechtigungen und einem **Geltungsbereich**:

- *Gesamtes Unternehmen*: Die Berechtigung gilt überall.
- *Nur eigene Organisationseinheiten (inkl. Untereinheiten)*: Die Berechtigung gilt für die Einheiten, denen die Person angehört, und deren Untereinheiten.

| Berechtigung | Erlaubt |
|---|---|
| Unternehmenseinstellungen verwalten | MFA-Pflicht, Vier-Augen-Prinzip, Aufbewahrung, Budget, E-Mail-Domains, Zeitzone |
| Organisationsstruktur verwalten | Einheiten anlegen, umbenennen, verschieben, Budgets setzen |
| Benutzer verwalten | Benutzer anlegen, einladen, deaktivieren, MFA zurücksetzen, Rollen zuweisen |
| Rollen und Berechtigungen verwalten | eigene Rollen anlegen und bearbeiten |
| LLM-Provider, Modelle und API-Schlüssel verwalten | Provider, Modelle, Schlüssel, Freigaben, Verbindungstest |
| Agenten erstellen und bearbeiten | Agent-Builder, Testchat, zur Prüfung einreichen |
| Agenten prüfen und freigeben | Agenten veröffentlichen oder zurückweisen |
| Wissensdatenbanken und Dokumente verwalten | Wissensdatenbanken, Uploads, Dokumentrechte, Neuindizierung |
| Wissensvorschläge prüfen und freigeben | Vorschläge übernehmen (auch bearbeitet) oder ablehnen |
| Freigabeanfragen entscheiden | E-Mail-Versand und Agent-zu-Agent-Anfragen freigeben |
| Regeln für Agent-zu-Agent-Kommunikation verwalten | Kommunikationsregeln |
| Audit-Protokoll lesen | Audit-Log, Integritätsprüfung, CSV-Export |
| Aggregierte Nutzungsstatistiken lesen | Token-Verbrauch und Kosten |
| Fremde Gespräche mit Begründung einsehen | Gesprächseinsicht (wird protokolliert und der betroffenen Person angezeigt) |

Bei der Anlage eines Unternehmens entstehen Standardrollen, darunter die Systemrolle **Unternehmensadministrator** mit allen Berechtigungen. Diese Rolle ist nicht bearbeitbar, und mindestens eine aktive Person, die sich bereits angemeldet hat, muss sie immer besitzen. Rollen, die administrative Berechtigungen enthalten, erzwingen die Zwei-Faktor-Anmeldung.

Sie können nur Rollen vergeben oder anlegen, deren Berechtigungen Sie selbst im jeweiligen Geltungsbereich besitzen. Eigene Rollen und das eigene Konto können Sie nicht ändern; das erledigt eine zweite berechtigte Person.

## Benutzer

Mit aktiviertem OIDC-SSO (Betriebskonfiguration, siehe `docs/operations.md`) melden sich Benutzer über den zentralen Anbieter an. Neue Konten entstehen automatisch im konfigurierten Mandanten mit der konfigurierten Standardrolle; die Rollenzuweisung danach folgt den gewohnten Regeln.

*Administration → Benutzer → Neuer Benutzer*: Name, E-Mail, primäre Einheit, weitere Einheiten, Rollen. Die Person erhält eine Einladung (gültig 7 Tage; Links zum Zurücksetzen des Passworts 1 Stunde) und setzt ihr Passwort selbst; Passwörter werden nie per E-Mail verschickt. Abgelaufene Einladungen lassen sich erneut senden.

Deaktivierte Benutzer werden sofort abgemeldet. Beim Löschen eines Benutzers werden seine Unterhaltungen gelöscht. Audit-Einträge bleiben erhalten (append-only).

## KI-Provider und Modelle

1. *Administration → KI-Provider → Neuer Provider*: Typ (OpenAI, Anthropic, Google Gemini, Mistral, Ollama, OpenAI-kompatibel), Basis-URL (bei Ollama/kompatiblen Endpunkten), API-Schlüssel.
2. **Datenfluss dokumentieren:** Datenregion, Vertragsnotizen (AVV/DPA, Aufbewahrung, Training) und ob der Provider **personenbezogene und vertrauliche Daten** verarbeiten darf. Dieses Kennzeichen wird technisch durchgesetzt (siehe unten). Prüfen Sie Verträge und Anbieterbedingungen selbst; die Plattform kann sie nicht garantieren.
3. Optional **auf Einheiten beschränken**: Dann dürfen nur Agenten und Wissensdatenbanken dieser Einheiten (inkl. Untereinheiten) den Provider nutzen, und nur Benutzer aus diesen Einheiten mit ihm chatten.
4. **Freigeben** und **aktivieren**. Nicht freigegebene oder deaktivierte Provider verarbeiten keine Daten.
5. Modelle hinzufügen: Chat-Modelle für Agenten, Embedding-Modelle für die semantische Suche. Optional mit Preisen pro 1 Mio. Token für die Kostenübersicht.
6. **Verbindung testen** beim Modell. Bei Fehlern zeigt der Test die technische Ursache an.

Gespeicherte API-Schlüssel werden nie wieder angezeigt. Zum Ersetzen geben Sie einen neuen ein, zum Entfernen setzen Sie das Häkchen „Gespeicherten Schlüssel entfernen“.

## Wissensdatenbanken

- **Zuständige Einheit:** Mitglieder dieser Einheit (inkl. Untereinheiten) dürfen lesen. Zusätzliche lesende Einheiten sind möglich. Ohne Einheit lesen alle im Unternehmen.
- **Einstufung der Inhalte:** die höchste Datenkategorie, die vorkommt. Bei *Personenbezogen* oder *Vertraulich* gilt:
  - Indizierung nur mit einem Embedding-Modell, dessen Provider für personenbezogene Daten freigegeben ist (sonst Formularfehler bzw. Indizierungsfehler).
  - Agenten mit nicht freigegebenem Chat-Provider lassen sich mit dieser Wissensdatenbank nicht veröffentlichen. Ändert sich die Freigabe später, lässt der Agent die Wissensdatenbank bei Anfragen weg.
  - Wissensvorschläge der Kategorien *Personenbezogen*/*Vertraulich* können nur in entsprechend eingestufte Wissensdatenbanken übernommen werden.
- **Dokumentrechte:** Einzelne Dokumente lassen sich auf Einheiten beschränken. Die Beschränkung wirkt sofort in der Suche, ohne Neuindizierung. Agenten finden nur, was der fragende Benutzer lesen darf.
- **Widerrufen** entfernt ein Dokument aus der Suche, ohne es zu löschen; **Löschen** entfernt Datei und Abschnitte endgültig.
- Unterstützte Formate: PDF, DOCX, ODT, TXT, Markdown, CSV, HTML. Maximale Größe: `APP_UPLOAD_MAX_BYTES`. Gescannte PDFs ohne Textebene werden automatisch per OCR gelesen (im Betrieb aktiviert); Dokumente mit OCR-Text sind entsprechend markiert.
- **Automatische Vorabprüfung personenbezogener Daten:** Beim Indizieren wird der extrahierte Text auf strukturelle Muster geprüft (E-Mail, IBAN, Kreditkarten, Telefonnummern, Sozialversicherungs-/Steuernummern, IP-Adressen). Die Dokumentansicht zeigt die Anzahl der Funde je Kategorie als Warnhinweis — nie die Werte selbst. Die Prüfung ist ein Hinweis: Prüfen Sie Einstufung, Dokumentrechte und Sichtbarkeit; die menschliche Entscheidung bleibt maßgeblich.

## Agenten

Ein Agent besteht aus Name, Kürzel, zuständiger Einheit, Chat-Modell, Systemanweisung, Temperatur, maximaler Antwortlänge, Wissensdatenbanken (mit Anzahl der Treffer), Werkzeugen, maximaler Anzahl an Werkzeug-Runden, optionalem monatlichem Token-Limit und den Einheiten, die ihn nutzen dürfen (leer = alle).

Ablauf:

1. **Entwurf** bearbeiten und mit *In Testphase übernehmen* in den Status **Test** bringen. Der Testchat nutzt immer den aktuellen Entwurf.
2. **Zum Review einreichen.** Die Plattform prüft Modell, Provider-Freigaben, Einstufungen und Werkzeuge.
3. Eine **zweite Person** mit der Berechtigung „Agenten prüfen und freigeben“ wählt *Freigeben und aktivieren* oder *Zurückweisen* (mit Kommentar). Bei aktivem Vier-Augen-Prinzip darf weder die einreichende noch die zuletzt bearbeitende Person freigeben.
4. Die Freigabe erzeugt eine unveränderliche **Version**. Spätere Änderungen erfolgen in einem neuen Entwurf (*Neue Überarbeitung beginnen*); bis zur nächsten Freigabe bedient die bisherige Version alle Chats.
5. **Zurückziehen** archiviert den Agenten und nimmt ihn aus dem Chat. *Wieder als Entwurf öffnen* startet den Ablauf neu.

Ältere Versionen lassen sich ansehen und als neuer Entwurf wiederherstellen.

### Werkzeuge

| Werkzeug | Wirkung | Kontrolle |
|---|---|---|
| `knowledge_search` | gezielte Suche in den Wissensdatenbanken des Agenten | Dokumentrechte des Benutzers, Einstufung |
| `current_datetime` | aktuelles Datum/Uhrzeit in der Zeitzone des Unternehmens | – |
| `propose_knowledge` | Wissensvorschlag anlegen | menschliche Prüfung vor Übernahme |
| `send_email` | E-Mail versenden | nur an erlaubte Domains (*Einstellungen*), immer mit Freigabe |
| `ask_agent` | anderen Agenten befragen | nur mit passender Kommunikationsregel |

## Agent-zu-Agent-Kommunikation

*Administration → Agenten-Kommunikation → Neue Regel*: Quelle (Agent oder Einheit), Zielagent, Zweck, erlaubte Datenkategorien, Freigabepflicht, Protokollierung des Inhalts, Gültigkeit bis. Ohne passende, gültige Regel wird jede Anfrage abgelehnt. Der Zielagent kann selbst keine weiteren Agenten befragen.

## Freigaben

Unter *Freigaben* sehen Personen mit der Berechtigung „Freigabeanfragen entscheiden“ die offenen Anfragen ihrer Einheiten (bzw. aller Einheiten bei unternehmensweitem Geltungsbereich). Eigene Anfragen können nicht selbst entschieden werden. Nach der Freigabe führt die Plattform die Aktion aus, z. B. den E-Mail-Versand.

## Einstellungen

| Einstellung | Wirkung |
|---|---|
| MFA für alle Benutzer | Erzwingt die Zwei-Faktor-Anmeldung für alle, nicht nur für Administratoren. |
| Vier-Augen-Prinzip | Agenten-Freigabe durch eine zweite Person. |
| Aufbewahrung von Unterhaltungen | Ältere Unterhaltungen werden beim täglichen Wartungslauf gelöscht (leer = unbegrenzt). |
| Monatliches Token-Budget | Obergrenze für das ganze Unternehmen; zusätzlich pro Einheit und pro Agent möglich. |
| Erlaubte E-Mail-Domains | Empfänger-Domains für `send_email`. |
| Zeitzone | Anzeige von Zeiten, `current_datetime` und Monatsgrenzen der Budgets. |

## Audit und Gesprächseinsicht

*Audit-Log* zeigt alle sicherheitsrelevanten Aktionen mit Filter, Integritätsprüfung und CSV-Export. *Gesprächseinsicht* erlaubt das Lesen fremder Unterhaltungen nur mit Begründung. Jede Einsicht wird protokolliert, und die betroffene Person sieht sie unter *Mein Konto → Einsichtnahmen anzeigen*.

## Rechte der Benutzer

Unter *Mein Konto* können alle Benutzer ihr Passwort ändern, MFA einrichten, ihre Daten exportieren (JSON mit Profil, Unterhaltungen inkl. Quellen und eigenen Freigabeanfragen) und Einsichtnahmen in ihre Unterhaltungen einsehen. Eigene Unterhaltungen lassen sich jederzeit löschen.