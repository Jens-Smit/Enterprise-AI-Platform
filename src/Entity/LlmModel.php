<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ModelKind;
use App\Repository\LlmModelRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['provider', 'modelName', 'kind'], message: 'Dieses Modell ist für den Provider bereits angelegt.', errorPath: 'modelName')]
#[ORM\Entity(repositoryClass: LlmModelRepository::class)]
#[ORM\Table(name: 'llm_model')]
#[ORM\UniqueConstraint(name: 'uniq_model_per_provider', columns: ['provider_id', 'model_name', 'kind'])]
class LlmModel implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private LlmProvider $provider;

    /** Model identifier as expected by the provider API, e.g. "gpt-4o-mini". */
    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    #[Assert\Regex(pattern: '/^[A-Za-z0-9._:\/@-]+$/', message: 'Ungültiger Modellname.')]
    private string $modelName;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $label;

    #[ORM\Column(length: 20, enumType: ModelKind::class)]
    private ModelKind $kind;

    #[ORM\Column]
    private bool $enabled = true;

    /**
     * Explicit capability flag (P1.2): tool calling is only offered when the model is
     * known to support it (bridge catalog) or an administrator confirmed it here.
     * null = not assessed yet; for models unknown to the bridge catalogs this means
     * "no tool calling".
     */
    #[ORM\Column(nullable: true)]
    private ?bool $supportsToolCalling = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 200000)]
    private ?int $maxOutputTokens = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 0, max: 2)]
    private ?float $defaultTemperature = null;

    /** Price in the tenant's currency per one million input tokens (for cost estimates only). */
    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?float $inputPricePerMillion = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?float $outputPricePerMillion = null;

    public function __construct(LlmProvider $provider, string $modelName, ModelKind $kind, ?string $label = null)
    {
        $this->id = Uuid::v7();
        $this->provider = $provider;
        $this->tenant = $provider->getTenant();
        $this->modelName = $modelName;
        $this->kind = $kind;
        $this->label = $label ?? $modelName;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getProvider(): LlmProvider
    {
        return $this->provider;
    }

    public function getModelName(): string
    {
        return $this->modelName;
    }

    public function setModelName(string $name): void
    {
        $this->modelName = $name;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getKind(): ModelKind
    {
        return $this->kind;
    }

    public function setKind(ModelKind $kind): void
    {
        $this->kind = $kind;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getSupportsToolCalling(): ?bool
    {
        return $this->supportsToolCalling;
    }

    public function setSupportsToolCalling(?bool $supports): void
    {
        $this->supportsToolCalling = $supports;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isUsable(): bool
    {
        return $this->enabled && $this->provider->isEnabled();
    }

    public function getMaxOutputTokens(): ?int
    {
        return $this->maxOutputTokens;
    }

    public function setMaxOutputTokens(?int $tokens): void
    {
        $this->maxOutputTokens = $tokens;
    }

    public function getDefaultTemperature(): ?float
    {
        return $this->defaultTemperature;
    }

    public function setDefaultTemperature(?float $temperature): void
    {
        $this->defaultTemperature = $temperature;
    }

    public function getInputPricePerMillion(): ?float
    {
        return $this->inputPricePerMillion;
    }

    public function setInputPricePerMillion(?float $price): void
    {
        $this->inputPricePerMillion = $price;
    }

    public function getOutputPricePerMillion(): ?float
    {
        return $this->outputPricePerMillion;
    }

    public function setOutputPricePerMillion(?float $price): void
    {
        $this->outputPricePerMillion = $price;
    }

    public function estimateCost(int $promptTokens, int $completionTokens): ?float
    {
        if (null === $this->inputPricePerMillion && null === $this->outputPricePerMillion) {
            return null;
        }

        return round(($promptTokens * ($this->inputPricePerMillion ?? 0.0) + $completionTokens * ($this->outputPricePerMillion ?? 0.0)) / 1_000_000, 6);
    }

    public function __toString(): string
    {
        return $this->label.' · '.$this->provider->getName();
    }
}
