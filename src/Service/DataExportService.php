<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChatMessage;
use App\Entity\User;
use App\Repository\ApprovalRequestRepository;
use App\Repository\ConversationRepository;

/**
 * Export of a user's own data (conversations and requested approvals) as JSON.
 */
class DataExportService
{
    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ApprovalRequestRepository $approvals,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(User $user): array
    {
        $conversations = [];
        foreach ($this->conversations->findForUser($user, 10000) as $conversation) {
            $conversations[] = [
                'id' => $conversation->getId()->toRfc4122(),
                'title' => $conversation->getTitle(),
                'agent' => $conversation->getAgent()->getName(),
                'test' => $conversation->isTest(),
                'createdAt' => $conversation->getCreatedAt()->format(\DATE_ATOM),
                'messages' => array_map(static fn (ChatMessage $m): array => [
                    'role' => $m->getRole()->value,
                    'content' => $m->getContent(),
                    'sources' => $m->getSources(),
                    'createdAt' => $m->getCreatedAt()->format(\DATE_ATOM),
                ], $conversation->getMessages()->toArray()),
            ];
        }
        $approvals = [];
        foreach ($this->approvals->findRequestedBy($user, 10000) as $approval) {
            $approvals[] = [
                'id' => $approval->getId()->toRfc4122(),
                'type' => $approval->getType()->value,
                'title' => $approval->getTitle(),
                'status' => $approval->getStatus()->value,
                'createdAt' => $approval->getCreatedAt()->format(\DATE_ATOM),
            ];
        }

        return [
            'exportedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'user' => ['email' => $user->getEmail(), 'displayName' => $user->getDisplayName(), 'createdAt' => $user->getCreatedAt()->format(\DATE_ATOM)],
            'conversations' => $conversations,
            'approvalRequests' => $approvals,
        ];
    }
}
