<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ReviewStatus;
use App\Repository\AgentRepository;
use App\Repository\ApprovalRequestRepository;
use App\Repository\ConversationRepository;
use App\Repository\KnowledgeProposalRepository;
use App\Security\Voter\AppVoter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractAppController
{
    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function index(
        AgentRepository $agents,
        ConversationRepository $conversations,
        ApprovalRequestRepository $approvals,
        KnowledgeProposalRepository $proposals,
    ): Response {
        $user = $this->currentUser();
        if (null === $user->getTenant()) {
            return $this->redirectToRoute('platform_tenants');
        }
        $tenant = $user->requireTenant();

        $usable = array_values(array_filter($agents->findPublished($tenant), fn ($a): bool => $this->isGranted(AppVoter::AGENT_USE, $a)));
        $pendingApprovals = array_filter($approvals->findPending($tenant), fn ($a): bool => $this->isGranted(AppVoter::APPROVAL_DECIDE, $a));
        $pendingProposals = array_filter($proposals->findByStatus($tenant, ReviewStatus::Pending), fn ($p): bool => $this->isGranted(AppVoter::PROPOSAL_REVIEW, $p));

        return $this->render('dashboard/index.html.twig', [
            'agents' => $usable,
            'conversations' => $conversations->findForUser($user, 8),
            'pendingApprovalCount' => \count($pendingApprovals),
            'pendingProposalCount' => \count($pendingProposals),
        ]);
    }
}
