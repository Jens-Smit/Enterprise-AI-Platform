<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\CommunicationRule;
use App\Entity\OrgUnit;
use App\Enum\DataCategory;
use App\Enum\Permission;
use App\Form\CommunicationRuleType;
use App\Repository\AgentMessageRepository;
use App\Repository\AgentRepository;
use App\Repository\CommunicationRuleRepository;
use App\Repository\OrgUnitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rules for controlled agent-to-agent communication. Without a matching, effective rule
 * every request of the "ask_agent" tool is denied and logged.
 */
#[Route('/admin/communication')]
final class CommunicationController extends AbstractAppController
{
    public function __construct(
        private readonly CommunicationRuleRepository $rules,
        private readonly AgentRepository $agents,
        private readonly OrgUnitRepository $units,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'admin_communication_index', methods: ['GET'])]
    public function index(AgentMessageRepository $messages): Response
    {
        $this->denyUnlessPermission(Permission::CommunicationManage);
        $tenant = $this->tenant();

        return $this->render('admin/communication/index.html.twig', [
            'rules' => $this->rules->findBy(['tenant' => $tenant], ['createdAt' => 'DESC']),
            'messages' => $messages->findBy(['tenant' => $tenant], ['createdAt' => 'DESC'], 100),
        ]);
    }

    #[Route('/new', name: 'admin_communication_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessPermission(Permission::CommunicationManage);
        $agents = $this->agents->findAllForTenant($this->tenant(), ['name' => 'ASC']);
        if (\count($agents) < 2) {
            $this->addFlash('error', 'Für eine Kommunikationsregel werden mindestens zwei Agenten benötigt.');

            return $this->redirectToRoute('admin_communication_index');
        }
        $rule = new CommunicationRule($this->tenant(), $agents[0], '', $this->member());
        $rule->setAllowedCategories([DataCategory::General]);

        return $this->handleForm($request, $rule, true);
    }

    #[Route('/{id}/edit', name: 'admin_communication_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::CommunicationManage);

        return $this->handleForm($request, $this->findOr404($this->rules, $id), false);
    }

    #[Route('/{id}/delete', name: 'admin_communication_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::CommunicationManage);
        $rule = $this->findOr404($this->rules, $id);
        $this->requireCsrf($request, 'rule_delete_'.$rule->getId());
        $this->em->remove($rule);
        $this->em->flush();
        $this->audit->log('communication_rule.delete', resourceType: 'communication_rule', resourceId: $id);
        $this->addFlash('success', 'Die Regel wurde gelöscht.');

        return $this->redirectToRoute('admin_communication_index');
    }

    private function handleForm(Request $request, CommunicationRule $rule, bool $isNew): Response
    {
        $tenant = $this->tenant();
        $form = $this->createForm(CommunicationRuleType::class, $rule, [
            'agents' => $this->agents->findAllForTenant($tenant, ['name' => 'ASC']),
            'units' => array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($tenant)),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($isNew) {
                $this->em->persist($rule);
            }
            $this->em->flush();
            $this->audit->log($isNew ? 'communication_rule.create' : 'communication_rule.update', resourceType: 'communication_rule', resourceId: $rule->getId()->toRfc4122(), context: [
                'sourceAgent' => $rule->getSourceAgent()?->getSlug(),
                'sourceUnit' => $rule->getSourceUnit()?->getPath(),
                'targetAgent' => $rule->getTargetAgent()->getSlug(),
                'categories' => array_map(static fn (DataCategory $c): string => $c->value, $rule->getAllowedCategories()),
                'requiresApproval' => $rule->isRequiresApproval(),
                'logContent' => $rule->isLogContent(),
                'enabled' => $rule->isEnabled(),
            ]);
            $this->addFlash('success', 'Die Regel wurde gespeichert.');

            return $this->redirectToRoute('admin_communication_index');
        }
        if ($form->isSubmitted() && !$isNew) {
            $this->em->refresh($rule);
        }

        return $this->render('admin/communication/form.html.twig', ['form' => $form, 'rule' => $isNew ? null : $rule]);
    }
}
