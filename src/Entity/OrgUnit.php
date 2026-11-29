<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\OrgUnitType;
use App\Repository\OrgUnitRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['tenant', 'parent', 'name'], message: 'Auf dieser Ebene existiert bereits eine Einheit mit diesem Namen.', errorPath: 'name', ignoreNull: false)]
#[ORM\Entity(repositoryClass: OrgUnitRepository::class)]
#[ORM\Table(name: 'org_unit')]
#[ORM\UniqueConstraint(name: 'uniq_org_unit_name', columns: ['tenant_id', 'parent_id', 'name'])]
class OrgUnit implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?OrgUnit $parent = null;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $name;

    #[ORM\Column(length: 20, enumType: OrgUnitType::class)]
    private OrgUnitType $type;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?int $monthlyTokenBudget = null;

    public function __construct(Tenant $tenant, string $name, OrgUnitType $type, ?self $parent = null)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->name = $name;
        $this->type = $type;
        $this->setParent($parent);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): void
    {
        if (null !== $parent) {
            if (!$parent->getTenant()->getId()->equals($this->tenant->getId())) {
                throw new \DomainException('Parent unit belongs to another tenant.');
            }
            for ($p = $parent; null !== $p; $p = $p->getParent()) {
                if ($p->getId()->equals($this->id)) {
                    throw new \DomainException('An organisational unit cannot be its own ancestor.');
                }
            }
        }
        $this->parent = $parent;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getType(): OrgUnitType
    {
        return $this->type;
    }

    public function setType(OrgUnitType $type): void
    {
        $this->type = $type;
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
     * Ancestors including this unit, nearest first.
     *
     * @return list<OrgUnit>
     */
    public function getAncestorsOrSelf(): array
    {
        $chain = [];
        for ($u = $this; null !== $u; $u = $u->getParent()) {
            $chain[] = $u;
        }

        return $chain;
    }

    public function getPath(): string
    {
        return implode(' › ', array_map(static fn (OrgUnit $u): string => $u->getName(), array_reverse($this->getAncestorsOrSelf())));
    }

    public function __toString(): string
    {
        return $this->getPath();
    }
}
