<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Enum\ModelKind;
use App\Enum\ProviderType;
use App\Repository\LlmModelRepository;
use App\Security\Crypto\SecretBox;
use Symfony\AI\Platform\Bridge\Anthropic;
use Symfony\AI\Platform\Bridge\Gemini;
use Symfony\AI\Platform\Bridge\Generic;
use Symfony\AI\Platform\Bridge\Mistral;
use Symfony\AI\Platform\Bridge\Ollama;
use Symfony\AI\Platform\Bridge\OpenAi;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\PlatformInterface;

/**
 * Builds Symfony AI platforms at runtime from database configured providers.
 * API keys are decrypted only here, in memory, for the duration of the request.
 */
class PlatformFactory
{
    /** @var array<string, PlatformInterface> */
    private array $cache = [];

    public function __construct(
        private readonly SecretBox $secretBox,
        private readonly ProviderHttpClientFactory $httpClientFactory,
        private readonly LlmModelRepository $models,
    ) {
    }

    public function create(LlmProvider $provider): PlatformInterface
    {
        $key = $provider->getId()->toRfc4122();
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $apiKey = null !== $provider->getApiKeyEncrypted() ? $this->secretBox->decrypt($provider->getApiKeyEncrypted()) : null;
        if ($provider->getType()->requiresApiKey() && (null === $apiKey || '' === $apiKey)) {
            throw new LlmException(\sprintf('Für den Provider "%s" ist kein API-Schlüssel hinterlegt.', $provider->getName()));
        }
        if ($provider->getType()->requiresBaseUrl() && null === $provider->getBaseUrl()) {
            throw new LlmException(\sprintf('Für den Provider "%s" ist keine Endpunkt-URL konfiguriert.', $provider->getName()));
        }
        $http = $this->httpClientFactory->create($provider);
        $configured = $this->models->findByProvider($provider);
        $baseUrl = $provider->getBaseUrl();

        $platform = match ($provider->getType()) {
            ProviderType::OpenAi => OpenAi\Factory::createPlatform(
                (string) $apiKey,
                $http,
                new OpenAi\ModelCatalog($this->additionalModels($configured, OpenAi\Gpt::class, OpenAi\Embeddings::class, array_keys((new OpenAi\ModelCatalog())->getModels()))),
            ),
            ProviderType::Anthropic => Anthropic\Factory::createPlatform(
                (string) $apiKey,
                $http,
                new Anthropic\ModelCatalog($this->additionalModels($configured, Anthropic\Claude::class, null, array_keys((new Anthropic\ModelCatalog())->getModels()))),
                baseUrl: $baseUrl ?? 'https://api.anthropic.com',
            ),
            ProviderType::Gemini => Gemini\Factory::createPlatform(
                (string) $apiKey,
                $http,
                new Gemini\ModelCatalog($this->additionalModels($configured, Gemini\Gemini::class, Gemini\Embeddings::class, array_keys((new Gemini\ModelCatalog())->getModels()))),
                baseUrl: $baseUrl ?? 'https://generativelanguage.googleapis.com',
            ),
            ProviderType::Mistral => Mistral\Factory::createPlatform(
                (string) $apiKey,
                $http,
                new Mistral\ModelCatalog($this->additionalModels($configured, Mistral\Mistral::class, Mistral\Embeddings::class, array_keys((new Mistral\ModelCatalog())->getModels()))),
                baseUrl: $baseUrl ?? 'https://api.mistral.ai',
            ),
            ProviderType::Ollama => Ollama\Factory::createPlatform((string) $baseUrl, $apiKey, $http),
            ProviderType::OpenAiCompatible => Generic\Factory::createPlatform(
                (string) $baseUrl,
                $apiKey,
                $http,
                new Generic\ModelCatalog($this->additionalModels($configured, Generic\CompletionsModel::class, Generic\EmbeddingsModel::class, [])),
            ),
        };

        return $this->cache[$key] = $platform;
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /**
     * Registers admin-configured model names that the bridge catalogs do not know (yet),
     * so new provider models can be used without a code change. Known models keep the
     * capabilities defined by the bridge.
     *
     * @param list<LlmModel>    $configured
     * @param class-string      $chatClass
     * @param class-string|null $embeddingClass
     * @param list<string>      $knownModels    names already defined by the bridge catalog
     *
     * @return array<string, array{class: class-string, capabilities: list<Capability>}>
     */
    private function additionalModels(array $configured, string $chatClass, ?string $embeddingClass, array $knownModels): array
    {
        $additional = [];
        foreach ($configured as $model) {
            if (\in_array($model->getModelName(), $knownModels, true)) {
                continue;
            }
            if (ModelKind::Chat === $model->getKind()) {
                $additional[$model->getModelName()] = [
                    'class' => $chatClass,
                    'capabilities' => [Capability::INPUT_MESSAGES, Capability::INPUT_TEXT, Capability::OUTPUT_TEXT, Capability::TOOL_CALLING],
                ];
            } elseif (null !== $embeddingClass) {
                $additional[$model->getModelName()] = [
                    'class' => $embeddingClass,
                    'capabilities' => [Capability::INPUT_TEXT, Capability::EMBEDDINGS],
                ];
            }
        }

        return $additional;
    }
}
