<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ReviewStatus;
use App\Knowledge\KnowledgeService;
use App\Repository\KnowledgeProposalRepository;
use App\Security\Voter\AppVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Human-in-the-loop review of knowledge proposals (from users or agents).
 * Nothing enters a knowledge base without an explicit decision of an authorised reviewer.
 */
#[Route('/proposals')]
final class ProposalController extends AbstractAppController
{
    public function __construct(private readonly KnowledgeProposalRepository $proposals)
    {
    }

    #[Route('', name: 'app_proposal_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $status = ReviewStatus::tryFrom((string) $request->query->get('status', 'pending')) ?? ReviewStatus::Pending;
        $items = array_values(array_filter(
            $this->proposals->findByStatus($this->tenant(), $status),
            fn ($p): bool => $this->isGranted(AppVoter::PROPOSAL_REVIEW, $p),
        ));

        return $this->render('proposal/index.html.twig', ['proposals' => $items, 'status' => $status, 'statuses' => ReviewStatus::cases()]);
    }

    #[Route('/{id}', name: 'app_proposal_show', methods: ['GET', 'POST'])]
    public function show(Request $request, string $id, KnowledgeService $knowledge): Response
    {
        $proposal = $this->findOr404($this->proposals, $id);
        if (!$this->isGranted(AppVoter::PROPOSAL_REVIEW, $proposal)) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'proposal_'.$proposal->getId());
            if (ReviewStatus::Pending !== $proposal->getStatus()) {
                $this->addFlash('error', 'Dieser Vorschlag wurde bereits entschieden.');

                return $this->redirectToRoute('app_proposal_show', ['id' => $proposal->getId()]);
            }
            $comment = $this->optionalString($request, 'comment', 2000);
            if ('approve' === $request->request->get('decision')) {
                $content = $request->request->get('content');
                try {
                    $document = $knowledge->approveProposal($this->member(), $proposal, \is_string($content) ? mb_substr($content, 0, 500000) : null, $comment);
                } catch (\DomainException $e) {
                    $this->addFlash('error', $e->getMessage());

                    return $this->redirectToRoute('app_proposal_show', ['id' => $proposal->getId()]);
                }
                $this->addFlash('success', 'Der Vorschlag wurde übernommen.');

                return $this->redirectToRoute('app_document_show', ['id' => $document->getId()]);
            }
            $knowledge->rejectProposal($this->member(), $proposal, $comment);
            $this->addFlash('success', 'Der Vorschlag wurde abgelehnt.');

            return $this->redirectToRoute('app_proposal_index');
        }

        return $this->render('proposal/show.html.twig', ['proposal' => $proposal]);
    }
}
