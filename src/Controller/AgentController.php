<?php

declare(strict_types=1);

namespace App\Controller;

use App\Agent\AgentLifecycle;
use App\Audit\AuditLogger;
use App\Chat\ChatService;
use App\Entity\Agent;
use App\Entity\OrgUnit;
use App\Entity\User;
use App\Enum\ModelKind;
use App\Enum\Permission;
use App\Form\AgentFormType;
use App\Repository\AgentRepository;
use App\Repository\AgentVersionRepository;
use App\Repository\CommunicationRuleRepository;
use App\Repository\ConversationRepository;
use App\Repository\KnowledgeBaseRepository;
use App\Repository\LlmModelRepository;
use App\Repository\OrgUnitRepository;
use App\Security\KnowledgeAccessPolicy;
use App\Security\PermissionChecker;
use App\Security\Voter\AppVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Agent builder and lifecycle (Entwurf → Test → Review → Aktiv / Zurückgezogen).
 */
#[Route('/agents')]
final class AgentController extends AbstractAppController
{
    public function __construct(
        private readonly AgentRepository $agents,
        private readonly AgentLifecycle $lifecycle,
        private readonly EntityManagerInterface $em,
        private readonly PermissionChecker $permissions,
        private readonly OrgUnitRepository $units,
        private readonly LlmModelRepository $models,
        private readonly KnowledgeBaseRepository $knowledgeBases,
        private readonly KnowledgeAccessPolicy $knowledgePolicy,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'app_agent_index', methods: ['GET'])]
    public function index(): Response
    {
        $tenant = $this->tenant();
        $visible = array_values(array_filter(
            $this->agents->findAllForTenant($tenant, ['name' => 'ASC']),
            fn (Agent $a): bool => $this->isGranted(AppVoter::AGENT_TEST, $a),
        ));
        if ([] === $visible && !$this->isPermitted(Permission::AgentManage) && !$this->isPermitted(Permission::AgentApprove)) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('agent/index.html.twig', [
            'agents' => $visible,
            'canCreate' => [] !== $this->manageableUnits($this->member()),
        ]);
    }

    #[Route('/new', name: 'app_agent_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $user = $this->member();
        $units = $this->manageableUnits($user);
        if ([] === $units) {
            throw $this->createAccessDeniedException();
        }
        $agent = new Agent($user->requireTenant(), $units[0], '', '', $user);
        $form = $this->createForm(AgentFormType::class, $agent, $this->formOptions($user, $units, true));
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->assertKnowledgeSelection($user, $agent);
            $agent->touch($user);
            $this->em->persist($agent);
            $this->em->flush();
            $this->audit->log('agent.create', resourceType: 'agent', resourceId: $agent->getId()->toRfc4122(), context: ['name' => $agent->getName()]);
            $this->addFlash('success', 'Der Agent wurde als Entwurf angelegt.');

            return $this->redirectToRoute('app_agent_show', ['id' => $agent->getId()]);
        }

        return $this->render('agent/form.html.twig', ['form' => $form, 'agent' => null]);
    }

    #[Route('/{id}', name: 'app_agent_show', methods: ['GET'])]
    public function show(string $id, AgentVersionRepository $versions, CommunicationRuleRepository $rules, ConversationRepository $conversations): Response
    {
        $agent = $this->findOr404($this->agents, $id);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_TEST, $agent);
        $user = $this->member();

        $testConversations = array_values(array_filter(
            $conversations->findForUser($user, 200),
            static fn ($c): bool => $c->isTest() && $c->getAgent()->getId()->equals($agent->getId()),
        ));

        return $this->render('agent/show.html.twig', [
            'agent' => $agent,
            'problems' => $this->lifecycle->validate($agent),
            'transitions' => array_map(static fn (string $t): array => ['name' => $t, 'label' => AgentLifecycle::transitionLabel($t)], $this->lifecycle->availableTransitions($agent, $user)),
            'versions' => $versions->findForAgent($agent),
            'rulesAsTarget' => $rules->findForTarget($agent),
            'testConversations' => $testConversations,
            'canEdit' => $this->isGranted(AppVoter::AGENT_EDIT, $agent),
            'fourEyesBlocked' => $this->permissions->has($user, Permission::AgentApprove, $agent->getOrgUnit()) && !$this->isGranted(AppVoter::AGENT_APPROVE, $agent),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_agent_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $agent = $this->findOr404($this->agents, $id);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_EDIT, $agent);
        $user = $this->member();
        $units = $this->manageableUnits($user);
        // Keep the current unit selectable even if it is outside the editor's units (read-only move protection).
        if (!\in_array($agent->getOrgUnit(), $units, true)) {
            $units[] = $agent->getOrgUnit();
        }
        $originalUnit = $agent->getOrgUnit();
        $form = $this->createForm(AgentFormType::class, $agent, $this->formOptions($user, $units, false, $agent));
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($agent->getOrgUnit() !== $originalUnit && !$this->permissions->has($user, Permission::AgentManage, $agent->getOrgUnit())) {
                throw $this->createAccessDeniedException();
            }
            $this->assertKnowledgeSelection($user, $agent);
            $wasActive = $agent->isPublished();
            $this->lifecycle->recordEdit($agent, $user);
            $this->addFlash('success', $wasActive
                ? 'Änderungen gespeichert. Nutzer arbeiten weiter mit der freigegebenen Version, bis die neue Fassung freigegeben ist.'
                : 'Änderungen gespeichert.');

            return $this->redirectToRoute('app_agent_show', ['id' => $agent->getId()]);
        }
        if ($form->isSubmitted()) {
            // Do not leak half-applied changes into the unit of work.
            $this->em->refresh($agent);
        }

        return $this->render('agent/form.html.twig', ['form' => $form, 'agent' => $agent]);
    }

    #[Route('/{id}/transition', name: 'app_agent_transition', methods: ['POST'])]
    public function transition(Request $request, string $id): Response
    {
        $agent = $this->findOr404($this->agents, $id);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_TEST, $agent);
        $this->requireCsrf($request, 'agent_transition_'.$agent->getId());
        $transition = (string) $request->request->get('transition');
        $note = $this->optionalString($request, 'note', 1000);
        $this->attempt(
            fn () => $this->lifecycle->apply($agent, $transition, $this->member(), $note),
            static fn (): string => \sprintf('Schritt "%s" ausgeführt. Neuer Status: %s.', AgentLifecycle::transitionLabel($transition), $agent->getStatusEnum()->label()),
        );

        return $this->redirectToRoute('app_agent_show', ['id' => $agent->getId()]);
    }

    #[Route('/{id}/versions/{versionId}/restore', name: 'app_agent_restore_version', methods: ['POST'])]
    public function restoreVersion(Request $request, string $id, string $versionId, AgentVersionRepository $versions): Response
    {
        $agent = $this->findOr404($this->agents, $id);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_EDIT, $agent);
        $this->requireCsrf($request, 'agent_restore_'.$agent->getId());
        $version = $this->findOr404($versions, $versionId);
        $this->attempt(
            fn () => $this->lifecycle->restoreVersion($agent, $version, $this->member()),
            \sprintf('Version %d wurde in den Entwurf übernommen. Sie muss erneut getestet und freigegeben werden.', $version->getVersionNumber()),
        );

        return $this->redirectToRoute('app_agent_show', ['id' => $agent->getId()]);
    }

    #[Route('/{id}/test', name: 'app_agent_test', methods: ['POST'])]
    public function test(Request $request, string $id, ChatService $chat): Response
    {
        $agent = $this->findOr404($this->agents, $id);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_TEST, $agent);
        $this->requireCsrf($request, 'agent_test_'.$agent->getId());
        $problems = $this->lifecycle->validate($agent);
        if ([] !== $problems) {
            $this->addFlash('error', 'Test nicht möglich: '.implode(' ', $problems));

            return $this->redirectToRoute('app_agent_show', ['id' => $agent->getId()]);
        }
        $conversation = $chat->start($this->member(), $agent, true);

        return $this->redirectToRoute('app_chat_show', ['id' => $conversation->getId()]);
    }

    /**
     * @return list<OrgUnit>
     */
    private function manageableUnits(User $user): array
    {
        return array_values(array_filter(
            array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($user->requireTenant())),
            fn (OrgUnit $unit): bool => $this->permissions->has($user, Permission::AgentManage, $unit),
        ));
    }

    /**
     * @param list<OrgUnit> $units
     *
     * @return array<string, mixed>
     */
    private function formOptions(User $user, array $units, bool $isNew, ?Agent $agent = null): array
    {
        $tenant = $user->requireTenant();
        $knowledgeBases = $this->selectableKnowledgeBases($user);
        // Already attached knowledge bases stay selectable so saving never silently detaches them.
        foreach ($agent?->getKnowledgeBases() ?? [] as $attached) {
            if (!\in_array($attached, $knowledgeBases, true)) {
                $knowledgeBases[] = $attached;
            }
        }

        return [
            'is_new' => $isNew,
            'units' => $units,
            'all_units' => array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($tenant)),
            'models' => array_values(array_filter($this->models->findAllForTenant($tenant), static fn ($m): bool => ModelKind::Chat === $m->getKind() && $m->isEnabled())),
            'knowledge_bases' => $knowledgeBases,
        ];
    }

    /**
     * @return list<\App\Entity\KnowledgeBase>
     */
    private function selectableKnowledgeBases(User $user): array
    {
        return array_values(array_filter(
            $this->knowledgeBases->findAllForTenant($user->requireTenant(), ['name' => 'ASC']),
            fn ($kb): bool => $this->knowledgePolicy->canRead($user, $kb) || $this->knowledgePolicy->canManage($user, $kb),
        ));
    }

    private function assertKnowledgeSelection(User $user, Agent $agent): void
    {
        foreach ($agent->getKnowledgeBases() as $kb) {
            if (!$kb->getTenant()->getId()->equals($user->requireTenant()->getId())) {
                throw $this->createAccessDeniedException();
            }
        }
    }
}
