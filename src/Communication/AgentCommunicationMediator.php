<?php

declare(strict_types=1);

namespace App\Communication;

use App\Agent\AgentRunner;
use App\Agent\AgentRuntimeResolver;
use App\Ai\LlmException;
use App\Ai\ProviderPolicy;
use App\Approval\ApprovalService;
use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\Agent;
use App\Entity\AgentMessage;
use App\Entity\ApprovalRequest;
use App\Entity\ChatMessage;
use App\Entity\CommunicationRule;
use App\Enum\AgentMessageStatus;
use App\Enum\ApprovalType;
use App\Enum\AuditOutcome;
use App\Enum\DataCategory;
use App\Enum\MessageRole;
use App\Enum\ToolExecutionStatus;
use App\Repository\AgentMessageRepository;
use App\Repository\AgentRepository;
use App\Repository\CommunicationRuleRepository;
use App\Security\AgentAccessPolicy;
use App\Service\BudgetExceededException;
use App\Service\BudgetGuard;
use App\Service\UsageRecorder;
use App\Tool\ToolContext;
use App\Tool\ToolResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Controlled intermediary for agent-to-agent communication.
 *
 * Agents never access another agent's knowledge or configuration directly. The target
 * agent receives only the question, runs without tools, and retrieves knowledge with the
 * permissions of the calling user — so no agent can obtain data the user could not see.
 */
class AgentCommunicationMediator
{
    public function __construct(
        private readonly AgentRepository $agents,
        private readonly CommunicationRuleRepository $rules,
        private readonly AgentMessageRepository $messages,
        private readonly AgentRuntimeResolver $resolver,
        private readonly AgentRunner $runner,
        private readonly ApprovalService $approvals,
        private readonly BudgetGuard $budget,
        private readonly UsageRecorder $usage,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly ProviderPolicy $providerPolicy,
        private readonly AgentAccessPolicy $accessPolicy,
    ) {
    }

