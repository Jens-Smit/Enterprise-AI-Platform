<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OrgUnit;
use App\Entity\Tenant;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<OrgUnit>
 */
class OrgUnitRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrgUnit::class);
    }

    /**
     * Units sorted as a tree (depth first, alphabetical per level).
     *
     * @return list<array{unit: OrgUnit, depth: int}>
     */
    public function findTree(Tenant $tenant): array
    {
        $all = $this->findAllForTenant($tenant, ['name' => 'ASC']);
        $children = [];
        foreach ($all as $unit) {
            $children[$unit->getParent()?->getId()->toRfc4122() ?? ''][] = $unit;
        }
        $result = [];
        $walk = static function (string $parentKey, int $depth) use (&$walk, &$result, $children): void {
            foreach ($children[$parentKey] ?? [] as $unit) {
                $result[] = ['unit' => $unit, 'depth' => $depth];
                $walk($unit->getId()->toRfc4122(), $depth + 1);
            }
        };
        $walk('', 0);

        return $result;
    }

    /**
     * IDs of the given unit and all of its descendants.
     *
     * @return list<string>
     */
    public function findSubtreeIds(OrgUnit $root): array
    {
        $all = $this->findAllForTenant($root->getTenant());
        $children = [];
        foreach ($all as $unit) {
            if (null !== $unit->getParent()) {
                $children[$unit->getParent()->getId()->toRfc4122()][] = $unit->getId()->toRfc4122();
            }
        }
        $ids = [];
        $stack = [$root->getId()->toRfc4122()];
        while ([] !== $stack) {
            $id = array_pop($stack);
            if (\in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $ids;
    }

    public function hasChildren(OrgUnit $unit): bool
    {
        return null !== $this->findOneBy(['parent' => $unit]);
    }
}
