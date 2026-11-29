<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\OrgUnit;
use App\Entity\User;
use App\Enum\Permission;
use App\Enum\RoleScope;

/**
 * Central permission evaluation. Deny by default.
 *
 * - Tenant-scoped roles grant a permission everywhere in the tenant.
 * - "own units" roles grant unit-scopable permissions only for the holder's units
 *   and their descendants. Non-scopable permissions are never granted by them.
 * - Platform administrators have no tenant permissions (strict separation).
 */
final class PermissionChecker
{
    public function has(User $user, Permission $permission, ?OrgUnit $unit = null): bool
    {
        if (!$user->isActive() || null === $user->getTenant()) {
            return false;
        }
        if (null !== $unit && !$user->belongsTo($unit->getTenant())) {
            return false;
        }

        foreach ($user->getTenantRoles() as $role) {
            if (!$role->hasPermission($permission) || !$user->belongsTo($role->getTenant())) {
                continue;
            }
            if (RoleScope::Tenant === $role->getScope()) {
                return true;
            }
            if (!$permission->isUnitScopable()) {
                continue;
            }
            // Unit-scoped role: without a concrete unit we can only answer "somewhere".
            if (null === $unit || $this->coversUnit($user, $unit)) {
                return true;
            }
        }

        return false;
    }

    /** The permission is held tenant-wide (not only for some units). */
    public function hasTenantWide(User $user, Permission $permission): bool
    {
        if (!$user->isActive() || null === $user->getTenant()) {
            return false;
        }
        foreach ($user->getTenantRoles() as $role) {
            if ($role->hasPermission($permission) && RoleScope::Tenant === $role->getScope()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is the given unit one of the user's units or a descendant of one?
     */
    public function coversUnit(User $user, OrgUnit $unit): bool
    {
        $userUnitIds = $this->userUnitIds($user);
        foreach ($unit->getAncestorsOrSelf() as $ancestor) {
            if (\in_array($ancestor->getId()->toRfc4122(), $userUnitIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Membership set used for read access: all units the user belongs to plus their ancestors.
     * A resource scoped to unit X is readable when X is in this set (i.e. the user is in X or below).
     *
     * @return list<string>
     */
    public function membershipScope(User $user): array
    {
        $ids = [];
        foreach ($user->getOrgUnits() as $unit) {
            foreach ($unit->getAncestorsOrSelf() as $ancestor) {
                $ids[$ancestor->getId()->toRfc4122()] = true;
            }
        }

        return array_keys($ids);
    }

    public function isPrivileged(User $user): bool
    {
        if ($user->isPlatformAdmin()) {
            return true;
        }
        foreach (Permission::privileged() as $permission) {
            if ($this->has($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function userUnitIds(User $user): array
    {
        return array_values(array_map(static fn (OrgUnit $u): string => $u->getId()->toRfc4122(), $user->getOrgUnits()->toArray()));
    }
}
