<?php

declare(strict_types=1);

namespace App\Controller;

use App\Audit\AuditLogger;
use App\Entity\Document;
use App\Entity\KnowledgeBase;
use App\Entity\OrgUnit;
use App\Entity\User;
use App\Enum\DataCategory;
use App\Enum\ModelKind;
use App\Enum\Permission;
use App\Form\DocumentUploadType;
use App\Form\KnowledgeBaseFormType;
use App\Form\KnowledgeEntryType;
use App\Form\RestrictionType;
use App\Knowledge\DocumentStorageInterface;
use App\Knowledge\KnowledgeService;
use App\Knowledge\UploadRejectedException;
use App\Repository\DocumentRepository;
use App\Repository\KnowledgeBaseRepository;
use App\Repository\LlmModelRepository;
use App\Repository\OrgUnitRepository;
use App\Security\KnowledgeAccessPolicy;
use App\Security\PermissionChecker;
use App\Security\Voter\AppVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/knowledge')]
final class KnowledgeController extends AbstractAppController
{
    public function __construct(
        private readonly KnowledgeBaseRepository $knowledgeBases,
        private readonly DocumentRepository $documents,
        private readonly KnowledgeService $knowledge,
        private readonly KnowledgeAccessPolicy $policy,
        private readonly PermissionChecker $permissions,
        private readonly OrgUnitRepository $units,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'app_knowledge_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->member();
        $visible = array_values(array_filter(
            $this->knowledgeBases->findAllForTenant($user->requireTenant(), ['name' => 'ASC']),
            fn (KnowledgeBase $kb): bool => $this->policy->canRead($user, $kb) || $this->policy->canManage($user, $kb),
        ));

        return $this->render('knowledge/index.html.twig', [
            'knowledgeBases' => $visible,
            'canCreate' => [] !== $this->manageableUnits($user) || $this->permissions->hasTenantWide($user, Permission::KnowledgeManage),
        ]);
    }

    #[Route('/new', name: 'app_knowledge_new', methods: ['GET', 'POST'])]
    public function new(Request $request, LlmModelRepository $models): Response
    {
        $user = $this->member();
        $scopeUnits = $this->manageableUnits($user);
        $tenantWide = $this->permissions->hasTenantWide($user, Permission::KnowledgeManage);
        if ([] === $scopeUnits && !$tenantWide) {
            throw $this->createAccessDeniedException();
        }
        $kb = new KnowledgeBase($user->requireTenant(), '', $tenantWide ? null : $scopeUnits[0]);
        $form = $this->createForm(KnowledgeBaseFormType::class, $kb, $this->kbFormOptions($user, $scopeUnits, $tenantWide, $models));
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->policy->canManage($user, $kb)) {
                throw $this->createAccessDeniedException();
            }
            $this->em->persist($kb);
            $this->em->flush();
            $this->audit->log('knowledge.base.create', resourceType: 'knowledge_base', resourceId: $kb->getId()->toRfc4122(), context: ['name' => $kb->getName()]);
            $this->addFlash('success', 'Die Wissensdatenbank wurde angelegt.');

