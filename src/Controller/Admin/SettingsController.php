<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Enum\Permission;
use App\Form\TenantSettingsType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SettingsController extends AbstractAppController
{
    #[Route('/admin/settings', name: 'admin_settings', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em, AuditLogger $audit): Response
    {
        $this->denyUnlessPermission(Permission::TenantSettings);
        $tenant = $this->tenant();
        $form = $this->createForm(TenantSettingsType::class, $tenant);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $audit->log('tenant.settings.update', resourceType: 'tenant', resourceId: $tenant->getId()->toRfc4122(), context: [
                'mfaRequiredForAll' => $tenant->isMfaRequiredForAll(),
                'fourEyesApproval' => $tenant->isFourEyesApproval(),
                'chatRetentionDays' => $tenant->getChatRetentionDays(),
                'monthlyTokenBudget' => $tenant->getMonthlyTokenBudget(),
                'allowedEmailDomains' => $tenant->getAllowedEmailDomains(),
            ]);
            $this->addFlash('success', 'Die Einstellungen wurden gespeichert.');

            return $this->redirectToRoute('admin_settings');
        }
        if ($form->isSubmitted()) {
            $em->refresh($tenant);
        }

        return $this->render('admin/settings.html.twig', ['form' => $form]);
    }
}
