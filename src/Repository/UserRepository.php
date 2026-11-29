<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends AbstractTenantRepository<User>
 */
class UserRepository extends AbstractTenantRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', $user::class));
        }
        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }

    /**
     * @return list<User>
     */
    public function findForTenant(Tenant $tenant): array
    {
        return $this->createQueryBuilder('u')
            ->leftJoin('u.tenantRoles', 'r')->addSelect('r')
            ->leftJoin('u.orgUnits', 'o')->addSelect('o')
            ->andWhere('u.tenant = :tenant')->setParameter('tenant', $tenant)
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()->getResult();
    }

    /**
     * Number of users who hold the system administrator role, are active and have
     * signed in at least once (an unaccepted invitation cannot rescue a tenant).
     */
    public function countUsableAdministrators(Tenant $tenant, ?User $excluding = null): int
    {
        $qb = $this->createQueryBuilder('u')
            ->select('COUNT(DISTINCT u.id)')
            ->innerJoin('u.tenantRoles', 'r')
            ->andWhere('u.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('u.active = true')
            ->andWhere('u.lastLoginAt IS NOT NULL')
            ->andWhere('r.system = true');
        if (null !== $excluding) {
            $qb->andWhere('u.id <> :excluding')->setParameter('excluding', $excluding->getId(), 'uuid');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<User>
     */
    public function findPlatformAdmins(): array
    {
        return $this->findBy(['platformAdmin' => true], ['email' => 'ASC']);
    }
}
