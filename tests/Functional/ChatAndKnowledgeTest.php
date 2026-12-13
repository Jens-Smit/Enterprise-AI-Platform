<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Chat\ChatService;
use App\Entity\ToolExecution;
use App\Entity\UsageRecord;
use App\Enum\MessageRole;
use App\Enum\ToolExecutionStatus;

/**
 * Chat runtime end-to-end: retrieval with document level ACL, tool loop, usage accounting,
 * privacy of conversations.
 */
final class ChatAndKnowledgeTest extends FunctionalTestCase
{
    public function testChatAnswersWithSourcesAndRecordsUsage(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        $this->fx->document($kb, 'Urlaub', 'Mitarbeitende haben 30 Tage Urlaub pro Jahr.');
        $agent = $this->fx->publish($this->fx->agent('HR', $models['chat'], [], [$kb]));
        $employee = $this->fx->user('Lea', $this->fx->root);

        $this->loginAs($employee);
        $crawler = $this->client->request('GET', '/chat');
        $this->client->submit($crawler->filter('form[action="/chat/start/'.$agent->getId().'"]')->form());
        $this->client->followRedirect();
        $this->assertStatus(200);
        $form = $this->client->getCrawler()->filter('form[action$="/messages"]')->form(['message' => 'Wie viel Urlaub habe ich?']);
        $this->client->request('POST', $form->getUri(), $form->getValues(), [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertStatus(200);
        $html = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['html'];

        self::assertStringContainsString('Antwort: Wie viel Urlaub habe ich?', $html);
        self::assertStringContainsString('Urlaub', $html, 'source shown');
        self::assertStringContainsString('30 Tage Urlaub', $this->llm()->sentText(), 'retrieved chunk sent as context');
        self::assertStringContainsString('Du bist HR', $this->llm()->sentText(), 'system prompt from the approved version');

        $usage = $this->em()->getRepository(UsageRecord::class)->findBy(['tenant' => $this->fx->tenant, 'user' => $employee]);
        self::assertNotEmpty($usage);
        self::assertContains('chat', array_map(static fn (UsageRecord $u): string => $u->getPurpose(), $usage));
    }

    public function testRestrictedDocumentsNeverReachTheModelForOtherUnits(): void
    {
        $models = $this->fx->provider();
        $hr = $this->fx->unit('Personal');
        $sales = $this->fx->unit('Vertrieb');
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        $this->fx->document($kb, 'Gehaltsbänder', 'Gehaltsband Stufe A beträgt 52000 Euro.', [$hr]);
        $this->fx->document($kb, 'Reisekosten', 'Gehaltsband und Reisekosten werden monatlich abgerechnet.');
        $agent = $this->fx->publish($this->fx->agent('Assistent', $models['chat'], [], [$kb]));
        $chat = $this->fx->service(ChatService::class);

        $salesUser = $this->fx->user('Sven', $sales);
        $chat->send($chat->start($salesUser, $agent, false), $salesUser, 'Welches Gehaltsband gibt es?');
        self::assertStringNotContainsString('52000', $this->llm()->sentText());
        self::assertStringContainsString('Reisekosten', $this->llm()->sentText());

        $this->llm()->clear();
        $hrUser = $this->fx->user('Hanna', $hr);
        $chat->send($chat->start($hrUser, $agent, false), $hrUser, 'Welches Gehaltsband gibt es?');
        self::assertStringContainsString('52000', $this->llm()->sentText());
    }

    public function testRevokedDocumentsAreNotRetrieved(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        $doc = $this->fx->document($kb, 'Alt', 'Veraltete Regel zum Dienstwagen.');
        $this->fx->service(\App\Knowledge\KnowledgeService::class)->revoke($this->fx->admin, $doc);
        $agent = $this->fx->publish($this->fx->agent('A', $models['chat'], [], [$kb]));
        $chat = $this->fx->service(ChatService::class);
        $chat->send($chat->start($this->fx->admin, $agent, false), $this->fx->admin, 'Dienstwagen?');

        self::assertStringNotContainsString('Veraltete Regel', $this->llm()->sentText());
    }

    public function testToolLoopExecutesAllowedToolAndDeniesOthers(): void
    {
        $models = $this->fx->provider();
        $agent = $this->fx->publish($this->fx->agent('Zeit', $models['chat'], ['current_datetime']));
        $chat = $this->fx->service(ChatService::class);
        $conversation = $chat->start($this->fx->admin, $agent, false);

        $reply = $chat->send($conversation, $this->fx->admin, 'Uhrzeit? [tool:current_datetime]');
        self::assertSame(MessageRole::Assistant, $reply->getRole());
        self::assertStringStartsWith('Werkzeugergebnis:', $reply->getContent());

        // send_email is not enabled for this agent: the model is not even offered the tool.
        $chat->send($conversation, $this->fx->admin, 'Mail bitte [tool:send_email {"to":"a@b.de","subject":"x","body":"y"}]');
        $offered = [];
        foreach ($this->llm()->chatRequests() as $request) {
            foreach ($request['body']['tools'] ?? [] as $tool) {
                $offered[] = $tool['function']['name'];
            }
        }
        self::assertNotContains('send_email', $offered);
        $executions = $this->em()->getRepository(ToolExecution::class)->findBy(['conversation' => $conversation]);
        self::assertCount(1, $executions);
        self::assertSame(ToolExecutionStatus::Executed, $executions[0]->getStatus());
    }

    public function testProviderErrorsDoNotLeakApiKeys(): void
    {
        $models = $this->fx->provider(apiKey: 'sk-super-geheim-4711');
        $agent = $this->fx->publish($this->fx->agent('Fehler', $models['chat']));
        $chat = $this->fx->service(ChatService::class);
        $reply = $chat->send($chat->start($this->fx->admin, $agent, false), $this->fx->admin, 'Bitte [fail]');

        self::assertStringNotContainsString('sk-super-geheim-4711', $reply->getContent());
        self::assertStringNotContainsString('Upstream failure', $reply->getContent(), 'raw provider errors stay out of the chat');
        self::assertStringContainsString('derzeit nicht erreichbar', $reply->getContent());
        self::assertSame('Bearer sk-super-geheim-4711', $this->llm()->chatRequests()[0]['headers']['authorization'] ?? null, 'key is sent to the provider');
    }

    public function testConversationsArePrivateAndInspectionIsAudited(): void
    {
        $models = $this->fx->provider();
        $agent = $this->fx->publish($this->fx->agent('Privat', $models['chat']));
        $owner = $this->fx->user('Olga', $this->fx->root);
        $colleague = $this->fx->user('Carl', $this->fx->root);
        $chat = $this->fx->service(ChatService::class);
        $conversation = $chat->start($owner, $agent, false);
        $chat->send($conversation, $owner, 'Meine private Frage zur Elternzeit');

        $this->loginAs($colleague);
        $this->client->request('GET', '/chat/'.$conversation->getId());
        $this->assertStatus(404);

        // Admin sees metadata only until an inspection with a reason is recorded.
        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        $this->client->request('GET', '/admin/conversations');
        self::assertStringNotContainsString('Elternzeit', (string) $this->client->getResponse()->getContent());

        $this->submit('/admin/conversations/'.$conversation->getId().'/inspect', 'form[method=post]', ['reason' => 'zu kurz']);
        self::assertStringNotContainsString('Meine private Frage', (string) $this->client->getResponse()->getContent());

        $this->submit('/admin/conversations/'.$conversation->getId().'/inspect', 'form[method=post]', ['reason' => 'Beschwerde über fehlerhafte Antwort, Ticket 123']);
        $this->assertStatus(200);
        self::assertStringContainsString('Meine private Frage zur Elternzeit', (string) $this->client->getResponse()->getContent());

        $logged = $this->em()->getConnection()->fetchAssociative("SELECT context::text AS context FROM audit_log WHERE action = 'conversation.inspect' AND resource_id = ?", [$conversation->getId()->toRfc4122()]);
        self::assertIsArray($logged);
        self::assertStringContainsString('Ticket 123', (string) $logged['context']);

        // The owner can see that an inspection happened.
        $this->loginAs($owner);
        $this->client->request('GET', '/account/inspections');
        self::assertStringContainsString('Ticket 123', (string) $this->client->getResponse()->getContent());
    }

    public function testUploadRejectsExecutablesAndIndexesTextInBackground(): void
    {
        $kb = $this->fx->knowledgeBase('Uploads', null);
        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);

        $exe = tempnam(sys_get_temp_dir(), 'exe');
        file_put_contents($exe, "MZ\x90\x00\x03\x00\x00\x00binary");
        $crawler = $this->client->request('GET', '/knowledge/'.$kb->getId().'/upload');
        $form = $crawler->filter('form[name=document_upload]')->form();
        $values = $form->getPhpValues();
        $files = ['document_upload' => ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($exe, 'tool.exe', null, null, true)]];
        $this->client->request('POST', $form->getUri(), $values, $files);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM knowledge_document WHERE knowledge_base_id = ?', [$kb->getId()->toRfc4122()]));

        $txt = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($txt, 'Die Kantine öffnet um 11:30 Uhr.');
        $crawler = $this->client->request('GET', '/knowledge/'.$kb->getId().'/upload');
        $form = $crawler->filter('form[name=document_upload]')->form();
        $files = ['document_upload' => ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($txt, 'kantine.txt', null, null, true)]];
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), $files);
        self::assertResponseRedirects();
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM knowledge_document WHERE knowledge_base_id = ?', [$kb->getId()->toRfc4122()]));

        /** @var \Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertCount(1, $transport->getSent());
        $message = $transport->getSent()[0]->getMessage();
        self::assertInstanceOf(\App\Message\IndexDocument::class, $message);
        static::getContainer()->get(\App\MessageHandler\IndexDocumentHandler::class)($message);
        self::assertSame('indexed', $this->em()->getConnection()->fetchOne('SELECT status FROM knowledge_document WHERE knowledge_base_id = ?', [$kb->getId()->toRfc4122()]));
        @unlink($exe);
        @unlink($txt);
    }

    public function testStreamedAnswerIsDeliveredAsServerSentEvents(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        $this->fx->document($kb, 'Urlaub', 'Mitarbeitende haben 30 Tage Urlaub pro Jahr.');
        $agent = $this->fx->publish($this->fx->agent('HR', $models['chat'], [], [$kb]));
        $employee = $this->fx->user('Lea', $this->fx->root);

        $this->loginAs($employee);
        $crawler = $this->client->request('GET', '/chat');
        $this->client->submit($crawler->filter('form[action="/chat/start/'.$agent->getId().'"]')->form());
        $this->client->followRedirect();
        $form = $this->client->getCrawler()->filter('form[action$="/messages"]')->form(['message' => 'Wie viel Urlaub habe ich?']);

        $url = preg_replace('#/messages$#', '/stream', $form->getUri());
        fwrite(\STDERR, "\nURL=$url\n");
        $this->client->request('POST', $url, $form->getValues(), [], ['HTTP_ACCEPT' => 'text/event-stream']);
        self::assertStatus(200);
        $response = $this->client->getResponse();
        self::assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
        // The kernel browser executes the streamed callback and buffers its output.
        $body = (string) $this->client->getInternalResponse()->getContent();

        self::assertStringContainsString('event: delta', $body, 'token deltas streamed');
        $events = $this->parseSse($body);
        $deltas = implode('', array_map(static fn (array $e): string => $e['data']['text'] ?? '', array_filter($events, static fn (array $e): bool => 'delta' === $e['event'])));
        self::assertSame('Antwort: Wie viel Urlaub habe ich?', $deltas, 'deltas concatenate to the full answer');
        self::assertStringContainsString('event: done', $body, 'final html event present');
        self::assertSame('assistant', $this->sseEvent($events, 'done')['data']['role']);
        self::assertStringContainsString('Urlaub', $this->sseEvent($events, 'done')['data']['html'], 'final html carries sources');

        // The streamed answer is persisted exactly once, with sources and token usage.
        $messages = $this->em()->getRepository(\App\Entity\ChatMessage::class)->findBy(['conversation' => $this->em()->getRepository(\App\Entity\Conversation::class)->findOneBy([])]);
        $assistant = array_values(array_filter($messages, static fn (\App\Entity\ChatMessage $m): bool => MessageRole::Assistant === $m->getRole()))[0] ?? null;
        self::assertNotNull($assistant, 'assistant answer persisted');
        self::assertSame('Antwort: Wie viel Urlaub habe ich?', $assistant->getContent());
        self::assertNotSame([], $assistant->getSources(), 'sources attached');
        self::assertSame(100, $assistant->getPromptTokens());
        self::assertSame(20, $assistant->getCompletionTokens());
    }

    /**
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    private function parseSse(string $body): array
    {
        $events = [];
        foreach (preg_split('/\n\n/', $body) ?: [] as $block) {
            $event = 'message';
            $data = '';
            foreach (preg_split('/\n/', $block) ?: [] as $line) {
                if (str_starts_with($line, 'event:')) {
                    $event = trim(substr($line, 6));
                } elseif (str_starts_with($line, 'data:')) {
                    $data .= trim(substr($line, 5));
                }
            }
            if ('' !== $data) {
                $events[] = ['event' => $event, 'data' => json_decode($data, true, 512, \JSON_THROW_ON_ERROR)];
            }
        }

        return $events;
    }

    /**
     * @param list<array{event: string, data: array<string, mixed>}> $events
     *
     * @return array{event: string, data: array<string, mixed>}
     */
    private function sseEvent(array $events, string $name): array
    {
        foreach ($events as $event) {
            if ($event['event'] === $name) {
                return $event;
            }
        }

        self::fail('SSE event "'.$name.'" not found.');
    }

    public function testStreamedToolCallExecutesToolsAndStreamsFinalAnswer(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('FAQ', $models['embedding']);
        $agent = $this->fx->publish($this->fx->agent('A', $models['chat'], ['propose_knowledge'], [$kb]));
        $employee = $this->fx->user('Tim', $this->fx->root);

        $this->loginAs($employee);
        $crawler = $this->client->request('GET', '/chat');
        $this->client->submit($crawler->filter('form[action="/chat/start/'.$agent->getId().'"]')->form());
        $this->client->followRedirect();
        $form = $this->client->getCrawler()->filter('form[action$="/messages"]')->form(['message' => 'Merk dir das [tool:propose_knowledge {"knowledge_base":"FAQ","title":"Neu","content":"Inhalt","category":"general"}]']);

        $url = preg_replace('#/messages$#', '/stream', $form->getUri());
        fwrite(\STDERR, "\nURL=$url\n");
        $this->client->request('POST', $url, $form->getValues(), [], ['HTTP_ACCEPT' => 'text/event-stream']);
        self::assertStatus(200);
        $body = (string) $this->client->getInternalResponse()->getContent();

        self::assertStringContainsString('event: tool', $body, 'tool activity streamed');
        self::assertStringContainsString('event: done', $body);
        self::assertStringContainsString('Werkzeugergebnis:', $body, 'second turn streamed after tool execution');
        self::assertNotEmpty($this->em()->getRepository(ToolExecution::class)->findAll(), 'tool execution persisted');
    }

    public function testStreamRequiresCsrfToken(): void
    {
        $models = $this->fx->provider();
        $agent = $this->fx->publish($this->fx->agent('A', $models['chat']));
        $employee = $this->fx->user('Nina', $this->fx->root);

        $this->loginAs($employee);
        $crawler = $this->client->request('GET', '/chat');
        $this->client->submit($crawler->filter('form[action="/chat/start/'.$agent->getId().'"]')->form());
        $this->client->followRedirect();
        $id = $this->client->getCrawler()->filter('form[action$="/messages"]')->attr('action');
        $id = preg_replace('#^.*?/chat/#', '', preg_replace('#/messages$#', '', $id));

        $this->client->request('POST', '/chat/'.$id.'/stream', ['message' => 'Hallo', '_token' => 'invalid'], [], ['HTTP_ACCEPT' => 'text/event-stream']);
        self::assertStatus(403);
    }

}
