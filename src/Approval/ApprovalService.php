<?php

declare(strict_types=1);

namespace App\Approval;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Communication\AgentCommunicationMediator;
use App\Entity\Agent;
use App\Entity\ApprovalExecutionJob;
use App\Entity\ApprovalRequest;
use App\Entity\Conversation;
use App\Entity\OrgUnit;
use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\ApprovalStatus;
use App\Enum\ApprovalType;
use App\Enum\AuditOutcome;
use App\Message\ExecuteApprovalAction;
use App\Repository\ApprovalExecutionJobRepository;
use App\Security\ApprovalPolicy;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Human approval of external actions. The decision and its outbox job are committed
 * atomically; the external action (e-mail, agent-to-agent call) is dispatched only after
 * that commit and executes via the ApprovalActionExecutor (P0.4). Concurrent decisions
 * are serialized by conditional status updates on the request row, not by row locks
 * (locking refreshes on this entity are not portable across nullable associations).
 */
class ApprovalService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApprovalExecutionJobRepository $jobs,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly ApprovalPolicy $policy,
        private readonly MessageBusInterface $bus,
        #[Autowire(lazy: true)] private readonly AgentCommunicationMediator $mediator,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function create(Tenant $tenant, ApprovalType $type, string $title, array $payload, ?User $requestedBy, ?Agent $agent, ?Conversation $conversation, ?OrgUnit $approverUnit): ApprovalRequest
    {
        $request = new ApprovalRequest($tenant, $type, $title, $payload, $requestedBy, $agent, $conversation, $approverUnit);
        $this->em->persist($request);
        $this->em->flush();
        $this->audit->log('approval.request', resourceType: 'approval', resourceId: $request->getId()->toRfc4122(), context: ['type' => $type->value, 'agent' => $agent?->getId()->toRfc4122()], tenant: $tenant);

        return $request;
    }

    /**
     * Records the human decision and schedules the external action. The action itself
     * never runs inside this transaction (P0.4): e-mail and LLM calls start only after
     * the decision and the outbox job are committed.
     */
    public function approve(ApprovalRequest $request, User $decider, ?string $comment): void
    {
        $this->assertTenant($request, $decider);

        $this->em->wrapInTransaction(function () use ($request, $decider, $comment): void {
            $this->transition($request, [ApprovalStatus::Pending], ApprovalStatus::Approved, $decider, $comment);
            $job = $this->jobs->findOneByApproval($request) ?? new ApprovalExecutionJob($request);
            $this->em->persist($job);
            $this->em->flush();
        });

        $this->audit->log('approval.approve', AuditOutcome::Success, 'approval', $request->getId()->toRfc4122(), ['type' => $request->getType()->value], $request->getTenant(), AuditActor::user($decider));

        try {
            $this->bus->dispatch(new ExecuteApprovalAction($request->getId()->toRfc4122()));
        } catch (MessengerException $e) {
            // The committed outbox job is the safety net: the sweep command re-dispatches it.
            $this->logger->error('Dispatching the approved action failed; it stays queued.', ['approval' => $request->getId()->toRfc4122(), 'exception' => $e]);
        }
    }

    public function reject(ApprovalRequest $request, User $decider, ?string $comment): void
    {
        $this->assertTenant($request, $decider);
        $this->em->wrapInTransaction(function () use ($request, $decider, $comment): void {
            $this->transition($request, [ApprovalStatus::Pending], ApprovalStatus::Rejected, $decider, $comment);
            if (ApprovalType::AgentMessage === $request->getType()) {
                $this->mediator->rejectApproved($request);
            }
            $this->em->flush();
        });
        $this->audit->log('approval.reject', AuditOutcome::Success, 'approval', $request->getId()->toRfc4122(), ['type' => $request->getType()->value], $request->getTenant(), AuditActor::user($decider));
    }

    /**
     * Withdraws a pending or already approved request before its action has run. The
     * outbox job then refuses to execute (revocation check) and fails in a traceable way.
     */
    public function cancel(ApprovalRequest $request, User $by, ?string $comment): void
    {
        $this->assertTenant($request, $by);
        $this->em->wrapInTransaction(function () use ($request, $by, $comment): void {
            $this->transition($request, [ApprovalStatus::Pending, ApprovalStatus::Approved], ApprovalStatus::Cancelled, $by, $comment);
            $this->em->flush();
        });
        $this->audit->log('approval.cancel', AuditOutcome::Success, 'approval', $request->getId()->toRfc4122(), ['type' => $request->getType()->value], $request->getTenant(), AuditActor::user($by));
    }

    /**
     * Atomic status transition: the conditional UPDATE succeeds for exactly one of several
     * concurrent callers (affected rows = 1), everyone else gets the "already decided" error.
     *
     * @param list<ApprovalStatus> $from
     */
    private function transition(ApprovalRequest $request, array $from, ApprovalStatus $to, ?User $by, ?string $comment): void
    {
        $connection = $this->em->getConnection();
        $affected = $connection->executeStatement(
            'UPDATE approval_request SET status = :to, decided_by_id = :decider, decided_at = :now, decision_comment = :comment WHERE id = :id AND status IN (:from)',
            [
                'to' => $to->value,
                'decider' => $by?->getId()->toBinary(),
                'now' => new \DateTimeImmutable(),
                'comment' => $comment,
                'id' => $request->getId()->toBinary(),
                'from' => array_map(static fn (ApprovalStatus $s): string => $s->value, $from),
            ],
            ['to' => 'string', 'decider' => 'uuid', 'now' => 'datetime_immutable', 'comment' => 'text', 'id' => 'uuid', 'from' => ArrayParameterType::STRING],
        );
        if (1 !== $affected) {
            throw new \DomainException('Diese Anfrage wurde bereits entschieden.');
        }
        $this->em->refresh($request);
    }

    private function assertTenant(ApprovalRequest $request, User $decider): void
    {
        if (!$decider->belongsTo($request->getTenant())) {
            throw new \DomainException('Cross-tenant decision denied.');
        }
        if (!$this->policy->canDecide($decider, $request)) {
            throw new \DomainException('Sie dürfen diese Anfrage nicht entscheiden (eigene Anfrage oder fehlende Berechtigung).');
        }
    }
}
