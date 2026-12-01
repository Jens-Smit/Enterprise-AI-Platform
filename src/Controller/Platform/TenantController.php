<?php

declare(strict_types=1);

namespace App\Controller\Platform;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\UserToken;
use App\Form\TenantProvisionType;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use App\Service\AccountMailer;
use App\Service\TenantProvisioner;
use App\Service\UserTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Platform operator area (ROLE_PLATFORM_ADMIN, enforced in security.yaml access_control).
 * Platform administrators manage tenants but have no access to tenant content.
 */
#[Route('/platform/tenants')]
final class TenantController extends AbstractAppController
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'platform_tenants', methods: ['GET'])]
    public function index(UserRepository $users): Response
    {
        $this->denyAccessUnlessGranted('ROLE_PLATFORM_ADMIN');
        $tenants = $this->tenants->findBy([], ['name' => 'ASC']);
        $counts = [];
        foreach ($tenants as $tenant) {
            $counts[$tenant->getId()->toRfc4122()] = \count($users->findForTenant($tenant));
        }

        return $this->render('platform/tenants.html.twig', ['tenants' => $tenants, 'userCounts' => $counts]);
    }

    #[Route('/new', name: 'platform_tenant_new', methods: ['GET', 'POST'])]
    public function new(Request $request, TenantProvisioner $provisioner, UserRepository $users, UserTokenService $tokens, AccountMailer $mailer, LoggerInterface $logger): Response
    {
        $this->denyAccessUnlessGranted('ROLE_PLATFORM_ADMIN');
        $form = $this->createForm(TenantProvisionType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            /** @var array{name: ?string, slug: ?string, adminName: ?string, adminEmail: ?string} $data */
            $data = $form->getData();
            if (null !== $data['slug'] && null !== $this->tenants->findOneBy(['slug' => $data['slug']])) {
                $form->get('slug')->addError(new FormError('Dieses Kürzel ist bereits vergeben.'));
            }
            if (null !== $data['adminEmail'] && null !== $users->findOneByEmail(mb_strtolower($data['adminEmail']))) {
                $form->get('adminEmail')->addError(new FormError('Diese E-Mail-Adresse ist bereits registriert.'));
            }
        }
        if ($form->isSubmitted() && $form->isValid()) {
            // All fields are NotBlank-validated at this point.
            /** @var array{name: string, slug: string, adminName: string, adminEmail: string} $data */
            $data = $form->getData();
            $result = $provisioner->provision($data['name'], $data['slug'], mb_strtolower($data['adminEmail']), $data['adminName'], null);
            $token = $tokens->issue($result['admin'], UserToken::PURPOSE_INVITE, new \DateInterval('P7D'));
            $link = $mailer->invitationLink($token);
            try {
                $mailer->sendInvitation($result['admin'], $link, 'Plattformbetrieb');
                $this->addFlash('success', 'Das Unternehmen wurde angelegt und die Einladung versendet.');
            } catch (\Throwable $e) {
                $logger->error('Invitation mail failed.', ['exception' => $e]);
                $this->addFlash('error', 'Das Unternehmen wurde angelegt, die Einladungs-E-Mail konnte aber nicht versendet werden.');
            }
            $this->addFlash('invite_link', $link);

            return $this->redirectToRoute('platform_tenants');
        }

        return $this->render('platform/tenant_form.html.twig', ['form' => $form]);
    }

    #[Route('/{id}/toggle', name: 'platform_tenant_toggle', methods: ['POST'])]
    public function toggle(Request $request, string $id): Response
    {
        $this->denyAccessUnlessGranted('ROLE_PLATFORM_ADMIN');
        $tenant = Uuid::isValid($id) ? $this->tenants->find($id) : null;
        if (null === $tenant) {
            throw $this->createNotFoundException();
        }
        $this->requireCsrf($request, 'tenant_toggle_'.$tenant->getId());
        $tenant->setActive(!$tenant->isActive());
        $this->em->flush();
        $this->audit->log($tenant->isActive() ? 'tenant.activate' : 'tenant.deactivate', resourceType: 'tenant', resourceId: $tenant->getId()->toRfc4122(), tenant: $tenant);
        $this->addFlash('success', $tenant->isActive() ? 'Das Unternehmen wurde aktiviert.' : 'Das Unternehmen wurde deaktiviert. Alle Sitzungen seiner Benutzer sind beendet.');

        return $this->redirectToRoute('platform_tenants');
    }
}
