<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Approval\ApprovalService;
use App\Chat\ChatService;
use App\Entity\AgentMessage;
use App\Entity\ApprovalRequest;
use App\Enum\AgentMessageStatus;
use App\Enum\DataCategory;

/**
 * Agent-to-agent communication is mediated: only explicit rules allow it, per data category,
 * optionally with human approval, never across a provider's data-flow restrictions.
 */
final class AgentCommunicationTest extends FunctionalTestCase
{
    /** @return array{0: \App\Entity\Agent, 1: \App\Entity\Agent, 2: \App\Entity\Conversation} */
    private function setUpAgents(bool $targetAllowsPersonalData = true): array
    {
        $models = $this->fx->provider();
        $target = $this->fx->publish($this->fx->agent('Recht', $this->fx->provider(allowPersonalData: $targetAllowsPersonalData)['chat']));
        $source = $this->fx->publish($this->fx->agent('Vertrieb', $models['chat'], ['ask_agent']));
        $conversation = $this->fx->service(ChatService::class)->start($this->fx->admin, $source, false);

        return [$source, $target, $conversation];
    }

    private function ask(\App\Entity\Conversation $conversation, string $category): string
    {
        return $this->fx->service(ChatService::class)->send($conversation, $this->fx->admin, 'Frag nach [tool:ask_agent {"agent":"recht","category":"'.$category.'","question":"Ist die Klausel zulässig?"}]')->getContent();
    }

    /** @return list<AgentMessage> */
    private function messages(): array
    {
        return $this->em()->getRepository(AgentMessage::class)->findBy(['tenant' => $this->fx->tenant]);
    }

    public function testWithoutRuleCommunicationIsDeniedAndLogged(): void
    {
        [, , $conversation] = $this->setUpAgents();
        $this->ask($conversation, 'business');

        $messages = $this->messages();
        self::assertCount(1, $messages);
        self::assertSame(AgentMessageStatus::Denied, $messages[0]->getStatus());
        self::assertStringNotContainsString('Ist die Klausel zulässig?', implode("\n", array_map(static fn (array $r): string => json_encode($r['body']['messages'][0] ?? []) ?: '', \array_slice($this->llm()->chatRequests(), 1))), 'target agent was never called');
    }

    public function testRuleAllowsOnlyListedCategories(): void
    {
        [$source, $target, $conversation] = $this->setUpAgents();
        $this->fx->rule($source, $target, [DataCategory::Business]);

        $answer = $this->ask($conversation, 'business');
        self::assertStringContainsString('Antwort von Agent', $answer);
        self::assertSame(AgentMessageStatus::Delivered, $this->messages()[0]->getStatus());

        $this->ask($conversation, 'confidential');
        $statuses = array_map(static fn (AgentMessage $m): AgentMessageStatus => $m->getStatus(), $this->messages());
        self::assertContains(AgentMessageStatus::Denied, $statuses);
    }

    public function testPersonalDataNeverFlowsToProviderWithoutPermission(): void
    {
        [$source, $target, $conversation] = $this->setUpAgents(targetAllowsPersonalData: false);
        $this->fx->rule($source, $target, [DataCategory::Personal]);

        $this->ask($conversation, 'personal');
        $message = $this->messages()[0];
        self::assertSame(AgentMessageStatus::Denied, $message->getStatus());
        $audit = $this->em()->getConnection()->fetchOne("SELECT context::text FROM audit_log WHERE action = 'agent_message.denied' AND tenant_id = ? ORDER BY id DESC LIMIT 1", [$this->fx->tenant->getId()->toRfc4122()]);
        self::assertStringContainsString('data-flow', (string) $audit);
    }

    public function testRuleWithApprovalWaitsForHumanDecision(): void
    {
        [$source, $target, $conversation] = $this->setUpAgents();
        $this->fx->rule($source, $target, [DataCategory::Business], requiresApproval: true);
        $requestsBefore = \count($this->llm()->chatRequests());

        $this->ask($conversation, 'business');
        self::assertSame(AgentMessageStatus::PendingApproval, $this->messages()[0]->getStatus());
        // Only the source agent's two turns hit the model; the target agent was not run.
        self::assertSame($requestsBefore + 2, \count($this->llm()->chatRequests()));

        $approval = $this->em()->getRepository(ApprovalRequest::class)->findOneBy(['tenant' => $this->fx->tenant]);
        self::assertNotNull($approval);
        $approver = $this->fx->user('Justiziar', $this->fx->root, ['Unternehmensadministrator']);
        $this->fx->service(ApprovalService::class)->approve($approval, $approver, 'ok');

        self::assertSame(AgentMessageStatus::Delivered, $this->messages()[0]->getStatus());
        self::assertStringContainsString('Ist die Klausel zulässig?', $this->llm()->sentText());
    }

    public function testExpiredOrDisabledRulesHaveNoEffect(): void
    {
        [$source, $target, $conversation] = $this->setUpAgents();
        $rule = $this->fx->rule($source, $target, [DataCategory::Business]);
        $rule->setValidUntil(new \DateTimeImmutable('-1 day'));
        $this->em()->flush();

        $this->ask($conversation, 'business');
        self::assertSame(AgentMessageStatus::Denied, $this->messages()[0]->getStatus());
    }

