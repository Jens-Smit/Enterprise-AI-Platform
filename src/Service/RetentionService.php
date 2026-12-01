<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Repository\ConversationRepository;
use App\Repository\TenantRepository;
use App\Repository\UserTokenRepository;

/**
 * Applies the configured retention periods (scheduled via app:maintenance).
 */
class RetentionService
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly ConversationRepository $conversations,
        private readonly UserTokenRepository $tokens,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array<string, int> deleted conversations per tenant slug
     */
    public function purge(\DateTimeImmutable $now): array
    {
        $result = [];
        foreach ($this->tenants->findAll() as $tenant) {
            $days = $tenant->getChatRetentionDays();
            if (null === $days) {
                continue;
            }
            $deleted = $this->conversations->deleteOlderThan($tenant, $now->modify(\sprintf('-%d days', $days)));
            $result[$tenant->getSlug()] = $deleted;
            if ($deleted > 0) {
                $this->audit->log('retention.purge', resourceType: 'conversation', context: ['deleted' => $deleted, 'retentionDays' => $days], tenant: $tenant, actor: AuditActor::system('retention'));
            }
        }
        $this->tokens->deleteExpired($now);

        return $result;
    }
}
