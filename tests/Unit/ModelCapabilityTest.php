<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\PlatformFactory;
use App\Ai\ProviderHttpClientFactory;
use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\Tenant;
use App\Enum\ModelKind;
use App\Enum\ProviderType;
use App\Repository\LlmModelRepository;
use App\Security\Crypto\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * P1.2: tool calling is never implied. It requires either a bridge catalog entry that
 * declares the capability or an explicit administrative confirmation on the model.
 */
final class ModelCapabilityTest extends TestCase
{
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Firma', 'firma');
    }

    public function testUnknownModelWithoutCapabilityFlagHasNoToolCalling(): void
    {
        $factory = $this->factory();
        $model = $this->model(ProviderType::OpenAiCompatible, 'my-custom-model');

        self::assertNull($model->getSupportsToolCalling());
        self::assertFalse($factory->supportsToolCalling($model));
    }

    public function testExplicitFlagWinsInBothDirections(): void
    {
        $factory = $this->factory();

        $confirmed = $this->model(ProviderType::OpenAiCompatible, 'my-custom-model');
        $confirmed->setSupportsToolCalling(true);
        self::assertTrue($factory->supportsToolCalling($confirmed));

        $denied = $this->model(ProviderType::OpenAi, 'gpt-4o');
        $denied->setSupportsToolCalling(false);
        self::assertFalse($factory->supportsToolCalling($denied), 'an explicit refusal must override the catalog');
    }

    public function testKnownCatalogModelInheritsCatalogCapability(): void
    {
        $factory = $this->factory();

        $toolCalling = $this->model(ProviderType::OpenAi, 'gpt-4o');
        self::assertTrue($factory->supportsToolCalling($toolCalling));

        $noToolCalling = $this->model(ProviderType::OpenAi, 'chatgpt-image-latest');
        self::assertFalse($factory->supportsToolCalling($noToolCalling));
    }

    public function testEmbeddingModelsNeverSupportToolCalling(): void
    {
        $model = new LlmModel($this->provider(ProviderType::OpenAi), 'text-embedding-3-small', ModelKind::Embedding);
        self::assertFalse($this->factory()->supportsToolCalling($model));
    }

    private function provider(ProviderType $type): LlmProvider
    {
        return new LlmProvider($this->tenant, 'P', $type);
    }

    private function model(ProviderType $type, string $name): LlmModel
    {
        return new LlmModel($this->provider($type), $name, ModelKind::Chat);
    }

    private function factory(): PlatformFactory
    {
        $repository = new class extends LlmModelRepository {
            public function __construct()
            {
            }
        };

        return new PlatformFactory(new SecretBox(''), new ProviderHttpClientFactory(new \Symfony\Component\HttpClient\MockHttpClient(), false), $repository);
    }
}
