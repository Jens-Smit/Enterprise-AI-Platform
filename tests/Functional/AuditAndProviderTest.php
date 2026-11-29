<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\AuditChainVerifier;
use App\Audit\AuditLogger;
use App\Chat\ChatService;
use App\Entity\LlmProvider;
use App\Security\Crypto\SecretBox;
use Doctrine\DBAL\Exception as DbalException;

final class AuditAndProviderTest extends FunctionalTestCase
{
    public function testAuditLogIsAppendOnlyAtDatabaseLevel(): void
    {
        $this->fx->service(AuditLogger::class)->log('test.event', resourceType: 'test', tenant: $this->fx->tenant);
        $connection = $this->em()->getConnection();

        foreach (['UPDATE audit_log SET action = \'manipuliert\'', 'DELETE FROM audit_log', 'TRUNCATE audit_log'] as $sql) {
            $connection->executeStatement('SAVEPOINT audit_probe');
            try {
                $connection->executeStatement($sql);
                self::fail('Statement was not blocked: '.$sql);
            } catch (DbalException $e) {
                self::assertStringContainsString('append-only', $e->getMessage());
            } finally {
                $connection->executeStatement('ROLLBACK TO SAVEPOINT audit_probe');
            }
        }
    }

    public function testHashChainDetectsTampering(): void
    {
        $logger = $this->fx->service(AuditLogger::class);
        for ($i = 0; $i < 3; ++$i) {
            $logger->log('test.chain', context: ['i' => $i], tenant: $this->fx->tenant);
        }
        $verifier = $this->fx->service(AuditChainVerifier::class);
        $before = $verifier->verify();
        self::assertTrue($before['valid']);

        // Simulate an attacker with table-owner rights who disables the trigger (DDL is rolled back with the test).
        $connection = $this->em()->getConnection();
        $connection->executeStatement('ALTER TABLE audit_log DISABLE TRIGGER audit_log_no_modify');
        $id = $connection->fetchOne("SELECT id FROM audit_log WHERE action = 'test.chain' ORDER BY id DESC LIMIT 1 OFFSET 1");
        $connection->executeStatement("UPDATE audit_log SET context = '{\"i\":99}' WHERE id = ?", [$id]);
        $connection->executeStatement('ALTER TABLE audit_log ENABLE TRIGGER audit_log_no_modify');

        $result = $verifier->verify();
        self::assertFalse($result['valid']);
        self::assertSame((string) $id, (string) $result['brokenAtId']);
    }

    public function testRelevantActionsAreAudited(): void
    {
        $agent = $this->fx->publish($this->fx->agent('Audit', $this->fx->provider()['chat']));
        $chat = $this->fx->service(ChatService::class);
        $chat->send($chat->start($this->fx->admin, $agent, false), $this->fx->admin, 'Hallo');

        $actions = $this->em()->getConnection()->fetchFirstColumn('SELECT action FROM audit_log WHERE tenant_id = ?', [$this->fx->tenant->getId()->toRfc4122()]);
        foreach (['tenant.create', 'provider.update', 'agent.start_testing', 'agent.submit', 'agent.approve'] as $expected) {
            self::assertContains($expected, $actions);
        }
    }

    public function testApiKeysAreEncryptedAndNeverRendered(): void
    {
        $models = $this->fx->provider(apiKey: 'sk-live-ABCDEF1234567890');
        $provider = $models['provider'];

        $stored = (string) $this->em()->getConnection()->fetchOne('SELECT api_key_encrypted FROM llm_provider WHERE id = ?', [$provider->getId()->toRfc4122()]);
        self::assertStringNotContainsString('ABCDEF1234567890', $stored);
        self::assertSame('sk-live-ABCDEF1234567890', $this->fx->service(SecretBox::class)->decrypt($stored));
        self::assertStringNotContainsString('ABCDEF', (string) $this->em()->getConnection()->fetchOne("SELECT string_agg(context::text, ' ') FROM audit_log WHERE tenant_id = ?", [$this->fx->tenant->getId()->toRfc4122()]));

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        foreach (['/admin/providers', '/admin/providers/'.$provider->getId().'/edit'] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(200);
            self::assertStringNotContainsString('ABCDEF123456', (string) $this->client->getResponse()->getContent());
        }

        // Saving the form without entering a key keeps the existing key.
        $this->press('/admin/providers/'.$provider->getId().'/edit', 'Speichern', ['provider_form[name]' => 'Umbenannt']);
        $reloaded = $this->em()->find(LlmProvider::class, $provider->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Umbenannt', $reloaded->getName());
        self::assertSame('sk-live-ABCDEF1234567890', $this->fx->service(SecretBox::class)->decrypt((string) $reloaded->getApiKeyEncrypted()));
    }

    public function testBudgetsStopUsageWhenExhausted(): void
    {
        $agent = $this->fx->publish($this->fx->agent('Budget', $this->fx->provider()['chat']));
        $this->fx->tenant->setMonthlyTokenBudget(100);
        $this->em()->flush();
        $chat = $this->fx->service(ChatService::class);
        $conversation = $chat->start($this->fx->admin, $agent, false);

        $chat->send($conversation, $this->fx->admin, 'Erste Frage'); // uses 120 tokens (mock)
        $requests = \count($this->llm()->chatRequests());
        $notice = $chat->send($conversation, $this->fx->admin, 'Zweite Frage');
        self::assertSame(\App\Enum\MessageRole::Notice, $notice->getRole());
        self::assertStringContainsString('Budget', $notice->getContent());
        self::assertSame($requests, \count($this->llm()->chatRequests()), 'no provider call after the budget is exhausted');
    }

    public function testProviderRestrictedToUnitsIsNotUsableElsewhere(): void
    {
        $hr = $this->fx->unit('Personal');
        $sales = $this->fx->unit('Vertrieb');
        $models = $this->fx->provider();
        $models['provider']->getAllowedUnits()->add($hr);
        $this->em()->flush();
        $agent = $this->fx->publish($this->fx->agent('HR-intern', $models['chat'], unit: $hr));
        $salesUser = $this->fx->user('Silke', $sales);
        $chat = $this->fx->service(ChatService::class);

        $conversation = $chat->start($salesUser, $agent, false);
        $requests = \count($this->llm()->chatRequests());
        $reply = $chat->send($conversation, $salesUser, 'Hallo');
        self::assertSame($requests, \count($this->llm()->chatRequests()), 'provider not called for a unit outside its approval');
        self::assertStringContainsString('nicht', $reply->getContent());
    }
}
