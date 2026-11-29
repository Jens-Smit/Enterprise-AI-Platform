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
}
