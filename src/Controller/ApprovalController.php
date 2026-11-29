<?php

declare(strict_types=1);

namespace App\Controller;

use App\Approval\ApprovalService;
use App\Enum\ApprovalStatus;
use App\Enum\Permission;
use App\Repository\ApprovalRequestRepository;
use App\Security\Voter\AppVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Approval inbox for actions with external effect (e-mail sending, agent-to-agent requests).
 */
#[Route('/approvals')]
final class ApprovalController extends AbstractAppController
{
    public function __construct(private readonly ApprovalRequestRepository $approvals)
    {
    }

    #[Route('', name: 'app_approval_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->member();
        $tenant = $user->requireTenant();
        $canDecideAny = $this->isPermitted(Permission::ApprovalDecide);

        return $this->render('approval/index.html.twig', [
            'pending' => array_values(array_filter($this->approvals->findPending($tenant), fn ($a): bool => $this->isGranted(AppVoter::APPROVAL_DECIDE, $a))),
            'decided' => $canDecideAny ? array_values(array_filter($this->approvals->findDecided($tenant, 50), fn ($a): bool => $this->isGranted(AppVoter::APPROVAL_DECIDE, $a) || $a->getDecidedBy() === $user)) : [],
            'mine' => $this->approvals->findRequestedBy($user, 50),
        ]);
    }

    #[Route('/{id}', name: 'app_approval_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        $approval = $this->findOr404($this->approvals, $id);
        $user = $this->member();
        $isRequester = $approval->getRequestedBy() === $user;
        $canDecide = $this->isGranted(AppVoter::APPROVAL_DECIDE, $approval);
        if (!$isRequester && !$canDecide && $approval->getDecidedBy() !== $user) {
            throw $this->createNotFoundException();
        }

        return $this->render('approval/show.html.twig', ['approval' => $approval, 'canDecide' => $canDecide && $approval->isPending()]);
    }

    #[Route('/{id}/decide', name: 'app_approval_decide', methods: ['POST'])]
    public function decide(Request $request, string $id, ApprovalService $service): Response
    {
        $approval = $this->findOr404($this->approvals, $id);
        $this->denyAccessUnlessGranted(AppVoter::APPROVAL_DECIDE, $approval);
        $this->requireCsrf($request, 'approval_'.$approval->getId());
        if (!$approval->isPending()) {
            $this->addFlash('error', 'Diese Anfrage wurde bereits entschieden.');

            return $this->redirectToRoute('app_approval_show', ['id' => $approval->getId()]);
        }
        $comment = $this->optionalString($request, 'comment', 2000);
        try {
            if ('approve' === $request->request->get('decision')) {
                $service->approve($approval, $this->member(), $comment);
                $this->addFlash(ApprovalStatus::Approved === $approval->getStatus() ? 'success' : 'error', (string) ($approval->getResultMessage() ?? 'Die Aktion wird ausgeführt.'));
            } else {
                $service->reject($approval, $this->member(), $comment);
                $this->addFlash('success', 'Die Anfrage wurde abgelehnt.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_approval_index');
    }

    #[Route('/{id}/cancel', name: 'app_approval_cancel', methods: ['POST'])]
    public function cancel(Request $request, string $id, ApprovalService $service): Response
    {
        $approval = $this->findOr404($this->approvals, $id);
        $this->denyAccessUnlessGranted(AppVoter::APPROVAL_DECIDE, $approval);
        $this->requireCsrf($request, 'approval_'.$approval->getId());
        try {
            $service->cancel($approval, $this->member(), $this->optionalString($request, 'comment', 2000));
            $this->addFlash('success', 'Die Anfrage wurde zurückgezogen; eine Ausführung wird verhindert.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_approval_index');
    }
}
