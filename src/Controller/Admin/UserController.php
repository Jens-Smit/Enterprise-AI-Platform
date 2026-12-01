<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\OrgUnit;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\UserToken;
use App\Enum\Permission;
use App\Form\UserFormType;
use App\Repository\OrgUnitRepository;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use App\Repository\UserTokenRepository;
use App\Security\RoleAssignmentGuard;
use App\Service\AccountMailer;
use App\Service\MfaService;
use App\Service\UserTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * User administration. Accounts are invited (no admin-chosen passwords), roles can only
 * be granted within the actor's own permissions, and nobody can change their own roles.
 */
#[Route('/admin/users')]
final class UserController extends AbstractAppController
{
    private const LAST_ADMIN_MESSAGE = 'Das ist die letzte aktive Person mit der Rolle "Unternehmensadministrator". Vergeben Sie die Rolle zuerst an eine weitere Person, die sich bereits angemeldet hat.';

    public function __construct(
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly OrgUnitRepository $units,
        private readonly RoleAssignmentGuard $guard,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'admin_user_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);

        return $this->render('admin/user/index.html.twig', ['users' => $this->users->findForTenant($this->tenant())]);
    }

    #[Route('/new', name: 'admin_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request, UserPasswordHasherInterface $hasher, UserTokenService $tokens, AccountMailer $mailer, LoggerInterface $logger): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);
        $actor = $this->member();
        $user = new User($actor->requireTenant(), '', '');
        $form = $this->createForm(UserFormType::class, $user, ['is_new' => true, 'units' => $this->allUnits(), 'grantable_roles' => $this->grantableRoles($actor)]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $user->setEmail(mb_strtolower(trim($user->getEmail())));
            // Unusable random password until the invitation is accepted.
            $user->setPassword($hasher->hashPassword($user, bin2hex(random_bytes(32))));
            $this->applyRoles($actor, $user, $form->get('roles')->getData());
            $this->em->persist($user);
            $this->em->flush();
            $this->audit->log('user.create', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), context: ['email' => $user->getEmail(), 'roles' => $this->roleNames($user)]);

            $this->invite($user, $actor, $tokens, $mailer, $logger);

