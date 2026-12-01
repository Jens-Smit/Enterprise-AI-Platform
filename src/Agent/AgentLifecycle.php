<?php

declare(strict_types=1);

namespace App\Agent;

use App\Ai\PlatformFactory;
use App\Ai\ProviderPolicy;
use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\User;
use App\Enum\AgentStatus;
use App\Enum\ModelKind;
use App\Repository\AgentVersionRepository;
use App\Security\AgentAccessPolicy;
use App\Tool\ToolRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Agent lifecycle: Entwurf → Test → Review → Aktiv (→ Zurückgezogen).
 * Approval creates an immutable AgentVersion; production chats use only that snapshot.
 */
class AgentLifecycle
{
    public function __construct(
        #[Target('agent_lifecycle')]
        private readonly WorkflowInterface $workflow,
        private readonly AgentAccessPolicy $policy,
        private readonly AgentVersionRepository $versions,
        private readonly ToolRegistry $tools,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly ProviderPolicy $providerPolicy,
        private readonly PlatformFactory $platforms,
    ) {
    }

    /**
     * Must be called after the working configuration was changed in the builder.
     * Any change sends the agent back to draft so that only reviewed configurations are approved.
     */
    public function recordEdit(Agent $agent, User $editor): void
    {
        $this->assert($this->policy->canEdit($editor, $agent), 'Keine Berechtigung zum Bearbeiten.');
        foreach (['edit', 'revise'] as $transition) {
            if ($this->workflow->can($agent, $transition)) {
                $this->workflow->apply($agent, $transition);
            }
        }
        $agent->setSubmittedBy(null);
        $agent->touch($editor);
        $this->em->flush();
        $this->audit->log('agent.edit', resourceType: 'agent', resourceId: $agent->getId()->toRfc4122(), context: ['status' => $agent->getStatus()], tenant: $agent->getTenant(), actor: AuditActor::user($editor));
    }

    /**
     * @return list<string> problems that prevent testing/submission/approval
     */
    public function validate(Agent $agent): array
    {
        $problems = [];
        $model = $agent->getChatModel();
        if (null === $model) {
            $problems[] = 'Es ist kein Chat-Modell ausgewählt.';
        } elseif (ModelKind::Chat !== $model->getKind() || !$model->isUsable()) {
            $problems[] = 'Das gewählte Modell ist kein aktives Chat-Modell.';
        } elseif (!$model->getProvider()->isApproved()) {
            $problems[] = 'Der Provider des Modells ist nicht freigegeben (Provider-Freigabe fehlt).';
        } elseif (!$this->providerPolicy->coversUnit($model->getProvider(), $agent->getOrgUnit())) {
            $problems[] = 'Der Provider des Modells ist für die Organisationseinheit des Agenten nicht freigegeben.';
        } elseif ([] !== $agent->getTools() && !$this->platforms->supportsToolCalling($model)) {
            $problems[] = 'Das Modell unterstützt keine Werkzeug-Aufrufe, der Agent benötigt aber Werkzeuge. Bitte ein geeignetes Modell wählen oder die Fähigkeit administrativ bestätigen.';
        }
        if ('' === trim($agent->getSystemPrompt())) {
            $problems[] = 'Die Systemanweisung ist leer.';
        }
        foreach ($agent->getTools() as $tool) {
            if (!$this->tools->has($tool)) {
                $problems[] = \sprintf('Unbekanntes Werkzeug "%s".', $tool);
            }
        }
        foreach ($agent->getKnowledgeBases() as $kb) {
            if (!$kb->getTenant()->getId()->equals($agent->getTenant()->getId())) {
                $problems[] = 'Wissensdatenbank eines anderen Mandanten zugewiesen.';
            } elseif (null !== $model && !$model->getProvider()->mayProcess($kb->getDataCategory())) {
                $problems[] = \sprintf('Die Wissensdatenbank "%s" ist als "%s" eingestuft, der Provider "%s" ist aber nicht für personenbezogene oder vertrauliche Daten freigegeben.', $kb->getName(), $kb->getDataCategory()->label(), $model->getProvider()->getName());
            }
        }

        return $problems;
    }

