<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Shared request log of {@see MockLlmHttpClient} (shared between clones created by withOptions()).
 */
final class MockLlmRecorder
{
    /** @var list<array{method: string, url: string, body: array<string, mixed>, headers: array<string, string>}> */
    public array $requests = [];

    /**
     * @return list<array{method: string, url: string, body: array<string, mixed>, headers: array<string, string>}>
     */
    public function chatRequests(): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => str_contains($r['url'], '/chat/completions')));
    }

    /** Concatenated content of all messages sent in chat requests. */
    public function sentText(): string
    {
        $text = '';
        foreach ($this->chatRequests() as $request) {
            foreach ($request['body']['messages'] ?? [] as $message) {
                $text .= "\n".(\is_string($message['content'] ?? null) ? $message['content'] : json_encode($message['content'] ?? ''));
            }
        }

        return $text;
    }

    public function clear(): void
    {
        $this->requests = [];
    }
}
