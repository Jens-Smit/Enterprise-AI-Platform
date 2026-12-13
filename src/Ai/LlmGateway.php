<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Enum\ModelKind;
use App\Enum\ProviderType;
use App\Security\Crypto\DecryptionException;
use App\Security\Crypto\SecretBox;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;

/**
 * Single entry point for all model invocations. Translates provider specific failures
 * into LlmException with messages that never contain secrets.
 */
class LlmGateway
{
    public function __construct(
        private readonly PlatformFactory $platforms,
        private readonly SecretBox $secretBox,
        #[Autowire(service: 'monolog.logger.ai')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<Tool> $tools
     */
    public function chat(LlmModel $model, MessageBag $messages, ?float $temperature = null, ?int $maxTokens = null, array $tools = []): ChatResponse
    {
        $options = $this->chatOptions($model, $temperature, $maxTokens, $tools);

        return $this->guard($model->getProvider(), function () use ($model, $messages, $options): ChatResponse {
            $result = $this->platforms->create($model->getProvider())->invoke(self::modelName($model), $messages, $options)->getResult();
            [$prompt, $completion] = $this->tokenUsage($result);

            $text = '';
            $toolCalls = [];
            $parts = [];
            if ($result instanceof TextResult) {
                $text = $result->getContent();
                $parts = [$result];
            } elseif ($result instanceof ToolCallResult) {
                $toolCalls = $result->getContent();
                $parts = [$result];
            } elseif ($result instanceof MultiPartResult) {
                $text = $result->asText();
                $toolResult = $result->asToolCallResult();
                $toolCalls = null !== $toolResult ? $toolResult->getContent() : [];
                // Keep every part (thinking blocks with their provider signatures included):
                // Message::ofAssistant() maps the full result back into the conversation
                // history; dropping parts would corrupt multi-step tool-call reasoning.
                // Thinking content never reaches ChatResponse::text (asText() is text only).
                foreach ($result->getContent() as $part) {
                    $parts[] = $part;
                }
            } else {
                throw new LlmException(\sprintf('Unerwarteter Antworttyp des Modells (%s).', get_debug_type($result)));
            }

            return new ChatResponse($text, array_values($toolCalls), $prompt, $completion, $parts);
        });
    }

    /**
     * Same invocation as {@see self::chat()}, but the answer tokens are streamed from the
     * provider (Symfony AI "stream" option). The HTTP request starts when the returned
     * response is first iterated; provider failures are raised as {@see LlmException}
     * during that iteration, never inside the constructor. Tool calls and token usage
     * are available once the deltas have been consumed, so the bounded tool loop,
     * budgets and usage accounting work exactly like in the non-streaming path.
     *
     * @param list<Tool> $tools
     */
    public function chatStream(LlmModel $model, MessageBag $messages, ?float $temperature = null, ?int $maxTokens = null, array $tools = []): StreamedChatResponse
    {
        $options = $this->chatOptions($model, $temperature, $maxTokens, $tools);
        $options['stream'] = true;

        $provider = $model->getProvider();
        $mapError = fn (\Throwable $e): \Throwable => $this->guard($provider, static fn () => throw $e);

        return new StreamedChatResponse(function () use ($model, $messages, $options): StreamResult {
            $result = $this->guard($model->getProvider(), fn () => $this->platforms->create($model->getProvider())->invoke(self::modelName($model), $messages, $options)->getResult());
            if (!$result instanceof StreamResult) {
                throw new LlmException(\sprintf('Das Modell "%s" unterstützt kein Streaming. Bitte die Modellkonfiguration prüfen.', $model->getLabel()));
            }

            return $result;
        }, $mapError);
    }

    /**
     * @return array{vector: list<float>, tokens: int}
     */
    public function embed(LlmModel $model, string $text): array
    {
        $this->assertUsable($model, ModelKind::Embedding);

        return $this->guard($model->getProvider(), function () use ($model, $text): array {
            $result = $this->platforms->create($model->getProvider())->invoke(self::modelName($model), $text)->getResult();
            if (!$result instanceof VectorResult || [] === $result->getContent()) {
                throw new LlmException('Das Embedding-Modell hat keinen Vektor geliefert.');
            }
            [$prompt] = $this->tokenUsage($result);
            $data = array_map('floatval', $result->getContent()[0]->getData());

            return ['vector' => $data, 'tokens' => $prompt > 0 ? $prompt : (int) ceil(mb_strlen($text) / 4)];
        });
    }

    /**
     * Sends a minimal request to verify endpoint, credentials and model name.
     */
    public function testConnection(LlmModel $model): string
    {
        $this->platforms->reset();
        if (ModelKind::Embedding === $model->getKind()) {
            $result = $this->embed($model, 'Verbindungstest');

            return \sprintf('Verbindung erfolgreich: Embedding mit %d Dimensionen erhalten.', \count($result['vector']));
        }
        $response = $this->chat($model, new MessageBag(\Symfony\AI\Platform\Message\Message::ofUser('Antworte nur mit dem Wort OK.')), 0.0, 16);

        return \sprintf('Verbindung erfolgreich. Antwort des Modells: "%s"', mb_substr(trim($response->text), 0, 80));
    }

    /**
     * @param list<Tool> $tools
     *
     * @return array<string, mixed>
     */
    private function chatOptions(LlmModel $model, ?float $temperature, ?int $maxTokens, array $tools): array
    {
        $this->assertUsable($model, ModelKind::Chat);
        if ([] !== $tools && !$this->platforms->supportsToolCalling($model)) {
            throw new LlmException(\sprintf('Das Modell "%s" unterstützt keine Werkzeug-Aufrufe. Bitte die Modellkonfiguration prüfen.', $model->getLabel()));
        }
        $options = [];
        if (null !== $temperature) {
            $options['temperature'] = $temperature;
        }
        if (null !== $maxTokens) {
            if (ProviderType::Ollama === $model->getProvider()->getType()) {
                $options['num_predict'] = $maxTokens;
            } else {
                $options[PlatformOptions::MAX_OUTPUT_TOKENS] = $maxTokens;
            }
        }
        if ([] !== $tools) {
            $options['tools'] = $tools;
        }

        return $options;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function guard(LlmProvider $provider, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (LlmException $e) {
            throw $e;
        } catch (DecryptionException $e) {
            $this->logger->critical('Provider secret could not be decrypted.', ['provider' => $provider->getId()->toRfc4122()]);

            throw new LlmException('Der API-Schlüssel des Providers kann nicht entschlüsselt werden. Bitte neu hinterlegen.', false, $e);
        } catch (TimeoutExceptionInterface $e) {
            throw new LlmException(\sprintf('Zeitüberschreitung beim Provider "%s" (Timeout %d s).', $provider->getName(), $provider->getTimeoutSeconds()), true, $e);
        } catch (AuthenticationException $e) {
            throw new LlmException(\sprintf('Der Provider "%s" hat die Anmeldung abgelehnt. Bitte API-Schlüssel prüfen.', $provider->getName()), false, $e);
        } catch (RateLimitExceededException $e) {
            throw new LlmException(\sprintf('Rate-Limit des Providers "%s" erreicht. Bitte später erneut versuchen.', $provider->getName()), true, $e);
        } catch (ModelNotFoundException $e) {
            throw new LlmException(\sprintf('Das konfigurierte Modell ist beim Provider "%s" nicht verfügbar. Bitte wenden Sie sich an die Administration.', $provider->getName()), false, $e, $this->redact($provider, $e->getMessage()));
        } catch (ExceedContextSizeException $e) {
            throw new LlmException('Die Anfrage überschreitet das Kontextfenster des Modells. Bitte ein neues Gespräch beginnen.', false, $e);
        } catch (PlatformException|HttpException $e) {
            $message = $this->redact($provider, $e->getMessage());
            $this->logger->warning('Provider call failed.', ['provider' => $provider->getId()->toRfc4122(), 'type' => $provider->getType()->value, 'error' => $message, 'exception' => $e::class]);

            throw new LlmException(
                \sprintf('Der Provider "%s" ist derzeit nicht erreichbar oder hat einen Fehler gemeldet. Bitte versuchen Sie es später erneut oder wenden Sie sich an die Administration.', $provider->getName()),
                $e instanceof \Symfony\AI\Platform\Exception\RetryableExceptionInterface,
                $e,
                mb_substr($message, 0, 500),
            );
        }
    }

    /**
     * Removes the provider key and anything that looks like a credential from error text.
     */
    public function redact(LlmProvider $provider, string $message): string
    {
        if (null !== $provider->getApiKeyEncrypted()) {
            try {
                $key = $this->secretBox->decrypt($provider->getApiKeyEncrypted());
                if ('' !== $key) {
                    $message = str_replace($key, '[redacted]', $message);
                }
            } catch (DecryptionException) {
            }
        }

        return (string) preg_replace(['/\b(sk|pk|rk|key|AIza)[-_A-Za-z0-9]{8,}/', '/Bearer\s+\S+/i', '/([?&](key|api_key|token)=)[^&\s"]+/i'], ['[redacted]', 'Bearer [redacted]', '$1[redacted]'], $message);
    }

    private function assertUsable(LlmModel $model, ModelKind $kind): void
    {
        if ($model->getKind() !== $kind) {
            throw new LlmException(\sprintf('Das Modell "%s" ist kein %s-Modell.', $model->getLabel(), $kind->label()));
        }
        if (!$model->isUsable()) {
            throw new LlmException(\sprintf('Das Modell "%s" oder sein Provider ist deaktiviert.', $model->getLabel()));
        }
    }

    /**
     * @return array{int, int}
     */
    private function tokenUsage(ResultInterface $result): array
    {
        $usage = $result->getMetadata()->get('token_usage');
        $usages = match (true) {
            $usage instanceof TokenUsageAggregation => $usage->getTokenUsages(),
            $usage instanceof TokenUsageInterface => [$usage],
            default => [],
        };
        $prompt = 0;
        $completion = 0;
        foreach ($usages as $u) {
            $prompt += (int) $u->getPromptTokens();
            $completion += (int) $u->getCompletionTokens() + (int) $u->getThinkingTokens();
        }

        return [$prompt, $completion];
    }

    /**
     * @return non-empty-string
     */
    private static function modelName(LlmModel $model): string
    {
        $name = trim($model->getModelName());
        if ('' === $name) {
            throw new LlmException(\sprintf('Für das Modell "%s" ist kein Modellname hinterlegt.', $model->getLabel()));
        }

        return $name;
    }
}
