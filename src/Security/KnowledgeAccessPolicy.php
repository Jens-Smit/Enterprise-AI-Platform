<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Document;
use App\Entity\KnowledgeBase;
use App\Entity\User;
use App\Enum\Permission;

/**
 * Read access is membership based (least privilege): administrative permissions allow
 * managing a knowledge base, but retrieval in chats only returns content the user is a
 * member for. The same rules are enforced in SQL by App\Knowledge\ChunkStore.
 */
final class KnowledgeAccessPolicy
{
    public function __construct(private readonly PermissionChecker $permissions)
    {
    }

    public function canRead(User $user, KnowledgeBase $kb): bool
    {
        if (!$user->belongsTo($kb->getTenant())) {
            return false;
        }
        if (null === $kb->getScopeUnit()) {
            return true;
        }
        $scope = $this->permissions->membershipScope($user);
        if (\in_array($kb->getScopeUnit()->getId()->toRfc4122(), $scope, true)) {
            return true;
        }
        foreach ($kb->getReaderUnits() as $unit) {
            if (\in_array($unit->getId()->toRfc4122(), $scope, true)) {
                return true;
            }
        }

        return false;
    }

    public function canReadDocument(User $user, Document $document): bool
    {
        if (!$this->canRead($user, $document->getKnowledgeBase()) || $document->isRevoked()) {
            return false;
        }
        if ($document->getRestrictedUnits()->isEmpty()) {
            return true;
        }
        $scope = $this->permissions->membershipScope($user);
        foreach ($document->getRestrictedUnits() as $unit) {
            if (\in_array($unit->getId()->toRfc4122(), $scope, true)) {
                return true;
            }
        }

        return false;
    }

    public function canManage(User $user, KnowledgeBase $kb): bool
    {
        if (!$user->belongsTo($kb->getTenant())) {
            return false;
        }

        return null === $kb->getScopeUnit()
            ? $this->permissions->hasTenantWide($user, Permission::KnowledgeManage)
            : $this->permissions->has($user, Permission::KnowledgeManage, $kb->getScopeUnit());
    }

    public function canReview(User $user, KnowledgeBase $kb): bool
    {
        if (!$user->belongsTo($kb->getTenant())) {
            return false;
        }

        return null === $kb->getScopeUnit()
            ? $this->permissions->hasTenantWide($user, Permission::KnowledgeReview)
            : $this->permissions->has($user, Permission::KnowledgeReview, $kb->getScopeUnit());
    }
}