            return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
        }

        return $this->render('knowledge/form.html.twig', ['form' => $form, 'kb' => null]);
    }

    #[Route('/{id}', name: 'app_knowledge_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        $user = $this->member();
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $canManage = $this->policy->canManage($user, $kb);
        if (!$canManage && !$this->policy->canRead($user, $kb)) {
            throw $this->createNotFoundException();
        }
        $documents = $this->documents->findForKnowledgeBase($kb);
        if (!$canManage) {
            $documents = array_values(array_filter($documents, fn (Document $d): bool => $this->policy->canReadDocument($user, $d)));
        }

        return $this->render('knowledge/show.html.twig', [
            'kb' => $kb,
            'documents' => $documents,
            'canManage' => $canManage,
            'canReview' => $this->policy->canReview($user, $kb),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_knowledge_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id, LlmModelRepository $models): Response
    {
        $user = $this->member();
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $kb);
        $scopeUnits = $this->manageableUnits($user);
        if (null !== $kb->getScopeUnit() && !\in_array($kb->getScopeUnit(), $scopeUnits, true)) {
            $scopeUnits[] = $kb->getScopeUnit();
        }
        $previousModel = $kb->getEmbeddingModel();
        $form = $this->createForm(KnowledgeBaseFormType::class, $kb, $this->kbFormOptions($user, $scopeUnits, $this->permissions->hasTenantWide($user, Permission::KnowledgeManage), $models));
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->policy->canManage($user, $kb)) {
                throw $this->createAccessDeniedException();
            }
            $this->em->flush();
            $this->audit->log('knowledge.base.update', resourceType: 'knowledge_base', resourceId: $kb->getId()->toRfc4122());
            if ($previousModel !== $kb->getEmbeddingModel()) {
                $count = $this->knowledge->reindexKnowledgeBase($kb);
                $this->addFlash('info', \sprintf('Das Embedding-Modell wurde geändert – %d Dokumente werden neu indiziert.', $count));
            }
            $this->addFlash('success', 'Gespeichert.');

            return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
        }
        if ($form->isSubmitted()) {
            $this->em->refresh($kb);
        }

        return $this->render('knowledge/form.html.twig', ['form' => $form, 'kb' => $kb]);
    }

    #[Route('/{id}/delete', name: 'app_knowledge_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $kb);
        $this->requireCsrf($request, 'kb_delete_'.$kb->getId());
        if ($request->request->get('confirm_name') !== $kb->getName()) {
            $this->addFlash('error', 'Zur Bestätigung muss der Name der Wissensdatenbank exakt eingegeben werden.');

            return $this->redirectToRoute('app_knowledge_edit', ['id' => $kb->getId()]);
        }
        $this->knowledge->deleteKnowledgeBase($this->member(), $kb);
        $this->addFlash('success', 'Die Wissensdatenbank und alle Dokumente wurden gelöscht.');

        return $this->redirectToRoute('app_knowledge_index');
    }

    #[Route('/{id}/upload', name: 'app_knowledge_upload', methods: ['GET', 'POST'])]
    public function upload(
        Request $request,
        string $id,
        #[Autowire(service: 'limiter.upload')] RateLimiterFactory $uploadLimiter,
    ): Response {
        $user = $this->member();
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $kb);
        $form = $this->createForm(DocumentUploadType::class, null, ['units' => $this->allUnits()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$uploadLimiter->create($user->getId()->toRfc4122())->consume()->isAccepted()) {
                $this->addFlash('error', 'Zu viele Uploads in kurzer Zeit. Bitte warten Sie einige Minuten.');
            } else {
                $file = $form->get('file')->getData();
                try {
                    if (!$file instanceof UploadedFile) {
                        throw new UploadRejectedException('Es wurde keine Datei übertragen.');
                    }
                    $document = $this->knowledge->upload($user, $kb, $file, $form->get('title')->getData(), $this->unitsFrom($form->get('restrictedUnits')->getData()));
                    $this->addFlash('success', \sprintf('"%s" wurde hochgeladen und wird im Hintergrund indiziert.', $document->getTitle()));

                    return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
                } catch (UploadRejectedException $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }
        }

        return $this->render('knowledge/upload.html.twig', ['form' => $form, 'kb' => $kb]);
    }

    #[Route('/{id}/entry', name: 'app_knowledge_entry_new', methods: ['GET', 'POST'])]
    public function newEntry(Request $request, string $id): Response
    {
        $user = $this->member();
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $kb);
        $form = $this->createForm(KnowledgeEntryType::class, null, ['units' => $this->allUnits()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->knowledge->createEntry($user, $kb, (string) $form->get('title')->getData(), (string) $form->get('content')->getData(), $this->unitsFrom($form->get('restrictedUnits')->getData()));
            $this->addFlash('success', 'Der Eintrag wurde gespeichert und wird indiziert.');

            return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
        }

        return $this->render('knowledge/entry.html.twig', ['form' => $form, 'kb' => $kb, 'document' => null]);
    }

    #[Route('/{id}/propose', name: 'app_knowledge_propose', methods: ['GET', 'POST'])]
    public function propose(Request $request, string $id): Response
    {
        $user = $this->member();
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_READ, $kb);
        $form = $this->createForm(KnowledgeEntryType::class, null, ['with_restrictions' => false]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $category = DataCategory::tryFrom((string) $request->request->get('category')) ?? DataCategory::General;
            $this->knowledge->propose($kb, (string) $form->get('title')->getData(), (string) $form->get('content')->getData(), $category, $user, null, 'Manueller Vorschlag');
            $this->addFlash('success', 'Vielen Dank! Ihr Vorschlag wird von einer berechtigten Person geprüft, bevor er in die Wissensdatenbank übernommen wird.');

            return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
        }

        return $this->render('knowledge/propose.html.twig', ['form' => $form, 'kb' => $kb, 'categories' => DataCategory::cases()]);
    }

    #[Route('/{id}/reindex', name: 'app_knowledge_reindex', methods: ['POST'])]
    public function reindexAll(Request $request, string $id): Response
    {
        $kb = $this->findOr404($this->knowledgeBases, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $kb);
        $this->requireCsrf($request, 'kb_reindex_'.$kb->getId());
        $count = $this->knowledge->reindexKnowledgeBase($kb);
        $this->audit->log('knowledge.base.reindex', resourceType: 'knowledge_base', resourceId: $kb->getId()->toRfc4122(), context: ['documents' => $count]);
        $this->addFlash('success', \sprintf('%d Dokumente wurden zur Neuindizierung eingeplant.', $count));

        return $this->redirectToRoute('app_knowledge_show', ['id' => $kb->getId()]);
    }

    #[Route('/document/{id}', name: 'app_document_show', methods: ['GET'])]
    public function showDocument(string $id): Response
    {
        $document = $this->readableDocument($id);
        $canManage = $this->policy->canManage($this->member(), $document->getKnowledgeBase());
        $restrictionForm = $canManage ? $this->createForm(RestrictionType::class, null, [
            'units' => $this->allUnits(),
            'action' => $this->generateUrl('app_document_restrict', ['id' => $document->getId()]),
        ]) : null;
        $restrictionForm?->get('restrictedUnits')->setData($document->getRestrictedUnits()->toArray());

        return $this->render('knowledge/document.html.twig', [
            'document' => $document,
            'canManage' => $canManage,
            'restrictionForm' => $restrictionForm,
        ]);
    }

    #[Route('/document/{id}/download', name: 'app_document_download', methods: ['GET'])]
    public function download(string $id, DocumentStorageInterface $storage): Response
    {
        $document = $this->readableDocument($id);
        if (null === $document->getStoragePath()) {
            throw $this->createNotFoundException();
        }
        // Works for every storage driver (local volume and S3 alike); always as an
        // attachment, never rendered inline (uploaded HTML must not execute in our origin).
        $response = new Response($storage->read($document->getStoragePath()));
        $response->headers->set('Content-Type', $document->getMimeType() ?? 'application/octet-stream');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $document->getOriginalFilename() ?? 'dokument', 'dokument'));
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->audit->log('knowledge.document.download', resourceType: 'document', resourceId: $document->getId()->toRfc4122());

        return $response;
    }

    #[Route('/document/{id}/edit', name: 'app_document_edit', methods: ['GET', 'POST'])]
    public function editDocument(Request $request, string $id): Response
    {
        $document = $this->managedDocument($id);
        if (Document::SOURCE_UPLOAD === $document->getSourceType()) {
            $this->addFlash('error', 'Hochgeladene Dateien können nicht bearbeitet werden. Laden Sie stattdessen eine neue Fassung hoch.');

            return $this->redirectToRoute('app_document_show', ['id' => $document->getId()]);
        }
        $form = $this->createForm(KnowledgeEntryType::class, ['title' => $document->getTitle(), 'content' => $document->getContent()], ['with_restrictions' => false]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->attempt(
                fn () => $this->knowledge->updateEntry($this->member(), $document, (string) $form->get('title')->getData(), (string) $form->get('content')->getData()),
                'Der Eintrag wurde aktualisiert und wird neu indiziert.',
            );

            return $this->redirectToRoute('app_document_show', ['id' => $document->getId()]);
        }

        return $this->render('knowledge/entry.html.twig', ['form' => $form, 'kb' => $document->getKnowledgeBase(), 'document' => $document]);
    }

    #[Route('/document/{id}/restrict', name: 'app_document_restrict', methods: ['POST'])]
    public function restrict(Request $request, string $id): Response
    {
        $document = $this->managedDocument($id);
        $form = $this->createForm(RestrictionType::class, null, ['units' => $this->allUnits()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->knowledge->updateRestrictions($this->member(), $document, $this->unitsFrom($form->get('restrictedUnits')->getData()));
            $this->addFlash('success', 'Die Zugriffsbeschränkung wurde aktualisiert und gilt ab sofort.');
        } else {
            $this->addFlash('error', 'Die Zugriffsbeschränkung konnte nicht gespeichert werden.');
        }

        return $this->redirectToRoute('app_document_show', ['id' => $document->getId()]);
    }

    #[Route('/document/{id}/{action}', name: 'app_document_action', requirements: ['action' => 'revoke|restore|reindex|delete'], methods: ['POST'])]
    public function documentAction(Request $request, string $id, string $action): Response
    {
        $document = $this->managedDocument($id);
        $this->requireCsrf($request, 'document_'.$action.'_'.$document->getId());
        $user = $this->member();
        $kbId = $document->getKnowledgeBase()->getId();
        $done = $this->attempt(fn () => match ($action) {
            'revoke' => $this->knowledge->revoke($user, $document),
            'restore' => $this->knowledge->restore($user, $document),
            'reindex' => $this->knowledge->reindex($user, $document),
            'delete' => $this->knowledge->delete($user, $document),
            default => throw $this->createNotFoundException(),
        }, match ($action) {
            'revoke' => 'Das Dokument wurde widerrufen und wird von Agenten nicht mehr verwendet.',
            'restore' => 'Das Dokument wurde wiederhergestellt.',
            'reindex' => 'Das Dokument wird neu indiziert.',
            'delete' => 'Das Dokument wurde endgültig gelöscht.',
            default => '',
        });

        return 'delete' === $action && $done
            ? $this->redirectToRoute('app_knowledge_show', ['id' => $kbId])
            : $this->redirectToRoute('app_document_show', ['id' => $document->getId()]);
    }

    private function readableDocument(string $id): Document
    {
        $document = $this->findOr404($this->documents, $id);
        if (!$this->isGranted(AppVoter::DOCUMENT_READ, $document)) {
            throw $this->createNotFoundException();
        }

        return $document;
    }

    private function managedDocument(string $id): Document
    {
        $document = $this->findOr404($this->documents, $id);
        $this->denyAccessUnlessGranted(AppVoter::KB_MANAGE, $document->getKnowledgeBase());

        return $document;
    }

    /**
     * @return list<OrgUnit>
     */
    private function manageableUnits(User $user): array
    {
        return array_values(array_filter($this->allUnits(), fn (OrgUnit $u): bool => $this->permissions->has($user, Permission::KnowledgeManage, $u)));
    }

    /**
     * @return list<OrgUnit>
     */
    private function allUnits(): array
    {
        return array_map(static fn (array $row): OrgUnit => $row['unit'], $this->units->findTree($this->tenant()));
    }

    /**
     * @return list<OrgUnit>
     */
    private function unitsFrom(mixed $data): array
    {
        $units = [];
        foreach (is_iterable($data) ? $data : [] as $unit) {
            if ($unit instanceof OrgUnit) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    /**
     * @param list<OrgUnit> $scopeUnits
     *
     * @return array<string, mixed>
     */
    private function kbFormOptions(User $user, array $scopeUnits, bool $tenantWide, LlmModelRepository $models): array
    {
        return [
            'scope_units' => $scopeUnits,
            'allow_tenant_scope' => $tenantWide,
            'all_units' => $this->allUnits(),
            'embedding_models' => array_values(array_filter($models->findAllForTenant($user->requireTenant()), static fn ($m): bool => ModelKind::Embedding === $m->getKind() && $m->isEnabled())),
        ];
    }
}
