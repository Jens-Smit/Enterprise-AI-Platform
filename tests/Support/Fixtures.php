<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Agent\AgentLifecycle;
use App\Entity\Agent;
use App\Entity\CommunicationRule;
use App\Entity\Document;
use App\Entity\KnowledgeBase;
use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\OrgUnit;
use App\Entity\Role;
use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\DataCategory;
use App\Enum\ModelKind;
use App\Enum\OrgUnitType;
use App\Enum\ProviderType;
use App\Knowledge\DocumentIndexer;
use App\Knowledge\KnowledgeService;
use App\Service\ProviderService;
use App\Service\TenantProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Builds realistic tenant setups through the same services the application uses.
 * Every call creates a fresh tenant with unique identifiers; DAMA rolls back after each test.
 */
final class Fixtures
{
    public const PASSWORD = 'Test-Passwort-2026!';

    public readonly Tenant $tenant;
    public readonly User $admin;
    public readonly OrgUnit $root;
    /** @var array<string, Role> keyed by default role name */
    public readonly array $roles;

    public function __construct(private readonly ContainerInterface $container, ?string $slug = null)
    {
        $slug ??= 't'.bin2hex(random_bytes(5));
        $result = $this->service(TenantProvisioner::class)->provision('Firma '.$slug, $slug, 'admin@'.$slug.'.test', 'Admin '.$slug, self::PASSWORD);
        $this->tenant = $result['tenant'];
        $this->admin = $result['admin'];
        $this->root = $this->admin->getOrgUnits()->first() ?: throw new \LogicException('No root unit.');
        $roles = [];
        foreach ($this->em()->getRepository(Role::class)->findBy(['tenant' => $this->tenant]) as $role) {
            $roles[$role->getName()] = $role;
        }
        $this->roles = $roles;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    public function service(string $id): object
    {
        $service = $this->container->get($id);
        \assert($service instanceof $id);

        return $service;
    }

    public function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    public function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        $unit = new OrgUnit($this->tenant, $name, OrgUnitType::Department, $parent ?? $this->root);
        $this->em()->persist($unit);
        $this->em()->flush();

        return $unit;
    }

    /**
     * @param list<string> $roleNames default role names, e.g. "Mitarbeiter", "Abteilungsleitung"
     */
    public function user(string $name, OrgUnit $unit, array $roleNames = ['Mitarbeiter']): User
    {
        $user = new User($this->tenant, mb_strtolower($name).'@'.$this->tenant->getSlug().'.test', $name);
        $user->setPassword($this->service(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $user->addOrgUnit($unit);
        foreach ($roleNames as $roleName) {
            $user->addTenantRole($this->roles[$roleName] ?? throw new \InvalidArgumentException('Unknown role '.$roleName));
        }
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @return array{provider: LlmProvider, chat: LlmModel, embedding: LlmModel}
     */
    public function provider(bool $approved = true, bool $allowPersonalData = false, ?string $apiKey = null, ProviderType $type = ProviderType::OpenAiCompatible): array
    {
        $provider = new LlmProvider($this->tenant, 'Provider '.bin2hex(random_bytes(3)), $type);
        $provider->setBaseUrl('https://llm.example.test');
        $provider->setAllowPersonalData($allowPersonalData);
        $this->em()->persist($provider);
        $this->service(ProviderService::class)->save($provider, $apiKey, false, $approved, $this->admin);

        $chat = new LlmModel($provider, 'mock-chat', ModelKind::Chat, 'Mock Chat');
        $chat->setSupportsToolCalling(true);
        $chat->setInputPricePerMillion(1.0);
        $chat->setOutputPricePerMillion(2.0);
        $embedding = new LlmModel($provider, 'mock-embed', ModelKind::Embedding, 'Mock Embed');
        $this->em()->persist($chat);
        $this->em()->persist($embedding);
        $this->em()->flush();

        return ['provider' => $provider, 'chat' => $chat, 'embedding' => $embedding];
    }

    public function knowledgeBase(string $name, ?LlmModel $embedding, ?OrgUnit $scope = null): KnowledgeBase
    {
        $kb = new KnowledgeBase($this->tenant, $name, $scope);
        $kb->setEmbeddingModel($embedding);
        $this->em()->persist($kb);
        $this->em()->flush();

        return $kb;
    }

    /**
     * Creates a text entry and indexes it synchronously (the worker does this in production).
     *
     * @param list<OrgUnit> $restrictedTo
     */
    public function document(KnowledgeBase $kb, string $title, string $content, array $restrictedTo = []): Document
    {
        $document = $this->service(KnowledgeService::class)->createEntry($this->admin, $kb, $title, $content, $restrictedTo);
        $this->service(DocumentIndexer::class)->index($document);

        return $document;
    }

    /**
     * @param list<string>        $tools
     * @param list<KnowledgeBase> $knowledgeBases
     * @param list<OrgUnit>       $visibleUnits   empty = whole tenant
     */
    public function agent(string $name, LlmModel $chat, array $tools = [], array $knowledgeBases = [], array $visibleUnits = [], ?OrgUnit $unit = null): Agent
    {
        $agent = new Agent($this->tenant, $unit ?? $this->root, $name, strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name)), $this->admin);
        $agent->setChatModel($chat);
        $agent->setSystemPrompt('Du bist '.$name.'. Antworte sachlich.');
        $agent->setTools($tools);
        foreach ($knowledgeBases as $kb) {
            $agent->getKnowledgeBases()->add($kb);
        }
        foreach ($visibleUnits as $visible) {
            $agent->getVisibleUnits()->add($visible);
        }
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /**
     * Runs the full lifecycle draft → testing → review → active with a second approver (four-eyes).
     */
    public function publish(Agent $agent, ?User $approver = null): Agent
    {
        $lifecycle = $this->service(AgentLifecycle::class);
        $approver ??= $this->user('Freigabe'.bin2hex(random_bytes(2)), $this->root, ['Unternehmensadministrator']);
        $lifecycle->apply($agent, 'start_testing', $this->admin);
        $lifecycle->apply($agent, 'submit', $this->admin);
        $lifecycle->apply($agent, 'approve', $approver, 'Test-Freigabe');

        return $agent;
    }

    /**
     * Activates TOTP for a user (as if enrolment had been confirmed) and returns the secret.
     *
     * @return non-empty-string
     */
    public function enableMfa(User $user): string
    {
        $this->service(\App\Service\MfaService::class)->beginEnrolment($user);
        $user->setMfaEnabled(true);
        $this->em()->flush();
        $secret = $user->getPlainTotpSecret();
        if (null === $secret || '' === $secret) {
            throw new \LogicException('TOTP secret missing after enrolment.');
        }

        return $secret;
    }

    /**
     * @param non-empty-string $secret
     */
    public static function totpCode(string $secret): string
    {
        return \OTPHP\TOTP::createFromSecret($secret, new \Symfony\Component\Clock\NativeClock())->now();
    }

    /**
     * @param list<DataCategory> $categories
     */
    public function rule(?Agent $source, Agent $target, array $categories, bool $requiresApproval = false, ?OrgUnit $sourceUnit = null): CommunicationRule
    {
        $rule = new CommunicationRule($this->tenant, $target, 'Testzweck', $this->admin);
        $rule->setSourceAgent($source);
        $rule->setSourceUnit($sourceUnit);
        $rule->setAllowedCategories($categories);
        $rule->setRequiresApproval($requiresApproval);
        $this->em()->persist($rule);
        $this->em()->flush();

        return $rule;
    }
}
