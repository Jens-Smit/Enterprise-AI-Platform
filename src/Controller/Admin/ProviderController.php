<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Ai\LlmException;
use App\Ai\LlmGateway;
use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\OrgUnit;
use App\Enum\AuditOutcome;
use App\Enum\ModelKind;
use App\Enum\Permission;
use App\Enum\ProviderType;
use App\Form\ModelFormType;
use App\Form\ProviderFormType;
use App\Repository\LlmModelRepository;
use App\Repository\LlmProviderRepository;
use App\Repository\OrgUnitRepository;
use App\Service\ProviderService;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/providers')]
final class ProviderController extends AbstractAppController
{
    public function __construct(
        private readonly LlmProviderRepository $providers,
        private readonly LlmModelRepository $models,
        private readonly ProviderService $service,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'admin_provider_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);
        $providers = $this->providers->findAllForTenant($this->tenant(), ['name' => 'ASC']);
        $models = [];
        foreach ($providers as $provider) {
            $models[$provider->getId()->toRfc4122()] = $this->models->findByProvider($provider);
        }

        return $this->render('admin/provider/index.html.twig', ['providers' => $providers, 'models' => $models]);
    }

    #[Route('/new', name: 'admin_provider_new', methods: ['GET', 'POST'])]
    public function new(Request $request, OrgUnitRepository $units): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);

        return $this->handleProvider($request, new LlmProvider($this->tenant(), '', ProviderType::OpenAi), $units);
    }

    #[Route('/{id}/edit', name: 'admin_provider_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id, OrgUnitRepository $units): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);

        return $this->handleProvider($request, $this->findOr404($this->providers, $id), $units);
    }

    #[Route('/{id}/delete', name: 'admin_provider_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);
        $provider = $this->findOr404($this->providers, $id);
        $this->requireCsrf($request, 'provider_delete_'.$provider->getId());
        $name = $provider->getName();
        try {
            $this->em->remove($provider);
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            $this->addFlash('error', 'Der Provider wird noch verwendet und kann nicht gelöscht werden. Deaktivieren Sie ihn stattdessen.');

            return $this->redirectToRoute('admin_provider_index');
        }
        $this->audit->log('provider.delete', resourceType: 'provider', resourceId: $id, context: ['name' => $name]);
        $this->addFlash('success', 'Der Provider und seine Modelle wurden gelöscht.');

        return $this->redirectToRoute('admin_provider_index');
    }

    #[Route('/{id}/models/new', name: 'admin_model_new', methods: ['GET', 'POST'])]
    public function newModel(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);
        $provider = $this->findOr404($this->providers, $id);

        return $this->handleModel($request, new LlmModel($provider, '', ModelKind::Chat), true);
    }

    #[Route('/models/{id}/edit', name: 'admin_model_edit', methods: ['GET', 'POST'])]
    public function editModel(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);

        return $this->handleModel($request, $this->findOr404($this->models, $id), false);
    }

    #[Route('/models/{id}/test', name: 'admin_model_test', methods: ['POST'])]
    public function testModel(Request $request, string $id, LlmGateway $gateway): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);
        $model = $this->findOr404($this->models, $id);
        $this->requireCsrf($request, 'model_test_'.$model->getId());
        try {
            $this->addFlash('success', $gateway->testConnection($model));
            $outcome = AuditOutcome::Success;
        } catch (LlmException $e) {
            $detail = $e->getTechnicalDetail();
            $this->addFlash('error', 'Verbindungstest fehlgeschlagen: '.(null !== $detail ? $detail : $e->getMessage()));
            $outcome = AuditOutcome::Failure;
        }
        $this->audit->log('provider.model.test', $outcome, 'llm_model', $model->getId()->toRfc4122());

        return $this->redirectToRoute('admin_provider_index');
    }

    #[Route('/models/{id}/delete', name: 'admin_model_delete', methods: ['POST'])]
    public function deleteModel(Request $request, string $id): Response
    {
        $this->denyUnlessPermission(Permission::ProviderManage);
        $model = $this->findOr404($this->models, $id);
        $this->requireCsrf($request, 'model_delete_'.$model->getId());
        $label = $model->getLabel();
        try {
            $this->em->remove($model);
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            $this->addFlash('error', 'Das Modell wird noch verwendet. Deaktivieren Sie es stattdessen.');

            return $this->redirectToRoute('admin_provider_index');
        }
        $this->audit->log('provider.model.delete', resourceType: 'llm_model', resourceId: $id, context: ['label' => $label]);
        $this->addFlash('success', 'Das Modell wurde gelöscht. Agenten und Wissensdatenbanken, die es nutzten, müssen neu konfiguriert werden.');

        return $this->redirectToRoute('admin_provider_index');
    }

    private function handleProvider(Request $request, LlmProvider $provider, OrgUnitRepository $units): Response
    {
        $isNew = !$this->em->contains($provider);
        $form = $this->createForm(ProviderFormType::class, $provider, [
            'units' => array_map(static fn (array $row): OrgUnit => $row['unit'], $units->findTree($this->tenant())),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $apiKey = $form->get('apiKey')->getData();
            $removeKey = (bool) $form->get('removeApiKey')->getData();
            if ($provider->getType()->requiresBaseUrl() && null === $provider->getBaseUrl()) {
                $form->get('baseUrl')->addError(new FormError('Für diesen Provider-Typ ist eine Basis-URL erforderlich.'));
            }
            $willHaveKey = !$removeKey && (\is_string($apiKey) && '' !== trim($apiKey) || $provider->hasApiKey());
            if ($provider->getType()->requiresApiKey() && !$willHaveKey) {
                $form->get('apiKey')->addError(new FormError('Für diesen Provider-Typ ist ein API-Schlüssel erforderlich.'));
            }
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $apiKey = $form->get('apiKey')->getData();
            $this->service->save($provider, \is_string($apiKey) ? $apiKey : null, (bool) $form->get('removeApiKey')->getData(), (bool) $form->get('approved')->getData(), $this->member());
            $this->addFlash('success', $isNew ? 'Provider angelegt. Fügen Sie nun Modelle hinzu und testen Sie die Verbindung.' : 'Gespeichert.');

            return $this->redirectToRoute('admin_provider_index');
        }
        if ($form->isSubmitted() && !$isNew) {
            $this->em->refresh($provider);
        }

        return $this->render('admin/provider/form.html.twig', ['form' => $form, 'provider' => $isNew ? null : $provider]);
    }

    private function handleModel(Request $request, LlmModel $model, bool $isNew): Response
    {
        $form = $this->createForm(ModelFormType::class, $model);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($isNew) {
                $this->em->persist($model);
            }
            $this->em->flush();
            $this->audit->log($isNew ? 'provider.model.create' : 'provider.model.update', resourceType: 'llm_model', resourceId: $model->getId()->toRfc4122(), context: [
                'provider' => $model->getProvider()->getId()->toRfc4122(), 'model' => $model->getModelName(), 'kind' => $model->getKind()->value, 'enabled' => $model->isEnabled(),
            ]);
            $this->addFlash('success', 'Gespeichert.');

            return $this->redirectToRoute('admin_provider_index');
        }
        if ($form->isSubmitted() && !$isNew) {
            $this->em->refresh($model);
        }

        return $this->render('admin/provider/model_form.html.twig', ['form' => $form, 'model' => $isNew ? null : $model, 'provider' => $model->getProvider()]);
    }
}
