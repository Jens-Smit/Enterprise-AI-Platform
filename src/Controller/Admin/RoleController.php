<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\Role;
use App\Enum\Permission;
use App\Form\RoleFormType;
use App\Repository\RoleRepository;
use App\Security\RoleAssignmentGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/roles')]
final class RoleController extends AbstractAppController
{
    public function __construct(
        private readonly RoleRepository $roles,
        private readonly RoleAssignmentGuard $guard,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'admin_role_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessPermission(Permission::RoleManage);

        return $this->render('admin/role/index.html.twig', ['roles' => $this->roles->findAllForTenant($this->tenant(), ['name' => 'ASC'])]);
    }

    #[Route('/new', name: 'admin_role_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessPermission(Permission::RoleManage);

        return $this->handleForm($request, new Role($this->tenant(), ''), true);
    }

    #[Route('/{id}/edit', name: 'admin_role_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::RoleManage);

        return $this->handleForm($request, $this->findOr404($this->roles, $id), false);
    }

    #[Route('/{id}/delete', name: 'admin_role_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::RoleManage);
        $role = $this->findOr404($this->roles, $id);
        $this->requireCsrf($request, 'role_delete_'.$role->getId());
        if ($role->isSystem() || !$this->guard->canAssign($this->member(), $role)) {
            $this->addFlash('error', 'Diese Rolle kann nicht gelöscht werden.');

            return $this->redirectToRoute('admin_role_index');
        }
        $name = $role->getName();
        $this->em->remove($role);
        $this->em->flush();
        $this->audit->log('role.delete', resourceType: 'role', resourceId: $id, context: ['name' => $name]);
        $this->addFlash('success', 'Die Rolle wurde gelöscht. Sie ist niemandem mehr zugewiesen.');

        return $this->redirectToRoute('admin_role_index');
    }

    private function handleForm(Request $request, Role $role, bool $isNew): Response
    {
        $actor = $this->member();
        // System roles and roles above the actor's own permissions are read-only for them.
        $locked = $role->isSystem() || (!$isNew && !$this->guard->canAssign($actor, $role));
        $form = $this->createForm(RoleFormType::class, $role, ['locked' => $locked]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->guard->canGrantPermissions($actor, $role->getPermissions(), $role->getScope())) {
                $this->em->refresh($role);
                $this->addFlash('error', 'Sie können keine Berechtigungen vergeben, die Sie selbst nicht (in diesem Geltungsbereich) besitzen.');

                return $this->render('admin/role/form.html.twig', ['form' => $form, 'role' => $isNew ? null : $role]);
            }
            if ($isNew) {
                $this->em->persist($role);
            }
            $this->em->flush();
            $this->audit->log($isNew ? 'role.create' : 'role.update', resourceType: 'role', resourceId: $role->getId()->toRfc4122(), context: [
                'name' => $role->getName(),
                'scope' => $role->getScope()->value,
                'permissions' => array_map(static fn (Permission $p): string => $p->value, $role->getPermissions()),
            ]);
            $this->addFlash('success', 'Gespeichert.');

            return $this->redirectToRoute('admin_role_index');
        }

        return $this->render('admin/role/form.html.twig', ['form' => $form, 'role' => $isNew ? null : $role]);
    }
}