    public function apply(Agent $agent, string $transition, User $user, ?string $note = null): ?AgentVersion
    {
        $allowed = match ($transition) {
            'start_testing', 'submit', 'retire', 'reactivate', 'revise' => $this->policy->canManage($user, $agent),
            'approve', 'reject' => $this->policy->canApprove($user, $agent),
            default => false,
        };
        $this->assert($allowed, 'approve' === $transition && $agent->getTenant()->isFourEyesApproval()
            ? 'Keine Berechtigung. Hinweis: Das Vier-Augen-Prinzip verbietet die Freigabe eigener Änderungen.'
            : 'Keine Berechtigung für diesen Schritt.');
        if (!$this->workflow->can($agent, $transition)) {
            throw new \DomainException(\sprintf('Der Schritt ist im Status "%s" nicht möglich.', $agent->getStatusEnum()->label()));
        }
        if (\in_array($transition, ['start_testing', 'submit', 'approve'], true) && [] !== ($problems = $this->validate($agent))) {
            throw new \DomainException(implode(' ', $problems));
        }

        $version = null;
        if ('submit' === $transition) {
            $agent->setSubmittedBy($user);
        }
        if ('approve' === $transition) {
            $version = new AgentVersion($agent, $this->versions->nextVersionNumber($agent), $agent->createSnapshot(), $agent->getSubmittedBy(), $user, $note);
            $this->em->persist($version);
            $agent->setActiveVersion($version);
        }
        if ('reactivate' === $transition) {
            // A retired agent never becomes usable again without a fresh approval.
            $agent->setActiveVersion(null);
        }
        $this->workflow->apply($agent, $transition);
        $this->em->flush();

        $this->audit->log('agent.'.$transition, resourceType: 'agent', resourceId: $agent->getId()->toRfc4122(), context: array_filter([
            'status' => $agent->getStatus(),
            'version' => $version?->getVersionNumber(),
            'note' => $note,
        ], static fn ($v): bool => null !== $v), tenant: $agent->getTenant(), actor: AuditActor::user($user));

        return $version;
    }

    /**
     * Loads an earlier approved configuration into the working draft (needs new approval).
     */
    public function restoreVersion(Agent $agent, AgentVersion $version, User $user): void
    {
        $this->assert($this->policy->canEdit($user, $agent) && $version->getAgent()->getId()->equals($agent->getId()), 'Keine Berechtigung.');
        $s = $version->getSnapshot();
        $agent->setName($s['name']);
        $agent->setDescription($s['description']);
        $agent->setSystemPrompt($s['systemPrompt']);
        $agent->setTemperature($s['temperature']);
        $agent->setMaxOutputTokens($s['maxOutputTokens']);
        $agent->setRetrievalTopK($s['retrievalTopK']);
        $agent->setTools(array_values(array_filter($s['tools'], fn (string $t): bool => $this->tools->has($t))));
        $agent->setMaxToolIterations($s['maxToolIterations']);
        $model = null !== $s['chatModelId'] ? $this->em->getRepository(\App\Entity\LlmModel::class)->findOneBy(['id' => $s['chatModelId'], 'tenant' => $agent->getTenant()]) : null;
        $agent->setChatModel($model);
        $agent->getKnowledgeBases()->clear();
        foreach ($s['knowledgeBaseIds'] as $kbId) {
            $kb = $this->em->getRepository(\App\Entity\KnowledgeBase::class)->findOneBy(['id' => $kbId, 'tenant' => $agent->getTenant()]);
            if (null !== $kb) {
                $agent->getKnowledgeBases()->add($kb);
            }
        }
        $this->audit->log('agent.restore_version', resourceType: 'agent', resourceId: $agent->getId()->toRfc4122(), context: ['version' => $version->getVersionNumber()], tenant: $agent->getTenant(), actor: AuditActor::user($user));
        $this->recordEdit($agent, $user);
    }

    /**
     * @return list<string>
     */
    public function availableTransitions(Agent $agent, User $user): array
    {
        $result = [];
        foreach ($this->workflow->getEnabledTransitions($agent) as $transition) {
            $name = $transition->getName();
            if ('edit' === $name) {
                continue;
            }
            $ok = match ($name) {
                'approve', 'reject' => $this->policy->canApprove($user, $agent),
                default => $this->policy->canManage($user, $agent),
            };
            if ($ok) {
                $result[] = $name;
            }
        }

        return $result;
    }

    public static function transitionLabel(string $transition): string
    {
        return match ($transition) {
            'start_testing' => 'In Testphase übernehmen',
            'submit' => 'Zum Review einreichen',
            'approve' => 'Freigeben und aktivieren',
            'reject' => 'Zurückweisen',
            'revise' => 'Neue Überarbeitung beginnen',
            'retire' => 'Zurückziehen',
            'reactivate' => 'Wieder als Entwurf öffnen',
            default => $transition,
        };
    }

    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \DomainException($message);
        }
    }

    public function isEditableStatus(Agent $agent): bool
    {
        return AgentStatus::Retired->value !== $agent->getStatus();
    }
}
