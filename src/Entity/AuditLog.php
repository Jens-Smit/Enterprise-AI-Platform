<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Append-only, hash-chained audit entry. Written exclusively through
 * App\Audit\AuditLogger (raw SQL); UPDATE and DELETE are blocked by a database trigger.
 * Deliberately no foreign keys: audit entries must survive deletion of the referenced rows.
 */
#[ORM\Entity(repositoryClass: AuditLogRepository::class, readOnly: true)]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(name: 'idx_audit_tenant_time', columns: ['tenant_id', 'created_at'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private string $id;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $tenantId = null;

    #[ORM\Column(length: 20)]
    private string $actorType = 'system';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $actorId = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $actorLabel = null;

    #[ORM\Column(length: 80)]
    private string $action = '';

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $resourceType = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $resourceId = null;

    #[ORM\Column(length: 20)]
    private string $outcome = 'success';

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $context = [];

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $ipAddress = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $correlationId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 64)]
    private string $prevHash = '';

    #[ORM\Column(length: 64)]
    private string $hash = '';

    private function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTenantId(): ?string
    {
        return $this->tenantId;
    }

    public function getActorType(): string
    {
        return $this->actorType;
    }

    public function getActorId(): ?string
    {
        return $this->actorId;
    }

    public function getActorLabel(): ?string
    {
        return $this->actorLabel;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getResourceType(): ?string
    {
        return $this->resourceType;
    }

    public function getResourceId(): ?string
    {
        return $this->resourceId;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPrevHash(): string
    {
        return $this->prevHash;
    }

    public function getHash(): string
    {
        return $this->hash;
    }
}
