<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Approval\ApprovalService;
use App\Chat\ChatService;
use App\Entity\ApprovalRequest;
use App\Enum\ApprovalStatus;

/**
 * Tools with external effects (e-mail) only run after a human approval by someone else.
 */
final class ApprovalTest extends FunctionalTestCase
{
    private function requestEmail(string $to = 'kunde@partner.test'): ApprovalRequest
    {
        $agent = $this->fx->publish($this->fx->agent('Mailer', $this->fx->provider()['chat'], ['send_email']));
        $requester = $this->fx->user('Rita', $this->fx->root);
        $chat = $this->fx->service(ChatService::class);
        $chat->send($chat->start($requester, $agent, false), $requester, 'Bitte senden [tool:send_email {"to":"'.$to.'","subject":"Angebot","body":"Anbei das Angebot."}]');

        $requests = $this->em()->getRepository(ApprovalRequest::class)->findBy(['tenant' => $this->fx->tenant]);
        self::assertCount(1, $requests);

        return $requests[0];
    }

    public function testEmailIsOnlySentAfterApprovalByAnotherPerson(): void
    {
        $request = $this->requestEmail();
        self::assertSame(ApprovalStatus::Pending, $request->getStatus());
        self::assertEmailCount(0);

        $service = $this->fx->service(ApprovalService::class);
        $requester = $request->getRequestedBy();
        self::assertNotNull($requester);
        try {
            $service->approve($request, $requester, null);
            self::fail('Requester approved own request.');
        } catch (\DomainException) {
        }

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        $this->press('/approvals/'.$request->getId(), 'Freigeben und ausführen');
        self::assertResponseRedirects();
        // The kernel resets the entity manager after each request: reload.
        $request = $this->em()->find(ApprovalRequest::class, $request->getId());
        self::assertNotNull($request);
        self::assertSame(ApprovalStatus::Executed, $request->getStatus());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailHeaderSame($email, 'To', 'kunde@partner.test');
        self::assertEmailTextBodyContains($email, 'Anbei das Angebot.');

        // A second decision is impossible (row lock + status check).
        $admin = $this->em()->find(\App\Entity\User::class, $this->fx->admin->getId());
        self::assertNotNull($admin);
        $this->expectException(\DomainException::class);
        $service->approve($request, $admin, null);
    }

    public function testRejectedEmailIsNeverSent(): void
    {
        $request = $this->requestEmail();
        $this->fx->service(ApprovalService::class)->reject($request, $this->fx->admin, 'Nicht freigegeben');

        self::assertSame(ApprovalStatus::Rejected, $request->getStatus());
        self::assertEmailCount(0);
    }

    public function testRecipientDomainAllowList(): void
    {
        $this->fx->tenant->setAllowedEmailDomains(['firma.test']);
        $this->em()->flush();
        $agent = $this->fx->publish($this->fx->agent('Mailer', $this->fx->provider()['chat'], ['send_email']));
        $chat = $this->fx->service(ChatService::class);
        $reply = $chat->send($chat->start($this->fx->admin, $agent, false), $this->fx->admin, 'x [tool:send_email {"to":"extern@gmail.com","subject":"a","body":"b"}]');

        self::assertSame([], $this->em()->getRepository(ApprovalRequest::class)->findBy(['tenant' => $this->fx->tenant]));
        self::assertStringContainsString('nicht freigegeben', $reply->getContent());
    }

