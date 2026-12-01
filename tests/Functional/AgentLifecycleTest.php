<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Agent\AgentLifecycle;
use App\Chat\ChatService;

final class AgentLifecycleTest extends FunctionalTestCase
{
    public function testFourEyesPrincipleAndVersioning(): void
    {
        $lifecycle = $this->fx->service(AgentLifecycle::class);
        $agent = $this->fx->agent('Support', $this->fx->provider()['chat']);

        $lifecycle->apply($agent, 'start_testing', $this->fx->admin);
        $lifecycle->apply($agent, 'submit', $this->fx->admin);
        try {
            $lifecycle->apply($agent, 'approve', $this->fx->admin);
            self::fail('Submitter approved own agent.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Vier-Augen', $e->getMessage());
        }

        $approver = $this->fx->user('Prüferin', $this->fx->root, ['Abteilungsleitung']);
        $version = $lifecycle->apply($agent, 'approve', $approver, 'ok');
        self::assertNotNull($version);
        self::assertSame(1, $version->getVersionNumber());
        self::assertSame('active', $agent->getStatus());
        self::assertSame('Du bist Support. Antworte sachlich.', $version->getSnapshot()['systemPrompt']);
    }

    public function testEditingActiveAgentKeepsServingTheApprovedVersion(): void
    {
        $agent = $this->fx->publish($this->fx->agent('Stabil', $this->fx->provider()['chat']));
        $chat = $this->fx->service(ChatService::class);

        $agent->setSystemPrompt('UNGEPRÜFTE NEUE ANWEISUNG');
        $this->fx->service(AgentLifecycle::class)->recordEdit($agent, $this->fx->admin);
        self::assertSame('draft', $agent->getStatus());
        self::assertTrue($agent->isPublished(), 'approved version stays available while the next one is prepared');

        $chat->send($chat->start($this->fx->admin, $agent, false), $this->fx->admin, 'Hallo');
        self::assertStringContainsString('Du bist Stabil', $this->llm()->sentText());
        self::assertStringNotContainsString('UNGEPRÜFTE', $this->llm()->sentText());

        // Test conversations use the draft configuration.
        $this->llm()->clear();
        $chat->send($chat->start($this->fx->admin, $agent, true), $this->fx->admin, 'Hallo');
        self::assertStringContainsString('UNGEPRÜFTE NEUE ANWEISUNG', $this->llm()->sentText());
    }

    public function testUnapprovedProviderBlocksSubmission(): void
    {
        $agent = $this->fx->agent('Ohne Freigabe', $this->fx->provider(approved: false)['chat']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('nicht freigegeben');
        $this->fx->service(AgentLifecycle::class)->apply($agent, 'start_testing', $this->fx->admin);
    }

    public function testRetiredAgentNeedsNewApproval(): void
    {
        $lifecycle = $this->fx->service(AgentLifecycle::class);
        $agent = $this->fx->publish($this->fx->agent('Alt', $this->fx->provider()['chat']));
        $conversation = $this->fx->service(ChatService::class)->start($this->fx->admin, $agent, false);

        $lifecycle->apply($agent, 'retire', $this->fx->admin);
        $lifecycle->apply($agent, 'reactivate', $this->fx->admin);
        self::assertFalse($agent->isPublished());

        $this->expectException(\DomainException::class);
        $this->fx->service(ChatService::class)->send($conversation, $this->fx->admin, 'Noch da?');
    }

    public function testEmployeeCannotUseAgentOutsideVisibleUnits(): void
    {
        $sales = $this->fx->unit('Vertrieb');
        $hr = $this->fx->unit('Personal');
        $agent = $this->fx->publish($this->fx->agent('Nur Personal', $this->fx->provider()['chat'], visibleUnits: [$hr]));
        $salesUser = $this->fx->user('Sam', $sales);

        $this->loginAs($salesUser);
        $crawler = $this->client->request('GET', '/chat');
        self::assertSame(0, $crawler->filter('form[action="/chat/start/'.$agent->getId().'"]')->count());
        $this->client->request('POST', '/chat/start/'.$agent->getId(), ['_token' => 'invalid']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testUnitScopedManagerCannotManageAgentsOfOtherUnits(): void
    {
        $sales = $this->fx->unit('Vertrieb');
        $hr = $this->fx->unit('Personal');
        $hrAgent = $this->fx->agent('HR-Bot', $this->fx->provider()['chat'], unit: $hr);
        $salesLead = $this->fx->user('Leitung', $sales, ['Abteilungsleitung']);

        $this->loginAs($salesLead);
        $this->client->request('GET', '/agents/'.$hrAgent->getId().'/edit');
        $this->assertStatus(403);
        $this->expectException(\DomainException::class);
        $this->fx->service(AgentLifecycle::class)->apply($hrAgent, 'start_testing', $salesLead);
    }

    public function testAgentWithToolsRequiresToolCallingModel(): void
    {
        $models = $this->fx->provider();
        $model = $models['chat'];
        $model->setSupportsToolCalling(null); // unknown to every bridge catalog
        $this->em()->flush();

        $agent = $this->fx->agent('Werkzeugagent', $model, ['ask_agent']);
        $problems = $this->fx->service(AgentLifecycle::class)->validate($agent);
        self::assertNotEmpty(array_filter($problems, static fn (string $p): bool => str_contains($p, 'Werkzeug-Aufrufe')));

        // Administratively confirmed capability makes the configuration valid again.
        $model->setSupportsToolCalling(true);
        $this->em()->flush();
        self::assertSame([], $this->fx->service(AgentLifecycle::class)->validate($agent));
    }
}
