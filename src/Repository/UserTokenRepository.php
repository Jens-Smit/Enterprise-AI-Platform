<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\UserToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserToken>
 */
class UserTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserToken::class);
    }

    public function findOneBySelector(string $selector): ?UserToken
    {
        return $this->findOneBy(['selector' => $selector]);
    }

    public function invalidateForUser(User $user): void
    {
        $this->getEntityManager()->createQuery('UPDATE App\Entity\UserToken t SET t.usedAt = :now WHERE t.user = :user AND t.usedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable())->setParameter('user', $user)->execute();
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->getEntityManager()->createQuery('DELETE FROM App\Entity\UserToken t WHERE t.expiresAt < :now OR t.usedAt IS NOT NULL')
            ->setParameter('now', $now->modify('-1 day'))->execute();
    }
}