    public function request(ToolContext $context, string $targetSlug, DataCategory $category, string $question): ToolResult
    {
        $source = $context->agent->agent;
        $tenant = $source->getTenant();
        $actor = AuditActor::agent($source, $context->user);

        if ($context->depth >= AgentRunner::MAX_DEPTH) {
            return ToolResult::denied('Weitergeleitete Agentenanfragen sind nicht erlaubt.');
        }
        $target = $this->agents->findOneBySlug($tenant, $targetSlug);
        if (null === $target || $target->getId()->equals($source->getId()) || !$target->isPublished()) {
            $this->audit->log('agent_message.denied', AuditOutcome::Denied, 'agent', null, ['target' => mb_substr($targetSlug, 0, 80), 'reason' => 'unknown or unpublished target'], $tenant, $actor);

            return ToolResult::denied('Zielagent nicht gefunden oder nicht freigegeben.');
        }

        // Same permission as a direct conversation with the target agent: publication and
        // communication rules alone do not grant access (P0.2).
        if (!$this->accessPolicy->canUse($context->user, $target)) {
            $this->audit->log('agent_message.denied', AuditOutcome::Denied, 'agent', null, ['target' => $target->getId()->toRfc4122(), 'reason' => 'target agent not visible to user'], $tenant, $actor);

            return ToolResult::denied(\sprintf('Sie dürfen den Agenten "%s" nicht verwenden.', $target->getName()));
        }

        $dataFlowProblem = $this->dataFlowProblem($context, $target, $category);
        if (null !== $dataFlowProblem) {
            $log = new AgentMessage($tenant, null, $source, $target, $context->user, $context->conversation, $category, $question, AgentMessageStatus::Denied);
            $log->close(AgentMessageStatus::Denied, $dataFlowProblem);
            $this->em->persist($log);
            $this->em->flush();
            $this->audit->log('agent_message.denied', AuditOutcome::Denied, 'agent_message', $log->getId()->toRfc4122(), ['target' => $target->getId()->toRfc4122(), 'category' => $category->value, 'reason' => 'provider data-flow policy'], $tenant, $actor);

            return ToolResult::denied($dataFlowProblem);
        }

        $rule = $this->selectRule($source->getId(), $target->getId(), $category, $context);
        if (null === $rule) {
            $log = new AgentMessage($tenant, null, $source, $target, $context->user, $context->conversation, $category, $question, AgentMessageStatus::Denied);
            $log->close(AgentMessageStatus::Denied, 'Keine wirksame Kommunikationsregel für diese Datenkategorie.');
            $this->em->persist($log);
            $this->em->flush();
            $this->audit->log('agent_message.denied', AuditOutcome::Denied, 'agent_message', $log->getId()->toRfc4122(), ['target' => $target->getId()->toRfc4122(), 'category' => $category->value], $tenant, $actor);

            return ToolResult::denied(\sprintf('Keine Kommunikationsregel erlaubt Anfragen an "%s" mit der Datenkategorie "%s".', $target->getName(), $category->label()));
        }

        $message = new AgentMessage($tenant, $rule, $source, $target, $context->user, $context->conversation, $category, $question, AgentMessageStatus::PendingApproval);
        $this->em->persist($message);

        if ($rule->isRequiresApproval()) {
            $approval = $this->approvals->create(
                $tenant,
                ApprovalType::AgentMessage,
                \sprintf('Anfrage %s → %s (%s)', $source->getName(), $target->getName(), $category->label()),
                ['agentMessageId' => $message->getId()->toRfc4122(), 'question' => $question, 'purpose' => $rule->getPurpose(), 'category' => $category->value, 'sourceAgent' => $source->getName(), 'targetAgent' => $target->getName()],
                $context->user,
                $source,
                $context->conversation,
                $target->getOrgUnit(),
            );
            $message->awaitApproval($approval);
            $this->em->flush();
            $this->audit->log('agent_message.pending', AuditOutcome::Success, 'agent_message', $message->getId()->toRfc4122(), ['rule' => $rule->getId()->toRfc4122(), 'approval' => $approval->getId()->toRfc4122()], $tenant, $actor);

            return new ToolResult(
                \sprintf('Die Anfrage an "%s" benötigt eine menschliche Freigabe und wurde eingereicht (Freigabe-ID %s). Die Antwort erscheint nach Freigabe in diesem Gespräch.', $target->getName(), $approval->getId()->toRfc4122()),
                ToolExecutionStatus::PendingApproval,
                'Freigabe angefordert: Anfrage an '.$target->getName(),
            );
        }

        try {
            $answer = $this->deliver($message, $rule);
        } catch (LlmException|BudgetExceededException $e) {
            $message->close(AgentMessageStatus::Failed, $e->getMessage());
            $this->em->flush();

            return ToolResult::failed($e->getMessage());
        }

        return new ToolResult(\sprintf("Antwort von Agent \"%s\":\n%s", $target->getName(), $answer), summary: 'Antwort von '.$target->getName());
    }

    /**
     * Called by ApprovalService after a human approved a pending request.
     */
    public function executeApproved(ApprovalRequest $approval, \App\Entity\User $decider): string
    {
        $message = $this->messageFor($approval);
        $rule = $message->getRule();
        if (null === $rule || !$rule->isEffective($this->clock->now()) || !$rule->allowsCategory($message->getCategory())) {
            $message->close(AgentMessageStatus::Denied, 'Die Kommunikationsregel ist nicht mehr wirksam.');

            throw new \DomainException('Die Kommunikationsregel ist nicht mehr wirksam.');
        }
        $answer = $this->deliver($message, $rule);

        $conversation = $message->getConversation();
        if (null !== $conversation) {
            $notice = new ChatMessage($conversation, MessageRole::Notice, \sprintf("Freigegebene Antwort von Agent \"%s\" (freigegeben durch %s):\n\n%s", $message->getTargetAgent()?->getName() ?? '?', $decider->getDisplayName(), $answer));
            $this->em->persist($notice);
        }

        return 'Anfrage zugestellt und beantwortet.';
    }

    public function rejectApproved(ApprovalRequest $approval): void
    {
        $message = $this->messageFor($approval);
        $message->close(AgentMessageStatus::Rejected, 'Freigabe abgelehnt.');
        $conversation = $message->getConversation();
        if (null !== $conversation) {
            $this->em->persist(new ChatMessage($conversation, MessageRole::Notice, \sprintf('Die Anfrage an Agent "%s" wurde nicht freigegeben.', $message->getTargetAgent()?->getName() ?? '?')));
        }
    }

