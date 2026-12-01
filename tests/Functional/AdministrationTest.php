<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Chat\ChatService;
use App\Entity\Document;
use App\Entity\KnowledgeProposal;
use App\Entity\OrgUnit;
use App\Entity\Role;
use App\Entity\User;
use App\Enum\Permission;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * Administration through the real forms, and human-in-the-loop knowledge proposals.
 */
final class AdministrationTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
    }

    public function testCreateUnitAndInviteUser(): void
    {
        $this->press('/admin/units/new', 'Speichern', ['org_unit_form[name]' => 'Einkauf', 'org_unit_form[parent]' => $this->fx->root->getId()->toRfc4122()]);
        self::assertResponseRedirects();
        $unit = $this->em()->getRepository(OrgUnit::class)->findOneBy(['tenant' => $this->fx->tenant->getId(), 'name' => 'Einkauf']);
        self::assertNotNull($unit);

        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->selectButton('Einladen')->form();
        $values = $form->getPhpValues();
        $values['user_form']['email'] = 'neu@'.$this->fx->tenant->getSlug().'.test';
        $values['user_form']['displayName'] = 'Neue Person';
        $values['user_form']['orgUnits'] = [$unit->getId()->toRfc4122()];
        $values['user_form']['roles'] = [$this->fx->roles['Mitarbeiter']->getId()->toRfc4122()];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();
        self::assertEmailCount(1);

        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'neu@'.$this->fx->tenant->getSlug().'.test']);
        self::assertNotNull($user);
        self::assertSame($this->fx->tenant->getId()->toRfc4122(), $user->getTenant()?->getId()->toRfc4122());
        self::assertNull($user->getLastLoginAt());
    }

    public function testCannotInviteUserIntoOtherTenantsUnit(): void
    {
        $other = new \App\Tests\Support\Fixtures(static::getContainer());
        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->selectButton('Einladen')->form();
        $values = $form->getPhpValues();
        $values['user_form']['email'] = 'x@'.$this->fx->tenant->getSlug().'.test';
        $values['user_form']['displayName'] = 'X';
        $values['user_form']['orgUnits'] = [$other->root->getId()->toRfc4122()];
        $values['user_form']['roles'] = [$other->roles['Mitarbeiter']->getId()->toRfc4122()];
        $this->client->request('POST', $form->getUri(), $values);

        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'x@'.$this->fx->tenant->getSlug().'.test']));
    }

    public function testAgentKnowledgeProposalNeedsHumanReview(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('FAQ', $models['embedding']);
        $agent = $this->fx->publish($this->fx->agent('Lerner', $models['chat'], ['propose_knowledge'], [$kb]));
        $employee = $this->fx->user('Eva', $this->fx->root);
        $chat = $this->fx->service(ChatService::class);
        $chat->send($chat->start($employee, $agent, false), $employee, 'Merk dir das [tool:propose_knowledge {"knowledge_base":"FAQ","title":"Parkplätze","content":"Besucherparkplätze befinden sich hinter Halle 3.","category":"general"}]');

        $proposal = $this->em()->getRepository(KnowledgeProposal::class)->findOneBy(['knowledgeBase' => $kb]);
        self::assertNotNull($proposal);
        self::assertSame(0, $this->em()->getRepository(Document::class)->count(['knowledgeBase' => $kb]), 'nothing enters the knowledge base without review');

        $this->press('/proposals/'.$proposal->getId(), 'Übernehmen', ['content' => 'Besucherparkplätze befinden sich hinter Halle 3 (geprüft).']);
        self::assertResponseRedirects();
        $documents = $this->em()->getRepository(Document::class)->findBy(['knowledgeBase' => $kb->getId()]);
        self::assertCount(1, $documents);
        self::assertStringContainsString('(geprüft)', (string) $documents[0]->getContent());
    }

    public function testSettingsAndAuditPagesWork(): void
    {
        foreach (['/admin/settings', '/admin/usage', '/admin/audit?action=agent', '/admin/communication', '/admin/roles', '/admin/units', '/account', '/account/mfa'] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(200);
        }
    }

    public function testTenantAlwaysKeepsAUsableAdministrator(): void
    {
        // Attack path: a custom all-permissions role is used to strip the system administrator
        // role from the last administrator, after which the custom role could be weakened.
        $fullAccess = new Role($this->fx->tenant, 'Vollzugriff');
        $fullAccess->setPermissions(Permission::cases());
        $this->em()->persist($fullAccess);
        $this->em()->flush();
        $deputy = $this->fx->user('Vertretung', $this->fx->root, []);
        $deputy->addTenantRole($fullAccess);
        $deputy->recordLogin();
        $this->em()->flush();
        $this->fx->enableMfa($deputy);
        $adminId = $this->fx->admin->getId()->toRfc4122();
        $this->loginAs($deputy);

        $crawler = $this->client->request('GET', '/admin/users/'.$adminId.'/edit');
        $form = $crawler->selectButton('Speichern')->form();
        $this->untickAllRoles($form);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/users/'.$adminId.'/edit');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'letzte aktive Person');
        $admin = $this->em()->find(User::class, $this->fx->admin->getId());
        self::assertNotNull($admin);
        self::assertTrue($admin->isTenantAdministrator(), 'role removal must be rejected');

        $this->press('/admin/users/'.$adminId.'/edit', 'Endgültig löschen');
        self::assertNotNull($this->em()->find(User::class, $this->fx->admin->getId()), 'deletion must be rejected');

        // Once another administrator who has signed in exists, the change is allowed.
        $deputy = $this->em()->find(User::class, $deputy->getId());
        self::assertNotNull($deputy);
        $deputy->addTenantRole($this->em()->find(Role::class, $this->fx->roles['Unternehmensadministrator']->getId()) ?? throw new \LogicException());
        $this->em()->flush();
        $crawler = $this->client->request('GET', '/admin/users/'.$adminId.'/edit');
        $form = $crawler->selectButton('Speichern')->form();
        $this->untickAllRoles($form);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/users');
        $admin = $this->em()->find(User::class, $this->fx->admin->getId());
        self::assertNotNull($admin);
        self::assertFalse($admin->isTenantAdministrator());
    }

    private function untickAllRoles(Form $form): void
    {
        foreach ($form->all() as $field) {
            if ($field instanceof ChoiceFormField && 'checkbox' === $field->getType() && str_starts_with($field->getName(), 'user_form[roles]')) {
                $field->untick();
            }
        }
    }
}
