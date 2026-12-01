<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Chat\ChatService;
use App\Tests\Support\Fixtures;

/**
 * IDOR / cross-tenant access: resources of another tenant must be indistinguishable from
 * non-existent ones (404), and lists must never contain foreign data.
 */
final class TenantIsolationTest extends FunctionalTestCase
{
    public function testForeignResourcesReturn404(): void
    {
        $other = new Fixtures(static::getContainer());
        $models = $other->provider();
        $kb = $other->knowledgeBase('Fremdes Wissen', $models['embedding']);
        $document = $other->document($kb, 'Geheim', 'Interna der anderen Firma');
        $agent = $other->publish($other->agent('Fremder Agent', $models['chat']));
        $conversation = $this->fx->service(ChatService::class)->start($other->admin, $agent, false);

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);

        foreach ([
            '/agents/'.$agent->getId(),
            '/agents/'.$agent->getId().'/edit',
            '/knowledge/'.$kb->getId(),
            '/knowledge/document/'.$document->getId(),
            '/knowledge/document/'.$document->getId().'/download',
            '/chat/'.$conversation->getId(),
            '/admin/providers/'.$models['provider']->getId().'/edit',
            '/admin/users/'.$other->admin->getId().'/edit',
            '/admin/units/'.$other->root->getId().'/edit',
            '/admin/conversations/'.$conversation->getId().'/inspect',
            '/agents/not-a-uuid',
        ] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(404);
        }
    }

    public function testListsContainOnlyOwnTenantData(): void
    {
        $other = new Fixtures(static::getContainer());
        $models = $other->provider();
        $other->publish($other->agent('Agent Der Konkurrenz', $models['chat']));
        $other->knowledgeBase('Wissen Der Konkurrenz', null);

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        foreach (['/agents', '/chat', '/knowledge', '/admin/users', '/admin/providers', '/admin/audit'] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(200);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString('Der Konkurrenz', $html, $url);
            self::assertStringNotContainsString($other->admin->getEmail(), $html, $url);
        }
    }

    public function testForeignAgentCannotBeStartedEvenWithValidToken(): void
    {
        $other = new Fixtures(static::getContainer());
        $foreign = $other->publish($other->agent('Fremd', $other->provider()['chat']));
        $own = $this->fx->publish($this->fx->agent('Eigen', $this->fx->provider()['chat']));
        $employee = $this->fx->user('Mia', $this->fx->root);
        $this->loginAs($employee);

        // Take a valid CSRF token from the own agent's start form and replay it against the foreign agent.
        $crawler = $this->client->request('GET', '/chat');
        $token = $crawler->filter('form[action="/chat/start/'.$own->getId().'"] input[name=_token]')->attr('value');
        $this->client->request('POST', '/chat/start/'.$foreign->getId(), ['_token' => $token]);
        $this->assertStatus(404);
    }

    public function testPlatformAdminHasNoAccessToTenantData(): void
    {
        $platform = new \App\Entity\User(null, 'ops-'.bin2hex(random_bytes(3)).'@platform.test', 'Betrieb');
        $platform->setPlatformAdmin(true);
        $platform->setPassword('!');
        $this->em()->persist($platform);
        $this->em()->flush();
        $this->fx->enableMfa($platform);
        $this->loginAs($platform);

        $this->client->request('GET', '/platform/tenants');
        $this->assertStatus(200);
        foreach (['/chat', '/knowledge', '/agents', '/admin/users'] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(403);
        }
    }
}
