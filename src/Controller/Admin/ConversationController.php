<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Repository\ConversationRepository;
use App\Security\Voter\AppVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Exceptional inspection of private conversations: requires the tenant-wide permission
 * "conversation.inspect", a written reason, and is always audit-logged. The affected user
 * can see every inspection under "Mein Konto → Einsichtnahmen".
 */
#[Route('/admin/conversations')]
final class ConversationController extends AbstractAppController
{
    public function __construct(private readonly ConversationRepository $conversations)
    {
    }

    #[Route('', name: 'admin_conversation_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessPermission(\App\Enum\Permission::ConversationInspect);

        // Metadata only: owner, agent, timestamps, message count. No content.
        return $this->render('admin/conversation/index.html.twig', ['conversations' => $this->conversations->findRecentForTenant($this->tenant(), 200)]);
    }

    #[Route('/{id}/inspect', name: 'admin_conversation_inspect', methods: ['GET', 'POST'])]
    public function inspect(Request $request, string $id, AuditLogger $audit): Response
    {
        $conversation = $this->findOr404($this->conversations, $id);
        $this->denyAccessUnlessGranted(AppVoter::CONVERSATION_INSPECT, $conversation);

        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'inspect_'.$conversation->getId());
            $reason = $this->optionalString($request, 'reason', 1000);
            if (null === $reason || mb_strlen($reason) < 15) {
                $this->addFlash('error', 'Bitte geben Sie eine nachvollziehbare Begründung an (mindestens 15 Zeichen).');

                return $this->redirectToRoute('admin_conversation_inspect', ['id' => $conversation->getId()]);
            }
            $audit->log('conversation.inspect', resourceType: 'conversation', resourceId: $conversation->getId()->toRfc4122(), context: [
                'ownerId' => $conversation->getUser()->getId()->toRfc4122(),
                'reason' => $reason,
            ]);

            return $this->render('admin/conversation/show.html.twig', ['conversation' => $conversation, 'reason' => $reason]);
        }

        return $this->render('admin/conversation/reason.html.twig', ['conversation' => $conversation]);
    }
}
