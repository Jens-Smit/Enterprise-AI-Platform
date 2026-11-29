<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AgentMessage;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<AgentMessage>
 */
class AgentMessageRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgentMessage::class);
    }
}