    private function deliver(AgentMessage $message, CommunicationRule $rule): string
    {
        $user = $message->getRequestedBy() ?? throw new \DomainException('Der anfragende Benutzer existiert nicht mehr.');
        $target = $message->getTargetAgent() ?? throw new \DomainException('Der Zielagent existiert nicht mehr.');
        $question = $message->getRequestText() ?? throw new \DomainException('Anfrageinhalt nicht mehr vorhanden.');

        $this->budget->assertWithinBudget($user, $target);

        // Re-validate every permission at execution time (P0.2/P0.3): an approval must never
        // outlive a revoked agent visibility, provider release or data category clearance.
        if (!$this->accessPolicy->canUse($user, $target)) {
            throw new \DomainException('Der anfragende Benutzer darf den Zielagenten nicht mehr verwenden.');
        }
        $runtime = $this->resolver->forPublished($target);
        $this->providerPolicy->assertUsableFor($runtime->model, $user->getPrimaryOrgUnit());
        if (!$this->providerPolicy->allowsCategory($runtime->model->getProvider(), $message->getCategory())) {
            throw new \DomainException(\sprintf('Die Datenkategorie "%s" darf nicht mehr über den Provider "%s" verarbeitet werden.', $message->getCategory()->label(), $runtime->model->getProvider()->getName()));
        }

        $result = $this->runner->run($runtime, $user, [], $question, null, AgentRunner::MAX_DEPTH, false);
        $this->usage->record($target->getTenant(), $user, $target, $runtime->model, 'agent_call', $result->promptTokens, $result->completionTokens);

        $message->deliver($result->text, $rule->isLogContent());
        $this->em->flush();
        $this->audit->log('agent_message.delivered', AuditOutcome::Success, 'agent_message', $message->getId()->toRfc4122(), [
            'rule' => $rule->getId()->toRfc4122(), 'category' => $message->getCategory()->value, 'target' => $target->getId()->toRfc4122(),
        ], $target->getTenant(), null !== $message->getSourceAgent() ? AuditActor::agent($message->getSourceAgent(), $user) : null);

        return $result->text;
    }

    /**
     * Personal/confidential categories may only flow between agents whose providers are
     * both approved for personal data (requester receives the answer, target processes the question).
     */
    private function dataFlowProblem(ToolContext $context, Agent $target, DataCategory $category): ?string
    {
        try {
            $targetModel = $this->resolver->forPublished($target)->model;
        } catch (LlmException $e) {
            return $e->getMessage();
        }
        foreach ([$context->agent->model->getProvider(), $targetModel->getProvider()] as $provider) {
            if (!$this->providerPolicy->allowsCategory($provider, $category)) {
                return \sprintf('Die Datenkategorie "%s" darf nicht über den Provider "%s" verarbeitet werden (keine Freigabe für personenbezogene Daten).', $category->label(), $provider->getName());
            }
        }

        return null;
    }

    private function selectRule(Uuid $sourceId, Uuid $targetId, DataCategory $category, ToolContext $context): ?CommunicationRule
    {
        $now = $this->clock->now();
        $candidates = array_filter(
            $this->rules->findEffectiveForSource($context->agent->agent, $now),
            static fn (CommunicationRule $r): bool => $r->getTargetAgent()->getId()->equals($targetId) && $r->allowsCategory($category),
        );
        if ([] === $candidates) {
            return null;
        }
        // Prefer rules that do not need approval (most specific behaviour defined by admins).
        usort($candidates, static fn (CommunicationRule $a, CommunicationRule $b): int => (int) $a->isRequiresApproval() <=> (int) $b->isRequiresApproval());

        return $candidates[0];
    }

    private function messageFor(ApprovalRequest $approval): AgentMessage
    {
        $id = $approval->getPayloadString('agentMessageId');
        $message = Uuid::isValid($id) ? $this->messages->findOneForTenant($approval->getTenant(), $id) : null;

        return $message ?? throw new \DomainException('Zugehörige Agentenanfrage nicht gefunden.');
    }
}
