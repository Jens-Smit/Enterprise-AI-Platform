<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Agent;
use App\Entity\User;
use App\Enum\AgentStatus;
use App\Enum\Permission;

/**
 * Decides who may use, test, edit and approve an agent.
 */
final class AgentAccessPolicy
{
    public function __construct(private readonly PermissionChecker $permissions)
    {
    }

    /** End-user access to the published version. */
    public function canUse(User $user, Agent $agent): bool
    {
        if (!$user->belongsTo($agent->getTenant()) || !$agent->isPublished()) {
            return false;
        }
        if ($agent->getVisibleUnits()->isEmpty()) {
            return true;
        }
        $scope = $this->permissions->membershipScope($user);
        foreach ($agent->getVisibleUnits() as $unit) {
            // Visible to members of the unit or any of its sub-units.
            if (\in_array($unit->getId()->toRfc4122(), $scope, true)) {
                return true;
            }
        }

        return false;
    }

    public function canEdit(User $user, Agent $agent): bool
    {
        return $user->belongsTo($agent->getTenant())
            && AgentStatus::Retired->value !== $agent->getStatus()
            && $this->permissions->has($user, Permission::AgentManage, $agent->getOrgUnit());
    }

    public function canManage(User $user, Agent $agent): bool
    {
        return $user->belongsTo($agent->getTenant())
            && $this->permissions->has($user, Permission::AgentManage, $agent->getOrgUnit());
    }

    /** Test conversations against the unpublished working configuration. */
    public function canTest(User $user, Agent $agent): bool
    {
        return $this->canManage($user, $agent) || $this->canApprove($user, $agent, false);
    }

    /**
     * @param bool $enforceFourEyes apply the tenant's four-eyes rule (approver != submitter/last editor)
     */
    public function canApprove(User $user, Agent $agent, bool $enforceFourEyes = true): bool
    {
        if (!$user->belongsTo($agent->getTenant()) || !$this->permissions->has($user, Permission::AgentApprove, $agent->getOrgUnit())) {
            return false;
        }
        if ($enforceFourEyes && $agent->getTenant()->isFourEyesApproval()) {
            foreach ([$agent->getSubmittedBy(), $agent->getLastEditedBy()] as $involved) {
                if (null !== $involved && $involved->getId()->equals($user->getId())) {
                    return false;
                }
            }
        }

        return true;
    }
}
