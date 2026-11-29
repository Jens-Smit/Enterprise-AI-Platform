<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Role;
use App\Entity\User;
use App\Enum\Permission;
use App\Enum\RoleScope;

/**
 * Prevents privilege escalation: nobody can create, change or assign a role that
 * contains permissions (in that scope) which the acting user does not hold themselves.
 */
final class RoleAssignmentGuard
{
    public function __construct(private readonly PermissionChecker $permissions)
    {
    }

    /**
     * @param iterable<Permission> $permissions
     */
    public function canGrantPermissions(User $actor, iterable $permissions, RoleScope $scope): bool
    {
        foreach ($permissions as $permission) {
            $held = RoleScope::Tenant === $scope
                ? $this->permissions->hasTenantWide($actor, $permission)
                : $this->permissions->has($actor, $permission);
            if (!$held) {
                return false;
            }
        }

        return true;
    }

    public function canAssign(User $actor, Role $role): bool
    {
        return $actor->belongsTo($role->getTenant())
            && $this->canGrantPermissions($actor, $role->getPermissions(), $role->getScope());
    }
}
