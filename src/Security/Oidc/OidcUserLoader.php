<?php

declare(strict_types=1);

namespace App\Security\Oidc;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\Role;
use App\Entity\Tenant;
use App\Entity\User;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\UsernameNotFoundException;

/**
 * Resolves the OIDC identity to a platform user. Known e-mail addresses simply log in;
 * unknown ones are provisioned into the configured tenant with the configured role when
 * auto-provisioning is enabled (tenant slug + role name), otherwise login is refused.
 * Every provisioning is audited; the local password stays unusable ('!').
 */
final class OidcUserLoader
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TenantRepository $tenants,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        #[Autowire('%app.oidc_provision_tenant%')]
        private readonly string $provisionTenantSlug,
        #[Autowire('%app.oidc_provision_role%')]
        private readonly string $provisionRoleName,
    ) {
    }

    /**
     * @return User the existing or freshly provisioned user
     */
    public function load(string $email, string $displayName): User
    {
        $user = $this->users->findOneBy(['email' => $email]);
        if (null !== $user) {
            if (!$user->isActive()) {
                throw new UsernameNotFoundException('Das Konto ist deaktiviert.');
            }

            return $user;
        }
        if ('' === trim($this->provisionTenantSlug) || '' === trim($this->provisionRoleName)) {
            throw new UsernameNotFoundException('Für diese E-Mail-Adresse existiert kein Konto.');
        }
        $tenant = $this->tenants->findOneBy(['slug' => trim($this->provisionTenantSlug)]);
        if (null === $tenant) {
            throw new UsernameNotFoundException('Der Mandant für neue SSO-Konten existiert nicht.');
        }
        $role = $this->em->getRepository(Role::class)->findOneBy(['tenant' => $tenant, 'name' => trim($this->provisionRoleName)]);
        if (null === $role) {
            throw new UsernameNotFoundException('Die Rolle für neue SSO-Konten existiert nicht.');
        }
        $user = new User($tenant, $email, '' !== trim($displayName) ? trim($displayName) : $email);
        $user->setPassword('!');
        $user->addTenantRole($role);
        $this->em->persist($user);
        $this->em->flush();
        $this->audit->log('user.sso.provision', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), context: ['email' => $email, 'role' => $role->getName()], tenant: $tenant, actor: AuditActor::system());

        return $user;
    }
}
