<?php

declare(strict_types=1);

namespace App\Agent;

use App\Ai\LlmException;
use App\Ai\ProviderPolicy;
use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\Conversation;
use App\Entity\KnowledgeBase;
use App\Entity\LlmModel;
use App\Enum\ModelKind;
use App\Repository\KnowledgeBaseRepository;
use App\Repository\LlmModelRepository;
use Psr\Log\LoggerInterface;

class AgentRuntimeResolver
{
    public function __construct(
        private readonly LlmModelRepository $models,
        private readonly KnowledgeBaseRepository $knowledgeBases,
        private readonly ProviderPolicy $providerPolicy,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function forConversation(Conversation $conversation): RuntimeAgent
    {
        if ($conversation->isTest()) {
            $runtime = $this->forDraft($conversation->getAgent());
        } else {
            $version = $conversation->getAgentVersion() ?? throw new LlmException('Die Agentenversion dieses Gesprächs existiert nicht mehr.');
            $runtime = $this->forVersion($version);
        }
        // The conversation content is the user's data: the provider must also be approved for the user's unit.
        $this->providerPolicy->assertUsableFor($runtime->model, $conversation->getUser()->getPrimaryOrgUnit());

        return $runtime;
    }

    public function forPublished(Agent $agent): RuntimeAgent
    {
        if (!$agent->isPublished() || null === $agent->getActiveVersion()) {
            throw new LlmException(\sprintf('Der Agent "%s" ist nicht freigegeben.', $agent->getName()));
        }

        return $this->forVersion($agent->getActiveVersion());
    }

    public function forVersion(AgentVersion $version): RuntimeAgent
    {
        $agent = $version->getAgent();
        $s = $version->getSnapshot();
        $model = null !== $s['chatModelId'] ? $this->models->findOneForTenant($agent->getTenant(), $s['chatModelId']) : null;
        if (null === $model || ModelKind::Chat !== $model->getKind()) {
            throw new LlmException(\sprintf('Das Modell des Agenten "%s" ist nicht mehr verfügbar. Bitte Administrator kontaktieren.', $agent->getName()));
        }
        $kbs = [];
        foreach ($s['knowledgeBaseIds'] as $kbId) {
            $kb = $this->knowledgeBases->findOneForTenant($agent->getTenant(), $kbId);
            if (null !== $kb) {
                $kbs[] = $kb;
            }
        }

        $this->providerPolicy->assertUsableFor($model, $agent->getOrgUnit());
        $kbs = $this->permittedKnowledgeBases($model, $kbs);

        return new RuntimeAgent($agent, $version, $s['name'], $s['systemPrompt'], $model, $s['temperature'], $s['maxOutputTokens'], $kbs, $s['retrievalTopK'], $s['tools'], $s['maxToolIterations']);
    }

    /**
     * Content of sensitive knowledge bases must never reach a provider without clearance for
     * personal data. Checked on every request (provider flags may change after publication);
     * such knowledge bases are left out instead of failing the whole conversation.
     *
     * @param list<KnowledgeBase> $kbs
     *
     * @return list<KnowledgeBase>
     */
    private function permittedKnowledgeBases(LlmModel $model, array $kbs): array
    {
        $permitted = [];
        foreach ($kbs as $kb) {
            if ($this->providerPolicy->allowsCategory($model->getProvider(), $kb->getDataCategory())) {
                $permitted[] = $kb;
            } else {
                $this->logger->warning('Knowledge base {kb} skipped: provider {provider} is not cleared for category {category}.', [
                    'kb' => $kb->getId()->toRfc4122(),
                    'provider' => $model->getProvider()->getId()->toRfc4122(),
                    'category' => $kb->getDataCategory()->value,
                ]);
            }
        }

        return $permitted;
    }

    public function forDraft(Agent $agent): RuntimeAgent
    {
        $model = $agent->getChatModel() ?? throw new LlmException('Für den Agenten ist kein Chat-Modell ausgewählt.');
        $this->providerPolicy->assertUsableFor($model, $agent->getOrgUnit());
        $kbs = array_values(array_filter($agent->getKnowledgeBases()->toArray(), static fn (KnowledgeBase $kb): bool => $kb->getTenant()->getId()->equals($agent->getTenant()->getId())));
        $kbs = $this->permittedKnowledgeBases($model, $kbs);

        return new RuntimeAgent($agent, null, $agent->getName(), $agent->getSystemPrompt(), $model, $agent->getTemperature(), $agent->getMaxOutputTokens(), $kbs, $agent->getRetrievalTopK(), $agent->getTools(), $agent->getMaxToolIterations());
    }
}
