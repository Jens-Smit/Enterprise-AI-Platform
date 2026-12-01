<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Agent\AgentLifecycle;
use App\Chat\ChatService;
use App\Entity\KnowledgeBase;
use App\Enum\DataCategory;
use App\Enum\DocumentStatus;
use App\Knowledge\KnowledgeService;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Knowledge classified as personal or confidential must only reach providers that are
 * explicitly cleared for personal data – at publication, at indexing and on every request.
 */
final class DataClassificationTest extends FunctionalTestCase
{
    public function testSensitiveKnowledgeNeverReachesAnUnclearedChatProvider(): void
    {
        $models = $this->fx->provider(allowPersonalData: false);
        $kb = $this->fx->knowledgeBase('Personalakten', null);
        $this->fx->document($kb, 'Maier', 'Die Kündigungsfrist von Herrn Maier endet am 31. März.');
        $agent = $this->fx->publish($this->fx->agent('Assistent', $models['chat'], [], [$kb]));

        // Reclassified after publication: the running agent must stop sending the content.
        $kb->setDataCategory(DataCategory::Personal);
        $this->em()->flush();

        $chat = $this->fx->service(ChatService::class);
        $user = $this->fx->user('Lea', $this->fx->root);
        $chat->send($chat->start($user, $agent, false), $user, 'Wann endet die Kündigungsfrist von Herrn Maier?');

        self::assertStringContainsString('Kündigungsfrist', $this->llm()->sentText(), 'the question itself is sent');
        self::assertStringNotContainsString('31. März', $this->llm()->sentText(), 'sensitive knowledge is withheld');
    }

    public function testClearedProviderReceivesSensitiveKnowledge(): void
    {
        $models = $this->fx->provider(allowPersonalData: true);
        $kb = $this->fx->knowledgeBase('Personalakten', null);
        $kb->setDataCategory(DataCategory::Personal);
        $this->em()->flush();
        $this->fx->document($kb, 'Maier', 'Die Kündigungsfrist von Herrn Maier endet am 31. März.');
        $agent = $this->fx->publish($this->fx->agent('Assistent', $models['chat'], [], [$kb]));

        $chat = $this->fx->service(ChatService::class);
        $user = $this->fx->user('Lea', $this->fx->root);
        $chat->send($chat->start($user, $agent, false), $user, 'Wann endet die Kündigungsfrist von Herrn Maier?');

        self::assertStringContainsString('31. März', $this->llm()->sentText());
    }

    public function testAgentWithSensitiveKnowledgeCannotBePublishedOnUnclearedProvider(): void
    {
        $models = $this->fx->provider(allowPersonalData: false);
        $kb = $this->confidentialKnowledgeBase(null);
        $agent = $this->fx->agent('Assistent', $models['chat'], [], [$kb]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('nicht für personenbezogene oder vertrauliche Daten freigegeben');
        $this->fx->service(AgentLifecycle::class)->apply($agent, 'start_testing', $this->fx->admin);
    }

    public function testSensitiveKnowledgeIsNotEmbeddedByUnclearedProvider(): void
    {
        $models = $this->fx->provider(allowPersonalData: false);
        $kb = $this->confidentialKnowledgeBase($models['embedding']);

        $violations = $this->fx->service(ValidatorInterface::class)->validate($kb);
        self::assertCount(1, $violations);
        self::assertSame('embeddingModel', $violations->get(0)->getPropertyPath());

        $document = $this->fx->document($kb, 'Strategie', 'Übernahme der Firma X im zweiten Quartal.');
        self::assertSame(DocumentStatus::Failed, $document->getStatus());
        self::assertStringContainsString('Vertraulich', (string) $document->getErrorMessage());
        self::assertStringNotContainsString('Übernahme', $this->llm()->sentText(), 'nothing was sent for embedding');
    }

    public function testSensitiveProposalsOnlyEnterMatchingKnowledgeBases(): void
    {
        $knowledge = $this->fx->service(KnowledgeService::class);
        $general = $this->fx->knowledgeBase('FAQ', null);
        $proposal = $knowledge->propose($general, 'Gehalt', 'Gehalt von Frau Schulz: 4.200 Euro', DataCategory::Personal, $this->fx->admin, null, 'Chat');

        try {
            $knowledge->approveProposal($this->fx->admin, $proposal, null, null);
            self::fail('A personal-data proposal must not enter a knowledge base classified as general.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Einstufung der Wissensdatenbank', $e->getMessage());
        }

        $general->setDataCategory(DataCategory::Personal);
        $this->em()->flush();
        $document = $knowledge->approveProposal($this->fx->admin, $proposal, null, null);
        self::assertSame('Gehalt', $document->getTitle());
    }

    private function confidentialKnowledgeBase(?\App\Entity\LlmModel $embedding): KnowledgeBase
    {
        $kb = $this->fx->knowledgeBase('Strategie', $embedding);
        $kb->setDataCategory(DataCategory::Confidential);
        $this->em()->flush();

        return $kb;
    }
}
