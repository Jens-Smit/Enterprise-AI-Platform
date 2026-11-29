<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic;
use Symfony\AI\Platform\Bridge\Gemini;
use Symfony\AI\Platform\Bridge\Generic;
use Symfony\AI\Platform\Bridge\Mistral;
use Symfony\AI\Platform\Bridge\Ollama;
use Symfony\AI\Platform\Bridge\OpenAi;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Contract tests for every supported provider bridge (P1.4): each test feeds a native
 * provider HTTP response through the real bridge code and asserts the mapped result.
 * No real API keys, no network — deterministic and free.
 */
final class ProviderContractTest extends TestCase
{
    private const USER_MSG = 'Hallo';

    private function messages(): MessageBag
    {
        return new MessageBag(Message::ofUser(self::USER_MSG));
    }

    public function testOpenAiChatResultToolCallsUsageAndError(): void
    {
        $client = new MockHttpClient([
            self::json([
                'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-4o-mini',
                'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Antwort A', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 12, 'output_tokens' => 5, 'total_tokens' => 17],
            ]),
            self::json([
                'id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-4o-mini',
                'output' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'ask_agent', 'arguments' => '{"agent":"recht"}', 'status' => 'completed']],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 3, 'total_tokens' => 23],
            ]),
            new MockResponse((string) json_encode(['error' => ['message' => 'Bad key']]), ['http_code' => 401, 'response_headers' => ['content-type' => 'application/json']]),
            new MockResponse((string) json_encode(['error' => ['message' => 'Slow down']]), ['http_code' => 429, 'response_headers' => ['content-type' => 'application/json']]),
        ]);
        $platform = OpenAi\Factory::createPlatform('sk-test-key', $client);

        $text = $platform->invoke('gpt-4o-mini', $this->messages())->getResult();
        self::assertInstanceOf(TextResult::class, $text);
        self::assertSame('Antwort A', $text->getContent());
        self::assertSame(12, $text->getMetadata()->get('token_usage')->getPromptTokens());

        $tools = $platform->invoke('gpt-4o-mini', $this->messages())->getResult();
        self::assertInstanceOf(ToolCallResult::class, $tools);
        self::assertSame('ask_agent', $tools->getContent()[0]->getName());
        self::assertSame(['agent' => 'recht'], $tools->getContent()[0]->getArguments());

        $this->expectException(AuthenticationException::class);
        $platform->invoke('gpt-4o-mini', $this->messages())->getResult();
    }

    public function testAnthropicMessagesWithThinkingToolCallAndError(): void
    {
        $client = new MockHttpClient([
            self::json([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-4-5',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Ich überlege.', 'signature' => 'sig-abc'],
                    ['type' => 'text', 'text' => 'Antwort B'],
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ask_agent', 'input' => ['agent' => 'recht']],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 25, 'output_tokens' => 9],
            ]),
            new MockResponse((string) json_encode(['error' => ['message' => 'Bad key']]), ['http_code' => 401, 'response_headers' => ['content-type' => 'application/json']]),
        ]);
        $platform = Anthropic\Factory::createPlatform('test-key', $client);

        $result = $platform->invoke('claude-sonnet-4-5', $this->messages())->getResult();
        self::assertInstanceOf(MultiPartResult::class, $result);
        $classes = array_map(static fn ($p): string => $p::class, $result->getContent());
        self::assertContains(ThinkingResult::class, $classes);
        self::assertContains(TextResult::class, $classes);
        self::assertContains(ToolCallResult::class, $classes);
        $thinking = array_values(array_filter($result->getContent(), static fn ($p): bool => $p instanceof ThinkingResult))[0];
        self::assertSame('sig-abc', $thinking->getSignature());
        self::assertSame('Antwort B', $result->asText());
        $toolResult = $result->asToolCallResult();
        self::assertNotNull($toolResult);
        self::assertSame('ask_agent', $toolResult->getContent()[0]->getName());

        $this->expectException(AuthenticationException::class);
        $platform->invoke('claude-sonnet-4-5', $this->messages())->getResult();
    }

    public function testGeminiFunctionCallsAndError(): void
    {
        $client = new MockHttpClient([
            self::json([
                'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Antwort C'], ['functionCall' => ['name' => 'ask_agent', 'args' => ['agent' => 'recht']]]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 7, 'candidatesTokenCount' => 4],
            ]),
            new MockResponse((string) json_encode(['error' => ['message' => 'Slow down', 'code' => 429]]), ['http_code' => 429, 'response_headers' => ['content-type' => 'application/json']]),
        ]);
        $platform = Gemini\Factory::createPlatform('test-key', $client);

        $result = $platform->invoke('gemini-2.5-flash', $this->messages())->getResult();
        self::assertInstanceOf(MultiPartResult::class, $result);
        self::assertSame('Antwort C', $result->asText());
        $toolResult = $result->asToolCallResult();
        self::assertNotNull($toolResult);
        self::assertSame('ask_agent', $toolResult->getContent()[0]->getName());
        self::assertSame(['agent' => 'recht'], $toolResult->getContent()[0]->getArguments());

        $this->expectException(RateLimitExceededException::class);
        $platform->invoke('gemini-2.5-flash', $this->messages())->getResult();
    }

    public function testMistralToolCallingUsageAndError(): void
    {
        $client = new MockHttpClient([
            self::json([
                'id' => '123', 'object' => 'chat.completion', 'created' => 1, 'model' => 'mistral-small-latest',
                'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'ask_agent', 'arguments' => '{}']]]]]],
                'usage' => ['prompt_tokens' => 15, 'completion_tokens' => 2, 'total_tokens' => 17],
            ]),
            new MockResponse((string) json_encode(['message' => 'Quota exceeded']), ['http_code' => 429, 'response_headers' => ['content-type' => 'application/json']]),
        ]);
        $platform = Mistral\Factory::createPlatform('test-key', $client);

        $result = $platform->invoke('mistral-small-latest', $this->messages())->getResult();
        self::assertInstanceOf(ToolCallResult::class, $result);
        self::assertSame('ask_agent', $result->getContent()[0]->getName());

        $this->expectException(RateLimitExceededException::class);
        $platform->invoke('mistral-small-latest', $this->messages())->getResult();
    }

    public function testOllamaChatAndEmbeddingsAndError(): void
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $path = parse_url($url, \PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/api/show')) {
                $model = json_decode((string) ($options['body'] ?? ''), true)['model'] ?? '';

                return match ($model) {
                    'llama3.1' => ProviderContractTest::json(['capabilities' => ['completion', 'tools']]),
                    'nomic-embed-text' => ProviderContractTest::json(['capabilities' => ['embedding']]),
                    default => new MockResponse((string) json_encode(['error' => 'model not found']), ['http_code' => 404, 'response_headers' => ['content-type' => 'application/json']]),
                };
            }
            if (str_ends_with($path, '/api/chat')) {
                return ProviderContractTest::json(['model' => 'llama3.1', 'created_at' => '2026-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => 'Antwort D'], 'done' => true, 'prompt_eval_count' => 10, 'eval_count' => 4]);
            }
            if (str_ends_with($path, '/api/embed')) {
                return ProviderContractTest::json(['model' => 'nomic-embed-text', 'embeddings' => [[0.1, 0.2, 0.3]]]);
            }

            return new MockResponse('{}');
        }, 'http://ollama:11434');
        $platform = Ollama\Factory::createPlatform('http://ollama:11434', null, $client);

        $result = $platform->invoke('llama3.1', $this->messages())->getResult();
        self::assertInstanceOf(TextResult::class, $result);
        self::assertSame('Antwort D', $result->getContent());

        $vector = $platform->invoke('nomic-embed-text', 'Beispieltext')->getResult();
        self::assertInstanceOf(VectorResult::class, $vector);
        self::assertSame([0.1, 0.2, 0.3], $vector->getContent()[0]->getData());

        $this->expectException(\Symfony\AI\Platform\Exception\ModelNotFoundException::class);
        $this->expectExceptionMessage('No provider found');
        $platform->invoke('unknown-model', $this->messages())->getResult();
    }

    public function testGenericOpenAiCompatibleResponseWithoutOptionalFields(): void
    {
        $client = new MockHttpClient([
            self::json([
                'id' => 'x', 'object' => 'chat.completion', 'created' => 1, 'model' => 'custom-model',
                'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Antwort E']]],
            ]),
        ]);
        $platform = Generic\Factory::createPlatform('https://compat.example.test', null, $client);

        $result = $platform->invoke('custom-model', $this->messages())->getResult();
        self::assertInstanceOf(TextResult::class, $result);
        self::assertSame('Antwort E', $result->getContent());
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): MockResponse
    {
        return new MockResponse((string) json_encode($data, \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }
}