    public function testEmployeeWithoutPermissionCannotDecide(): void
    {
        $request = $this->requestEmail();
        $colleague = $this->fx->user('Kai', $this->fx->root);
        $this->loginAs($colleague);
        $this->client->request('GET', '/approvals/'.$request->getId());
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testApproveCommitsDecisionBeforeAnyExternalAction(): void
    {
        $request = $this->requestEmail();
        $service = $this->fx->service(ApprovalService::class);
        $approver = $this->fx->user('Chefin', $this->fx->root, ['Unternehmensadministrator']);
        $service->approve($request, $approver, 'ok');

        self::assertSame(ApprovalStatus::Executed, $request->getStatus());
        self::assertEmailCount(1);
        $job = $request->getExecutionJob();
        self::assertNotNull($job);
        self::assertSame(\App\Enum\ApprovalJobStatus::Executed, $job->getStatus());
        self::assertSame(1, $job->getAttempts());
    }

    public function testSecondDispatchOfSameApprovalDoesNotDuplicateTheAction(): void
    {
        $request = $this->requestEmail();
        $service = $this->fx->service(ApprovalService::class);
        $approver = $this->fx->user('Chefin', $this->fx->root, ['Unternehmensadministrator']);
        $service->approve($request, $approver, 'ok');
        self::assertEmailCount(1);

        $executor = $this->fx->service(\App\Approval\ApprovalActionExecutor::class);
        $executor->execute($request->getId()->toRfc4122());
        $executor->execute($request->getId()->toRfc4122());

        // a repeated dispatch must never send the e-mail twice
        self::assertEmailCount(1);
        $job = $request->getExecutionJob();
        self::assertNotNull($job);
        self::assertSame(\App\Enum\ApprovalJobStatus::Executed, $job->getStatus());
    }

    public function testStaleClaimFromCrashedWorkerDoesNotReRunTheAction(): void
    {
        $request = $this->requestEmail();
        $service = $this->fx->service(ApprovalService::class);
        $approver = $this->fx->user('Chefin', $this->fx->root, ['Unternehmensadministrator']);

        // Simulate a worker that claimed the job, sent nothing and crashed.
        $request->markApproved($approver, null);
        $job = new \App\Entity\ApprovalExecutionJob($request);
        $job->releaseForRetry();
        $job->markFailed('x');
        $job->releaseForRetry();
        $this->em()->persist($job);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement(
            'UPDATE approval_execution_job SET status = :processing, started_at = :stale, attempts = 1 WHERE id = :id',
            ['processing' => \App\Enum\ApprovalJobStatus::Processing->value, 'stale' => new \DateTimeImmutable('-1 hour'), 'id' => $job->getId()->toBinary()],
            ['processing' => 'string', 'stale' => 'datetime_immutable', 'id' => 'uuid'],
        );
        $this->em()->flush();

        $executor = $this->fx->service(\App\Approval\ApprovalActionExecutor::class);
        $executor->execute($request->getId()->toRfc4122());

        // an unconfirmed crashed claim must not re-run the external action
        self::assertEmailCount(0);
        $this->em()->refresh($job);
        self::assertSame(\App\Enum\ApprovalJobStatus::Failed, $job->getStatus());
        self::assertStringContainsString('Absturz', (string) $job->getLastError());
    }

    public function testRevokedApprovalPreventsExecutionOfPendingJob(): void
    {
        $request = $this->requestEmail();
        $service = $this->fx->service(ApprovalService::class);
        $approver = $this->fx->user('Chefin', $this->fx->root, ['Unternehmensadministrator']);

        // Decision committed, but the worker did not start yet.
        $em = $this->em();
        $request->markApproved($approver, null);
        $job = new \App\Entity\ApprovalExecutionJob($request);
        $em->persist($job);
        $em->flush();
        self::assertSame(\App\Enum\ApprovalJobStatus::Pending, $job->getStatus());

        $service->cancel($request, $approver, 'Doch nicht.');

        $executor = $this->fx->service(\App\Approval\ApprovalActionExecutor::class);
        $executor->execute($request->getId()->toRfc4122());

        // a revoked approval must never execute
        self::assertEmailCount(0);
        self::assertSame(ApprovalStatus::Cancelled, $request->getStatus());
        $em->refresh($job);
        self::assertSame(\App\Enum\ApprovalJobStatus::Failed, $job->getStatus());
    }

    public function testNonRetryableFailureMarksJobFailedWithoutRetry(): void
    {
        $request = $this->requestEmail();

        // The recipient allow-list is revoked after the approval was created but before
        // the job executes: a non-retryable, traceable failure – never a silent send.
        $request->getTenant()->setAllowedEmailDomains(['andere-firma.test']);
        $this->em()->flush();

        $approver = $this->fx->user('Chefin', $this->fx->root, ['Unternehmensadministrator']);
        $this->fx->service(ApprovalService::class)->approve($request, $approver, null);

        self::assertEmailCount(0);
        self::assertSame(ApprovalStatus::Failed, $request->getStatus());
        $job = $request->getExecutionJob();
        self::assertNotNull($job);
        self::assertSame(\App\Enum\ApprovalJobStatus::Failed, $job->getStatus());
        self::assertSame(1, $job->getAttempts(), 'a non-retryable failure must not be retried');
        self::assertStringContainsString('nicht mehr freigegeben', (string) $request->getResultMessage());
    }
}
