<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Tests\Support\Fixtures;
use App\Tests\Support\MockLlmHttpClient;
use App\Tests\Support\MockLlmRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Base class for tests against the real kernel and PostgreSQL. Each test runs in a
 * transaction that is rolled back afterwards (dama/doctrine-test-bundle).
 */
abstract class FunctionalTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected Fixtures $fx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        // Keep one kernel (and one entity manager) for the whole test, like a long-lived request scope.
        $this->client->disableReboot();
        $this->fx = new Fixtures(static::getContainer());
        // Rate limiter state lives in a persistent cache pool; start every test with a clean slate.
        $limiterCache = static::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(\Psr\Cache\CacheItemPoolInterface::class, $limiterCache);
        $limiterCache->clear();
        $this->llm()->clear();
    }

    protected function llm(): MockLlmRecorder
    {
        $client = static::getContainer()->get(MockLlmHttpClient::class);
        \assert($client instanceof MockLlmHttpClient);

        return $client->recorder;
    }

    protected function em(): EntityManagerInterface
    {
        return $this->fx->em();
    }

    /** Logs in through the session (2FA is covered separately in SecurityTest). */
    protected function loginAs(User $user): void
    {
        $this->client->loginUser($user);
    }

    /**
     * Loads a page and submits one of its forms (CSRF tokens come from the rendered page).
     *
     * @param array<string, mixed> $values
     */
    protected function submit(string $pageUrl, string $formSelector, array $values = []): void
    {
        $crawler = $this->client->request('GET', $pageUrl);
        self::assertResponseIsSuccessful();
        $node = $crawler->filter($formSelector);
        self::assertGreaterThan(0, $node->count(), 'Form not found: '.$formSelector);
        $this->client->submit($node->first()->form(), $values);
    }

    /**
     * Loads a page and presses a submit button (by its label), sending that button's name/value.
     *
     * @param array<string, mixed> $values
     */
    protected function press(string $pageUrl, string $buttonLabel, array $values = []): void
    {
        $crawler = $this->client->request('GET', $pageUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton($buttonLabel)->form(), $values);
    }

    protected function assertStatus(int $expected): void
    {
        self::assertSame($expected, $this->client->getResponse()->getStatusCode(), (string) substr((string) $this->client->getResponse()->getContent(), 0, 600));
    }
}
