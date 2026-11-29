<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditLogger;
use App\Entity\OrgUnit;
use App\Entity\Role;
use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\OrgUnitType;
use App\Enum\Permission;
use App\Enum\RoleScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates a tenant with its default roles and the first company administrator.
 */
class TenantProvisioner
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array{tenant: Tenant, admin: User}
     */
    public function provision(string $name, string $slug, string $adminEmail, string $adminName, #[\SensitiveParameter] ?string $adminPassword): array
    {
        $tenant = new Tenant($name, $slug);
        $this->em->persist($tenant);

        $root = new OrgUnit($tenant, 'Unternehmensleitung', OrgUnitType::Division);
        $this->em->persist($root);

        $roles = $this->createDefaultRoles($tenant);

        $admin = new User($tenant, $adminEmail, $adminName);
        $admin->setPassword(null !== $adminPassword ? $this->hasher->hashPassword($admin, $adminPassword) : '!');
        $admin->addTenantRole($roles['admin']);
        $admin->addOrgUnit($root);
        $this->em->persist($admin);
        $this->em->flush();

        $this->audit->log('tenant.create', resourceType: 'tenant', resourceId: $tenant->getId()->toRfc4122(), context: ['slug' => $slug, 'admin' => $adminEmail], tenant: $tenant);

        return ['tenant' => $tenant, 'admin' => $admin];
    }

    /**
     * @return array<string, Role>
     */
    public function createDefaultRoles(Tenant $tenant): array
    {
        $definitions = [
            'admin' => ['Unternehmensadministrator', 'Vollzugriff auf die Verwaltung des Unternehmens.', Permission::cases(), RoleScope::Tenant, true],
            'department_lead' => ['Abteilungsleitung', 'Agenten, Wissen und Freigaben der eigenen Einheiten.', [Permission::AgentManage, Permission::AgentApprove, Permission::KnowledgeManage, Permission::KnowledgeReview, Permission::ApprovalDecide, Permission::UsageRead], RoleScope::OwnUnits, false],
            'team_lead' => ['Teamleitung', 'Agenten und Wissen des eigenen Teams pflegen.', [Permission::AgentManage, Permission::KnowledgeManage], RoleScope::OwnUnits, false],
            'knowledge_reviewer' => ['Wissensprüfer', 'Prüft und gibt Wissensvorschläge der eigenen Einheiten frei.', [Permission::KnowledgeReview], RoleScope::OwnUnits, false],
            'auditor' => ['Auditor', 'Lesender Zugriff auf Audit-Protokoll und aggregierte Nutzung.', [Permission::AuditRead, Permission::UsageRead], RoleScope::Tenant, false],
            'employee' => ['Mitarbeiter', 'Nutzung freigegebener Agenten. Keine Verwaltungsrechte.', [], RoleScope::Tenant, false],
        ];
        $roles = [];
        foreach ($definitions as $key => [$name, $description, $permissions, $scope, $system]) {
            $role = new Role($tenant, $name);
            $role->setDescription($description);
            $role->setPermissions($permissions);
            $role->setScope($scope);
            if ($system) {
                $role->markAsSystem();
            }
            $this->em->persist($role);
            $roles[$key] = $role;
        }

        return $roles;
    }
}
