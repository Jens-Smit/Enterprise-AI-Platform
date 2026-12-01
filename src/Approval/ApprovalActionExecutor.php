<?php

declare(strict_types=1);

namespace App\Approval;

use App\Audit\AuditLogger;
use App\Communication\AgentCommunicationMediator;
use App\Entity\ApprovalExecutionJob;
use App\Entity\ApprovalRequest;
use App\Enum\ApprovalJobStatus;
use App\Enum\ApprovalType;
use App\Enum\AuditOutcome;
use App\Repository\ApprovalExecutionJobRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

/**
 * Executes the external action of an approved request exactly once (P0.4).
 *
 * Guarantees:
 * - the claim transition pending → processing is a conditional UPDATE, so only one of
 *   several concurrent workers/retries can execute the action;
 * - a worker that crashed mid-action leaves "processing" behind; the next attempt does
 *   not blindly re-run it (that could double-send the e-mail) but marks the job failed
 *   for manual clarification once the claim is provably stale;
 * - non-retryable errors (invalid payload, revoked permissions) fail the job without
 *   retries; temporary failures release the job for a controlled retry;
 * - the approval status and audit log always reflect the actual outcome.
 */
final class ApprovalActionExecutor
{
    private const STALE_CLAIM_SECONDS = 900;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApprovalExecutionJobRepository $jobs,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        #[Autowire(lazy: true)] private readonly AgentCommunicationMediator $mediator,
    ) {
    }

    public function execute(string $approvalId): void
    {
        $approval = Uuid::isValid($approvalId) ? $this->em->find(ApprovalRequest::class, Uuid::fromString($approvalId)) : null;
        if (null === $approval) {
            $this->logger->error('Approval execution skipped: request no longer exists.', ['approval' => $approvalId]);

            return;
        }
        $job = $this->jobs->findOneByApproval($approval);
        if (null === $job) {
            $job = new ApprovalExecutionJob($approval);
            $this->em->persist($job);
            $this->em->flush();
        }

        if (!$this->claim($job)) {
            $this->handleUnclaimableJob($job);

            return;
        }
        if ($job->attemptsExhausted()) {
            $this->fail($job, 'Ausführung nach zu vielen Versuchen abgebrochen.');
            $approval->markFailed($approval->getDecisionComment(), 'Die Aktion konnte nach mehreren Versuchen nicht ausgeführt werden.');
            $this->em->flush();
            $this->audit->log('approval.executed', AuditOutcome::Failure, 'approval', $approval->getId()->toRfc4122(), ['type' => $approval->getType()->value], $approval->getTenant());

            return;
        }
        if (!$approval->isApproved()) {
            // Revoked or otherwise invalid before the job started: never execute.
            $this->fail($job, 'Die Freigabe wurde zurückgezogen oder ist nicht mehr gültig.');
            $this->em->flush();

            return;
        }

        try {
            $result = match ($approval->getType()) {
                ApprovalType::EmailSend => $this->sendEmail($approval),
                ApprovalType::AgentMessage => $this->mediator->executeApproved($approval, $approval->getDecidedBy() ?? throw new \DomainException('Entscheider nicht mehr vorhanden.')),
            };
            $job->markExecuted();
            $approval->markExecuted($approval->getDecisionComment(), $result);
            $this->em->flush();
            $this->audit->log('approval.executed', AuditOutcome::Success, 'approval', $approval->getId()->toRfc4122(), ['type' => $approval->getType()->value], $approval->getTenant());
        } catch (\DomainException $e) {
            $this->fail($job, $e->getMessage());
            $approval->markFailed($approval->getDecisionComment(), $e->getMessage());
            $this->em->flush();
            $this->audit->log('approval.executed', AuditOutcome::Failure, 'approval', $approval->getId()->toRfc4122(), ['type' => $approval->getType()->value], $approval->getTenant());
        } catch (\Throwable $e) {
            if ($e instanceof \App\Ai\LlmException && $e->isRetryable()) {
                // Temporary failure: release the job and let the messenger retry with backoff.
                $job->releaseForRetry();
                $this->em->flush();
                $this->logger->warning('Approved action failed, will be retried.', ['approval' => $approval->getId()->toRfc4122(), 'exception' => $e]);

                throw $e;
            }
            // Provider refused permanently (revoked release, disabled model, …): fail.
            $this->fail($job, $e->getMessage());
            $approval->markFailed($approval->getDecisionComment(), $e->getMessage());
            $this->em->flush();
            $this->audit->log('approval.executed', AuditOutcome::Failure, 'approval', $approval->getId()->toRfc4122(), ['type' => $approval->getType()->value], $approval->getTenant());
        }
    }

    /**
     * Atomic claim: the UPDATE only succeeds for the single worker that moves the job
     * from pending to processing. Returns true for the claiming worker.
     */
    private function claim(ApprovalExecutionJob $job): bool
    {
        $affected = $this->em->getConnection()->executeStatement(
            'UPDATE approval_execution_job SET status = :processing, started_at = :now, attempts = attempts + 1 WHERE id = :id AND status = :pending',
            [
                'processing' => ApprovalJobStatus::Processing->value,
                'now' => new \DateTimeImmutable(),
                'id' => $job->getId()->toBinary(),
                'pending' => ApprovalJobStatus::Pending->value,
            ],
            ['processing' => 'string', 'now' => 'datetime_immutable', 'id' => 'uuid', 'pending' => 'string'],
        );

        $this->em->refresh($job);

        return 1 === $affected;
    }

    private function handleUnclaimableJob(ApprovalExecutionJob $job): void
    {
        if ($job->isProcessing() && null !== $job->getStartedAt()) {
            $age = time() - $job->getStartedAt()->getTimestamp();
            if ($age > self::STALE_CLAIM_SECONDS) {
                // A worker claimed the job but never reported back: the action may or may
                // not have happened. Never re-run it blindly; flag it for manual review.
                $this->fail($job, 'Ausführung nach einem Absturz unbestätigt – bitte das Ergebnis manuell prüfen.');
                $this->em->flush();

                return;
            }
        }
        // Another worker is (or was already) responsible for this job: nothing to do.
    }

    private function fail(ApprovalExecutionJob $job, string $error): void
    {
        $job->markFailed($error);
        $this->logger->error('Approved action failed permanently.', ['approval' => $job->getApprovalRequest()->getId()->toRfc4122(), 'error' => $error]);
    }

    private function sendEmail(ApprovalRequest $request): string
    {
        $to = $request->getPayloadString('to');
        if (false === filter_var($to, \FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Ungültige Empfängeradresse.');
        }
        // Re-validate the tenant's recipient allow-list at execution time: a permission
        // revoked after the approval must stop the action (no stale approvals, P0.3).
        $allowed = $request->getTenant()->getAllowedEmailDomains();
        $domain = substr((string) strrchr($to, '@'), 1);
        if ([] !== $allowed && !\in_array($domain, $allowed, true)) {
            throw new \DomainException(\sprintf('Empfängerdomain "%s" ist nicht mehr freigegeben.', $domain));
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
}
