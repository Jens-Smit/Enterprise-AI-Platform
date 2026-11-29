<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\Permission;
use App\Enum\RoleScope;
use App\Repository\RoleRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['tenant', 'name'], message: 'Eine Rolle mit diesem Namen existiert bereits.', errorPath: 'name')]
#[ORM\Entity(repositoryClass: RoleRepository::class)]
#[ORM\Table(name: 'tenant_role')]
#[ORM\UniqueConstraint(name: 'uniq_role_name', columns: ['tenant_id', 'name'])]
class Role implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $permissions = [];

    #[ORM\Column(length: 20, enumType: RoleScope::class)]
    private RoleScope $scope = RoleScope::Tenant;

    /** System roles are created by the installer and cannot be deleted or stripped of permissions. */
    #[ORM\Column]
    private bool $system = false;

    public function __construct(Tenant $tenant, string $name)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->name = $name;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    /**
     * @return list<Permission>
     */
    public function getPermissions(): array
    {
        return array_values(array_filter(array_map(static fn (string $p): ?Permission => Permission::tryFrom($p), $this->permissions)));
    }

    /**
     * @param iterable<Permission> $permissions
     */
    public function setPermissions(iterable $permissions): void
    {
        $values = [];
        foreach ($permissions as $permission) {
            $values[] = $permission->value;
        }
        sort($values);
        $this->permissions = array_values(array_unique($values));
    }

    public function hasPermission(Permission $permission): bool
    {
        return \in_array($permission->value, $this->permissions, true);
    }

    public function getScope(): RoleScope
    {
        return $this->scope;
    }

    public function setScope(RoleScope $scope): void
    {
        $this->scope = $scope;
    }

    public function isSystem(): bool
    {
        return $this->system;
    }

    public function markAsSystem(): void
    {
        $this->system = true;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