            return $this->redirectToRoute('admin_user_index');
        }

        return $this->render('admin/user/form.html.twig', ['form' => $form, 'user' => null]);
    }

    #[Route('/{id}/edit', name: 'admin_user_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);
        $actor = $this->member();
        $user = $this->tenantUser($id);
        $isSelf = $user === $actor;
        $wasActive = $user->isActive();
        $wasAdministrator = $user->isActive() && $user->isTenantAdministrator();
        $form = $this->createForm(UserFormType::class, $user, [
            'is_self' => $isSelf,
            'units' => $this->allUnits(),
            'grantable_roles' => $this->grantableRoles($actor),
        ]);
        $form->get('roles')->setData(array_values(array_filter($user->getTenantRoles()->toArray(), fn (Role $r): bool => $this->guard->canAssign($actor, $r))));
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$isSelf) {
                $this->applyRoles($actor, $user, $form->get('roles')->getData());
            } elseif ($wasActive !== $user->isActive()) {
                throw $this->createAccessDeniedException();
            }
            if ($wasAdministrator && !($user->isActive() && $user->isTenantAdministrator()) && !$this->otherAdministratorRemains($user)) {
                $this->em->refresh($user);
                $this->addFlash('error', self::LAST_ADMIN_MESSAGE);

                return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
            }
            $this->em->flush();
            $this->audit->log('user.update', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), context: [
                'roles' => $this->roleNames($user),
                'units' => array_values(array_map(static fn (OrgUnit $u): string => $u->getPath(), $user->getOrgUnits()->toArray())),
                'active' => $user->isActive(),
            ]);
            $this->addFlash('success', 'Gespeichert.');

            return $this->redirectToRoute('admin_user_index');
        }
        if ($form->isSubmitted()) {
            $this->em->refresh($user);
        }

        return $this->render('admin/user/form.html.twig', ['form' => $form, 'user' => $user]);
    }

    #[Route('/{id}/reset-mfa', name: 'admin_user_reset_mfa', methods: ['POST'])]
    public function resetMfa(Request $request, string $id, MfaService $mfa): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);
        $user = $this->tenantUser($id);
        $this->requireCsrf($request, 'user_reset_mfa_'.$user->getId());
        if ($user === $this->member()) {
            $this->addFlash('error', 'Die eigene MFA kann nur über "Mein Konto" verwaltet werden.');
        } else {
            $mfa->reset($user);
            $this->addFlash('success', 'Die Zwei-Faktor-Anmeldung wurde zurückgesetzt. Die Person muss sie bei der nächsten Anmeldung neu einrichten.');
        }

        return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
    }

    #[Route('/{id}/invite', name: 'admin_user_invite', methods: ['POST'])]
    public function resendInvite(Request $request, string $id, UserTokenService $tokens, AccountMailer $mailer, LoggerInterface $logger): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);
        $user = $this->tenantUser($id);
        $this->requireCsrf($request, 'user_invite_'.$user->getId());
        if (!$user->isActive()) {
            $this->addFlash('error', 'Deaktivierte Konten können nicht eingeladen werden.');
        } elseif (null !== $user->getLastLoginAt()) {
            $this->addFlash('error', 'Die Person hat sich bereits angemeldet. Für vergessene Passwörter gibt es "Passwort vergessen" auf der Anmeldeseite.');
        } else {
            $this->invite($user, $this->member(), $tokens, $mailer, $logger);
        }

        return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
    }

    #[Route('/{id}/delete', name: 'admin_user_delete', methods: ['POST'])]
    public function delete(Request $request, string $id, UserTokenRepository $tokens): Response
    {
        $this->denyUnlessPermission(Permission::UserManage);
        $actor = $this->member();
        $user = $this->tenantUser($id);
        $this->requireCsrf($request, 'user_delete_'.$user->getId());
        if ($user === $actor) {
            $this->addFlash('error', 'Das eigene Konto kann nicht gelöscht werden.');

            return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
        }
        foreach ($user->getTenantRoles() as $role) {
            if (!$this->guard->canAssign($actor, $role)) {
                $this->addFlash('error', 'Die Person hat Rollen mit Berechtigungen, die Sie selbst nicht besitzen.');

                return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
            }
        }
        if ($user->isActive() && $user->isTenantAdministrator() && !$this->otherAdministratorRemains($user)) {
            $this->addFlash('error', self::LAST_ADMIN_MESSAGE);

            return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
        }
        $email = $user->getEmail();
        $tokens->invalidateForUser($user);
        $this->em->remove($user);
        $this->em->flush();
        $this->audit->log('user.delete', resourceType: 'user', resourceId: $id, context: ['email' => $email]);
        $this->addFlash('success', 'Das Konto und alle privaten Gespräche der Person wurden gelöscht.');

        return $this->redirectToRoute('admin_user_index');
    }

    private function invite(User $user, User $actor, UserTokenService $tokens, AccountMailer $mailer, LoggerInterface $logger): void
    {
        $token = $tokens->issue($user, UserToken::PURPOSE_INVITE, new \DateInterval('P7D'));
        $link = $mailer->invitationLink($token);
        try {
            $mailer->sendInvitation($user, $link, $actor->getDisplayName());
            $this->addFlash('success', \sprintf('Die Einladung wurde an %s gesendet (7 Tage gültig).', $user->getEmail()));
        } catch (\Throwable $e) {
            $logger->error('Invitation mail failed.', ['exception' => $e]);
            $this->addFlash('error', 'Die Einladungs-E-Mail konnte nicht versendet werden. Prüfen Sie die Mailer-Konfiguration oder geben Sie den Link persönlich weiter.');
        }
        // Shown once to the inviting administrator so onboarding also works without a mail server.
        // Only possible for accounts that never signed in (see resendInvite), so no takeover of used accounts.
        $this->addFlash('invite_link', $link);
        $this->audit->log('user.invite', resourceType: 'user', resourceId: $user->getId()->toRfc4122());
    }

    private function tenantUser(string $id): User
    {
        $user = \Symfony\Component\Uid\Uuid::isValid($id) ? $this->users->find($id) : null;
        if (!$user instanceof User || !$user->belongsTo($this->tenant())) {
            throw $this->createNotFoundException();
        }

        return $user;
    }

    /**
     * Applies the selection for grantable roles only; roles outside the actor's power stay untouched.
     */
    /**
     * The tenant must always keep a usable administrator: platform administrators have no
     * access to tenant data by design and could not restore one.
     */
    private function otherAdministratorRemains(User $user): bool
    {
        return $this->users->countUsableAdministrators($user->requireTenant(), $user) > 0;
    }

    private function applyRoles(User $actor, User $user, mixed $selected): void
    {
        $selectedRoles = [];
        foreach (is_iterable($selected) ? $selected : [] as $role) {
            if ($role instanceof Role) {
                $selectedRoles[] = $role;
            }
        }
        foreach ($this->grantableRoles($actor) as $role) {
            if (\in_array($role, $selectedRoles, true)) {
                $user->addTenantRole($role);
            } else {
                $user->removeTenantRole($role);
            }
        }
    }

    /**
     * @return list<Role>
     */
    private function grantableRoles(User $actor): array
    {
        return array_values(array_filter(
            $this->roles->findAllForTenant($actor->requireTenant(), ['name' => 'ASC']),
            fn (Role $r): bool => $this->guard->canAssign($actor, $r),
        ));
    }

    /**
     * @return list<OrgUnit>
     */
    private function allUnits(): array
    {
        return array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($this->tenant()));
    }

    /**
     * @return list<string>
     */
    private function roleNames(User $user): array
    {
        return array_values(array_map(static fn (Role $r): string => $r->getName(), $user->getTenantRoles()->toArray()));
    }
}
