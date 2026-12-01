<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Deterministic stand-in for OpenAI-compatible provider APIs (chat completions + embeddings),
 * used in the test environment instead of the real network. The application code under test
 * (Symfony AI bridges, LlmGateway, tool loop) runs unchanged; only the HTTP transport is replaced.
 *
 * Behaviour of /chat/completions:
 *  - "[tool:<name> <json>]" in the last user message → returns a tool call if the tool was offered
 *  - "[fail]" in the last user message → HTTP 500 whose body echoes the Authorization header
 *    (to verify that API keys are redacted from error messages)
 *  - after a tool message → "Werkzeugergebnis: <content>"
 *  - otherwise → "Antwort: <last user message>"
 */
final class MockLlmHttpClient extends MockHttpClient
{
    public readonly MockLlmRecorder $recorder;

    public function __construct()
    {
        $recorder = new MockLlmRecorder();
        $this->recorder = $recorder;
        parent::__construct(static fn (string $method, string $url, array $options): MockResponse => self::respond($recorder, $method, $url, $options), 'https://mock.invalid');
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function respond(MockLlmRecorder $recorder, string $method, string $url, array $options): MockResponse
    {
        $raw = $options['body'] ?? '';
        $body = \is_string($raw) && '' !== $raw ? json_decode($raw, true, 512, \JSON_THROW_ON_ERROR) : [];
        $headers = [];
        foreach ($options['headers'] ?? [] as $header) {
            if (\is_string($header) && str_contains($header, ':')) {
                [$name, $value] = explode(':', $header, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }
        $recorder->requests[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];

        if (str_ends_with(parse_url($url, \PHP_URL_PATH) ?: '', '/embeddings')) {
            $inputs = \is_array($body['input'] ?? null) ? $body['input'] : [(string) ($body['input'] ?? '')];

            return self::json([
                'object' => 'list',
                'data' => array_map(static fn (int $i, string $text): array => ['object' => 'embedding', 'index' => $i, 'embedding' => self::embedding($text)], array_keys($inputs), $inputs),
                'model' => $body['model'] ?? 'mock',
                'usage' => ['prompt_tokens' => 8, 'total_tokens' => 8],
            ]);
        }

        $messages = \is_array($body['messages'] ?? null) ? $body['messages'] : [];
        $last = [] !== $messages ? $messages[array_key_last($messages)] : [];
        $lastContent = \is_string($last['content'] ?? null) ? $last['content'] : json_encode($last['content'] ?? '');
        $offered = array_map(static fn (array $t): string => (string) ($t['function']['name'] ?? ''), \is_array($body['tools'] ?? null) ? $body['tools'] : []);

        if ('user' === ($last['role'] ?? null) && str_contains((string) $lastContent, '[fail]')) {
            return new MockResponse(json_encode(['error' => ['message' => 'Upstream failure for key '.($headers['authorization'] ?? '-')]], \JSON_THROW_ON_ERROR), ['http_code' => 500, 'response_headers' => ['content-type' => 'application/json']]);
        }
        if ('user' === ($last['role'] ?? null) && preg_match('/\[tool:([\w.\-]+)(?:\s+(\{.*\}))?\]/s', (string) $lastContent, $m) && \in_array($m[1], $offered, true)) {
            return self::json(self::completion($body, null, [['id' => 'call_'.\count($recorder->requests), 'type' => 'function', 'function' => ['name' => $m[1], 'arguments' => $m[2] ?? '{}']]]));
        }
        if ('tool' === ($last['role'] ?? null)) {
            return self::json(self::completion($body, 'Werkzeugergebnis: '.mb_substr((string) $lastContent, 0, 500)));
        }

        return self::json(self::completion($body, 'Antwort: '.mb_substr((string) $lastContent, 0, 500)));
    }

    /**
     * @param array<string, mixed>            $body
     * @param list<array<string, mixed>>|null $toolCalls
     *
     * @return array<string, mixed>
     */
    private static function completion(array $body, ?string $content, ?array $toolCalls = null): array
    {
        $message = ['role' => 'assistant', 'content' => $content];
        if (null !== $toolCalls) {
            $message['tool_calls'] = $toolCalls;
        }

        return [
            'id' => 'cmpl-mock',
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $body['model'] ?? 'mock',
            'choices' => [['index' => 0, 'finish_reason' => null === $toolCalls ? 'stop' : 'tool_calls', 'message' => $message]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120],
        ];
    }

    /**
     * Bag-of-words hashing embedding: texts sharing words get similar vectors.
     *
     * @return list<float>
     */
    public static function embedding(string $text, int $dims = 32): array
    {
        $vector = array_fill(0, $dims, 0.0);
        preg_match_all('/\w+/u', mb_strtolower($text), $words);
        foreach ($words[0] as $word) {
            $vector[hexdec(substr(md5($word), 0, 7)) % $dims] += 1.0;
        }
        $norm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $vector))) ?: 1.0;

        return array_values(array_map(static fn (float $v): float => $v / $norm, $vector));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }
}
