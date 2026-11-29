<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TenantRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['slug'], message: 'Dieses Kürzel ist bereits vergeben.')]
#[ORM\Entity(repositoryClass: TenantRepository::class)]
#[ORM\Table(name: 'tenant')]
class Tenant
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $name;

    #[ORM\Column(length: 80, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9-]{1,78}[a-z0-9]$/', message: 'Nur Kleinbuchstaben, Ziffern und Bindestriche (3–80 Zeichen).')]
    private string $slug;

    #[ORM\Column]
    private bool $active = true;

    /** Days after which conversations are deleted automatically. Null = keep. */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 3650)]
    private ?int $chatRetentionDays = null;

    #[ORM\Column]
    private bool $mfaRequiredForAll = false;

    /** Agent approvals must be given by a different person than the submitter. */
    #[ORM\Column]
    private bool $fourEyesApproval = true;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?int $monthlyTokenBudget = null;

    /** @var list<string> Recipient domains the email tool may address. Empty = any domain. */
    #[ORM\Column(type: 'json')]
    private array $allowedEmailDomains = [];

    #[ORM\Column(length: 64)]
    #[Assert\Timezone]
    private string $timezone = 'Europe/Berlin';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $name, string $slug)
    {
        $this->id = Uuid::v7();
        $this->name = $name;
        $this->slug = $slug;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getChatRetentionDays(): ?int
    {
        return $this->chatRetentionDays;
    }

    public function setChatRetentionDays(?int $days): void
    {
        $this->chatRetentionDays = $days;
    }

    public function isMfaRequiredForAll(): bool
    {
        return $this->mfaRequiredForAll;
    }

    public function setMfaRequiredForAll(bool $required): void
    {
        $this->mfaRequiredForAll = $required;
    }

    public function isFourEyesApproval(): bool
    {
        return $this->fourEyesApproval;
    }

    public function setFourEyesApproval(bool $fourEyes): void
    {
        $this->fourEyesApproval = $fourEyes;
    }

    public function getMonthlyTokenBudget(): ?int
    {
        return $this->monthlyTokenBudget;
    }

    public function setMonthlyTokenBudget(?int $budget): void
    {
        $this->monthlyTokenBudget = $budget;
    }

    /**
     * @return list<string>
     */
    public function getAllowedEmailDomains(): array
    {
        return $this->allowedEmailDomains;
    }

    /**
     * @param list<string> $domains
     */
    public function setAllowedEmailDomains(array $domains): void
    {
        $normalized = array_map(static fn (string $d): string => strtolower(trim($d)), $domains);
        $this->allowedEmailDomains = array_values(array_unique(array_filter($normalized, static fn (string $d): bool => '' !== $d)));
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): void
    {
        $this->timezone = $timezone;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
