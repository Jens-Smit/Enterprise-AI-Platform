<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\LlmGateway;
use App\Ai\PlatformFactory;
use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\Tenant;
use App\Enum\ModelKind;
use App\Enum\ProviderType;
use App\Security\Crypto\SecretBox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

/**
 * P1.1: multi-part provider results must be processed loss-free. Thinking blocks and
 * provider signatures stay in the technical message history (Message::ofAssistant),
 * but never leak into the user-facing answer text.
 */
final class LlmGatewayResultTest extends TestCase
{
    private LlmProvider $provider;

    private LlmModel $model;

    protected function setUp(): void
    {
        $tenant = new Tenant('Firma', 'firma');
        $this->provider = new LlmProvider($tenant, 'P', ProviderType::OpenAiCompatible);
        $this->model = new LlmModel($this->provider, 'test-model', ModelKind::Chat, 'Testmodell');
    }

    public function testMultiPartResultKeepsThinkingAndToolCallParts(): void
    {
        $parts = [
            new ThinkingResult('geheime überlegungen', 'sig-123'),
            new TextResult('Sichtbare Antwort.'),
            new ToolCallResult([new ToolCall('call_1', 'ask_agent', ['agent' => 'recht'])]),
        ];
        $result = new \Symfony\AI\Platform\Result\MultiPartResult($parts);

        $response = $this->gateway($result)->chat($this->model, new MessageBag(Message::ofUser('Frage')));

        self::assertSame('Sichtbare Antwort.', $response->text);
        self::assertCount(1, $response->toolCalls);
        self::assertCount(3, $response->rawParts, 'thinking, text and tool call parts must all be preserved');
        self::assertContainsOnlyInstancesOf(ResultInterface::class, $response->rawParts);

        $assistant = Message::ofAssistant(...$response->rawParts);
        $classes = array_map(static fn ($c): string => $c::class, $assistant->getContent());
        self::assertContains(\Symfony\AI\Platform\Message\Content\Thinking::class, $classes);
        self::assertContains(\Symfony\AI\Platform\Message\Content\Text::class, $classes);
        self::assertContains(ToolCall::class, $classes);
    }

    public function testTextOnlyResultIsPassedThrough(): void
    {
        $response = $this->gateway(new TextResult('Klar.'))->chat($this->model, new MessageBag(Message::ofUser('Frage')));

        self::assertSame('Klar.', $response->text);
        self::assertSame([], $response->toolCalls);
        self::assertCount(1, $response->rawParts);
    }

    public function testToolCallOnlyResultIsPassedThrough(): void
    {
        $call = new ToolCall('call_1', 'ask_agent', ['agent' => 'recht']);
        $response = $this->gateway(new ToolCallResult([$call]))->chat($this->model, new MessageBag(Message::ofUser('Frage')));

        self::assertSame('', $response->text);
        self::assertSame([$call], $response->toolCalls);
    }

    public function testThinkingContentNeverLeaksIntoAnswerText(): void
    {
        $parts = [
            new ThinkingResult('interne überlegung mit signatur', 'sig-1'),
            new TextResult('Antwort.'),
        ];
        $response = $this->gateway(new \Symfony\AI\Platform\Result\MultiPartResult($parts))->chat($this->model, new MessageBag(Message::ofUser('Frage')));

        self::assertSame('Antwort.', $response->text);
        self::assertStringNotContainsString('überlegung', $response->text);
    }

    public function testUnsupportedResultTypeFailsLoudly(): void
    {
        $binary = new \Symfony\AI\Platform\Result\BinaryResult('daten', 'application/octet-stream');

        $this->expectException(\App\Ai\LlmException::class);
        $this->expectExceptionMessage('Unerwarteter Antworttyp');
        $this->gateway($binary)->chat($this->model, new MessageBag(Message::ofUser('Frage')));
    }

    private function gateway(ResultInterface $result): LlmGateway
    {
        $converter = new class($result) implements \Symfony\AI\Platform\ResultConverterInterface {
            public function __construct(private readonly ResultInterface $result)
            {
            }

            public function supports(Model $model): bool
            {
                return true;
            }

            public function convert(\Symfony\AI\Platform\Result\RawResultInterface $rawResult, array $options = []): ResultInterface
            {
                return $this->result;
            }

            public function getTokenUsageExtractor(): ?\Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface
            {
                return null;
            }
        };

        $platform = new class($converter) implements PlatformInterface {
            public function __construct(private readonly \Symfony\AI\Platform\ResultConverterInterface $converter)
            {
            }

            public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
            {
                return new DeferredResult($this->converter, new \Symfony\AI\Platform\Result\InMemoryRawResult());
            }

            public function getModelCatalog(): ModelCatalogInterface
            {
                throw new \LogicException('not needed');
            }
        };

        $factory = new class($platform) extends PlatformFactory {
            public function __construct(private readonly PlatformInterface $platform)
            {
            }

            public function create(LlmProvider $provider): PlatformInterface
            {
                return $this->platform;
            }

            public function reset(): void
            {
            }
        };

        $secretBox = new SecretBox('');
        $modelRepo = null;

        return new LlmGateway($factory, $secretBox, new NullLogger());
    }
}
