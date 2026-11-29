<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\OrgUnit;
use App\Enum\OrgUnitType;
use App\Enum\Permission;
use App\Form\OrgUnitFormType;
use App\Repository\OrgUnitRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/units')]
final class OrgUnitController extends AbstractAppController
{
    public function __construct(
        private readonly OrgUnitRepository $units,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'admin_unit_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessPermission(Permission::OrgManage);

        return $this->render('admin/unit/index.html.twig', ['tree' => $this->units->findTree($this->tenant())]);
    }

    #[Route('/new', name: 'admin_unit_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessPermission(Permission::OrgManage);
        $unit = new OrgUnit($this->tenant(), '', OrgUnitType::Department);
        $parentId = $request->query->get('parent');
        if (\is_string($parentId) && null !== ($parent = $this->units->findOneForTenant($this->tenant(), $parentId))) {
            $unit->setParent($parent);
        }

        return $this->handleForm($request, $unit, true);
    }

    #[Route('/{id}/edit', name: 'admin_unit_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::OrgManage);

        return $this->handleForm($request, $this->findOr404($this->units, $id), false);
    }

    #[Route('/{id}/delete', name: 'admin_unit_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::OrgManage);
        $unit = $this->findOr404($this->units, $id);
        $this->requireCsrf($request, 'unit_delete_'.$unit->getId());
        if ($this->units->hasChildren($unit)) {
            $this->addFlash('error', 'Die Einheit hat Untereinheiten und kann nicht gelöscht werden.');

            return $this->redirectToRoute('admin_unit_index');
        }
        $name = $unit->getPath();
        try {
            $this->em->remove($unit);
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            $this->addFlash('error', 'Die Einheit ist noch Agenten oder anderen Objekten zugeordnet und kann nicht gelöscht werden.');

            return $this->redirectToRoute('admin_unit_index');
        }
        $this->audit->log('org_unit.delete', resourceType: 'org_unit', resourceId: $id, context: ['name' => $name]);
        $this->addFlash('success', 'Die Einheit wurde gelöscht.');

        return $this->redirectToRoute('admin_unit_index');
    }

    private function handleForm(Request $request, OrgUnit $unit, bool $isNew): Response
    {
        // A unit can never be moved below itself or one of its descendants.
        $excluded = $isNew ? [] : $this->units->findSubtreeIds($unit);
        $parents = array_values(array_filter(
            array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($this->tenant())),
            static fn (OrgUnit $u): bool => !\in_array($u->getId()->toRfc4122(), $excluded, true),
        ));
        $form = $this->createForm(OrgUnitFormType::class, $unit, ['parents' => $parents]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                if ($isNew) {
                    $this->em->persist($unit);
                }
                $this->em->flush();
            } catch (\DomainException|\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('admin_unit_index');
            }
            $this->audit->log($isNew ? 'org_unit.create' : 'org_unit.update', resourceType: 'org_unit', resourceId: $unit->getId()->toRfc4122(), context: ['path' => $unit->getPath()]);
            $this->addFlash('success', 'Gespeichert.');

            return $this->redirectToRoute('admin_unit_index');
        }

        return $this->render('admin/unit/form.html.twig', ['form' => $form, 'unit' => $isNew ? null : $unit]);
    }
}