    public function testTargetAgentInvisibleToUserIsDenied(): void
    {
        [$source, $target, $conversation] = $this->setUpAgents();
        $this->fx->rule($source, $target, [DataCategory::Business]);
        $secretUnit = $this->fx->unit('Fachabteilung');
        $target->getVisibleUnits()->add($secretUnit);
        $this->em()->flush();

        $answer = $this->ask($conversation, 'business');
        self::assertStringContainsString('nicht verwenden', $answer);
        self::assertSame([], $this->messages(), 'no agent message must be persisted for an access-denied target');
        $audit = $this->em()->getConnection()->fetchOne("SELECT context::text FROM audit_log WHERE action = 'agent_message.denied' AND tenant_id = ? ORDER BY id DESC LIMIT 1", [$this->fx->tenant->getId()->toRfc4122()]);
        self::assertStringContainsString('not visible to user', (string) $audit);
    }

    private function askPendingApproval(\App\Entity\Agent $source, \App\Entity\Agent $target): ApprovalRequest
    {
        $this->fx->rule($source, $target, [DataCategory::Business], requiresApproval: true);
        $conversation = $this->fx->service(ChatService::class)->start($this->fx->admin, $source, false);
        $this->ask($conversation, 'business');

        $approval = $this->em()->getRepository(ApprovalRequest::class)->findOneBy(['tenant' => $this->fx->tenant]);
        self::assertNotNull($approval);

        return $approval;
    }

    private function approveAndAssertFailed(ApprovalRequest $approval): void
    {
        $approver = $this->fx->user('Justiziar'.bin2hex(random_bytes(2)), $this->fx->root, ['Unternehmensadministrator']);
        $this->fx->service(ApprovalService::class)->approve($approval, $approver, 'ok');

        self::assertSame(\App\Enum\ApprovalStatus::Failed, $approval->getStatus());
        self::assertNotSame(AgentMessageStatus::Delivered, $this->messages()[0]->getStatus());
    }

    public function testApprovedMessageFailsWhenTargetVisibilityWasRevoked(): void
    {
        [$source, $target] = $this->setUpAgents();
        $approval = $this->askPendingApproval($source, $target);

        $secretUnit = $this->fx->unit('Fachabteilung');
        $target->getVisibleUnits()->add($secretUnit);
        $this->em()->flush();

        $this->approveAndAssertFailed($approval);
        self::assertStringContainsString('nicht mehr verwenden', (string) $approval->getResultMessage());
    }

    public function testApprovedMessageFailsWhenProviderApprovalWasRevoked(): void
    {
        [$source, $target] = $this->setUpAgents();
        $approval = $this->askPendingApproval($source, $target);

        $provider = $target->getChatModel()?->getProvider();
        self::assertNotNull($provider);
        $provider->revokeApproval();
        $this->em()->flush();

        $this->approveAndAssertFailed($approval);
    }

    public function testApprovedMessageFailsWhenDataCategoryClearanceWasRevoked(): void
    {
        $sourceModel = $this->fx->provider(allowPersonalData: true)['chat'];
        $targetModel = $this->fx->provider(allowPersonalData: true)['chat'];
        $source = $this->fx->publish($this->fx->agent('Vertrieb', $sourceModel, ['ask_agent']));
        $target = $this->fx->publish($this->fx->agent('Recht', $targetModel));
        $this->fx->rule($source, $target, [DataCategory::Personal], requiresApproval: true);
        $conversation = $this->fx->service(ChatService::class)->start($this->fx->admin, $source, false);
        $this->ask($conversation, 'personal');
        $approval = $this->em()->getRepository(ApprovalRequest::class)->findOneBy(['tenant' => $this->fx->tenant]);
        self::assertNotNull($approval);

        $provider = $target->getChatModel()?->getProvider();
        self::assertNotNull($provider);
        $provider->setAllowPersonalData(false);
        $this->em()->flush();

        $this->approveAndAssertFailed($approval);
        self::assertStringContainsString('Datenkategorie', (string) $approval->getResultMessage());
    }

    public function testApprovedMessageFailsWhenRuleWasWithdrawn(): void
    {
        [$source, $target] = $this->setUpAgents();
        $approval = $this->askPendingApproval($source, $target);

        $rule = $this->em()->getRepository(\App\Entity\CommunicationRule::class)->findOneBy(['tenant' => $this->fx->tenant]);
        self::assertNotNull($rule);
        $rule->setValidUntil(new \DateTimeImmutable('-1 day'));
        $this->em()->flush();

        $approver = $this->fx->user('Justiziar'.bin2hex(random_bytes(2)), $this->fx->root, ['Unternehmensadministrator']);
        $this->fx->service(ApprovalService::class)->approve($approval, $approver, 'ok');

        self::assertSame(\App\Enum\ApprovalStatus::Failed, $approval->getStatus());
        self::assertSame(AgentMessageStatus::Denied, $this->messages()[0]->getStatus());
    }
}
