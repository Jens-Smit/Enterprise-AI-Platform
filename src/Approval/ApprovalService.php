<?php

declare(strict_types=1);

namespace App\Approval;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Communication\AgentCommunicationMediator;
use App\Entity\Agent;
use App\Entity\ApprovalRequest;
use App\Entity\Conversation;
use App\Entity\OrgUnit;
use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\ApprovalType;
use App\Enum\AuditOutcome;
use App\Security\ApprovalPolicy;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Human approval of external actions. Execution happens only after an authorized
 * decision (see AppVoter::APPROVAL_DECIDE) and is recorded in the audit log.
 */
class ApprovalService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly ApprovalPolicy $policy,
        #[Autowire(lazy: true)]
        private readonly AgentCommunicationMediator $mediator,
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

    public function approve(ApprovalRequest $request, User $decider, ?string $comment): void
    {
        $this->assertTenant($request, $decider);
        $this->em->wrapInTransaction(fn () => $this->doApprove($request, $decider, $comment));
    }

    private function doApprove(ApprovalRequest $request, User $decider, ?string $comment): void
    {
        $this->lockPending($request);
        try {
            $result = match ($request->getType()) {
                ApprovalType::EmailSend => $this->sendEmail($request),
                ApprovalType::AgentMessage => $this->mediator->executeApproved($request, $decider),
            };
            $request->markExecuted($decider, $comment, $result);
            $outcome = AuditOutcome::Success;
        } catch (\Throwable $e) {
            $this->logger->error('Approved action failed.', ['approval' => $request->getId()->toRfc4122(), 'exception' => $e]);
            $request->markFailed($decider, $comment, $e instanceof \DomainException ? $e->getMessage() : 'Ausführung fehlgeschlagen: '.$e->getMessage());
            $outcome = AuditOutcome::Failure;
        }
        $this->em->flush();
        $this->audit->log('approval.approve', $outcome, 'approval', $request->getId()->toRfc4122(), ['type' => $request->getType()->value], $request->getTenant(), AuditActor::user($decider));
    }

    public function reject(ApprovalRequest $request, User $decider, ?string $comment): void
    {
        $this->assertTenant($request, $decider);
        $this->em->wrapInTransaction(function () use ($request, $decider, $comment): void {
            $this->lockPending($request);
            $request->reject($decider, $comment);
            if (ApprovalType::AgentMessage === $request->getType()) {
                $this->mediator->rejectApproved($request);
            }
            $this->em->flush();
        });
        $this->audit->log('approval.reject', AuditOutcome::Success, 'approval', $request->getId()->toRfc4122(), ['type' => $request->getType()->value], $request->getTenant(), AuditActor::user($decider));
    }

    private function sendEmail(ApprovalRequest $request): string
    {
        $to = $request->getPayloadString('to');
        if (false === filter_var($to, \FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Ungültige Empfängeradresse.');
        }
        $email = (new Email())
            ->to($to)
            ->subject($request->getPayloadString('subject'))
            ->text($request->getPayloadString('body'));
        if (null !== $request->getRequestedBy()) {
            $email->replyTo($request->getRequestedBy()->getEmail());
        }
        $this->mailer->send($email);

        return 'E-Mail an '.$to.' wurde versendet.';
    }

    /**
     * Row lock + re-check so that two concurrent decisions can never execute an action twice.
     */
    private function lockPending(ApprovalRequest $request): void
    {
        $this->em->refresh($request, LockMode::PESSIMISTIC_WRITE);
        if (!$request->isPending()) {
            throw new \DomainException('Diese Anfrage wurde bereits entschieden.');
        }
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
