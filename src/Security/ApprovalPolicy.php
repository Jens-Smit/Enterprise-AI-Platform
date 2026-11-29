<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApprovalRequest;
use App\Entity\User;
use App\Enum\Permission;

/**
 * Who may decide an approval request. Enforced both by the voter (UI/HTTP) and by the
 * ApprovalService itself, so no caller can bypass it.
 */
final class ApprovalPolicy
{
    public function __construct(private readonly PermissionChecker $permissions)
    {
    }

    public function canDecide(User $user, ApprovalRequest $request): bool
    {
        if (!$user->belongsTo($request->getTenant())) {
            return false;
        }
        // Nobody approves their own request.
        if (null !== $request->getRequestedBy() && $request->getRequestedBy()->getId()->equals($user->getId())) {
            return false;
        }
        $unit = $request->getApproverUnit();

        return null === $unit
            ? $this->permissions->hasTenantWide($user, Permission::ApprovalDecide)
            : $this->permissions->has($user, Permission::ApprovalDecide, $unit);
    }
}
