<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\KnowledgeBase;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<Document>
 */
class DocumentRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /**
     * @return list<Document>
     */
    public function findForKnowledgeBase(KnowledgeBase $kb): array
    {
        return $this->findBy(['knowledgeBase' => $kb], ['createdAt' => 'DESC']);
    }
}
