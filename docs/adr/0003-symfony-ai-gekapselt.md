# ADR 0003: Symfony AI 0.15 nur hinter einem Gateway

## Kontext

Symfony AI liefert einheitliche Bridges für OpenAI, Anthropic, Gemini, Mistral, Ollama und OpenAI-kompatible Endpunkte. Vor Version 1.0 gibt es aber keine Rückwärtskompatibilitätsgarantie.

## Entscheidung

Nur `App\Ai\LlmGateway` und `App\Ai\PlatformFactory` verwenden Symfony-AI-Klassen für Modellaufrufe. Der Rest der Anwendung arbeitet mit eigenen Typen (`LlmModel`, `LlmException`, Ergebnisarrays). Fehler der Bridges werden dort in verständliche, schlüsselfreie Meldungen übersetzt. Der HTTP-Client jedes Providers kommt aus `ProviderHttpClientFactory` (Timeout, SSRF-Schutz).

## Konsequenzen

- Ein Update von Symfony AI betrifft im Normalfall zwei Klassen.
- Funktionen, die das Gateway nicht abbildet (z. B. Bild-Eingaben), sind nicht verfügbar, bis sie dort ergänzt werden. Streaming ist seit 1.1 im Gateway abgebildet (`LlmGateway::chatStream()`, siehe [ADR 0006](0006-streaming-ueber-das-gateway.md)).
- Tests ersetzen nur den HTTP-Transport (`MockLlmHttpClient`). Die echten Bridges laufen also auch in den Tests.