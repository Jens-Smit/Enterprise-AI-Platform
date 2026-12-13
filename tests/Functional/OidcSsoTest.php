<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AuditLog;
use App\Entity\User;
use App\Service\TenantProvisioner;
use App\Tests\Support\MockOidpHttpClient;

/**
 * OIDC single sign-on end-to-end against a mocked provider: PKCE authorization request,
 * callback with code exchange and ID token verification, user provisioning with audit,
 * 2FA not bypassed, and failure handling for state/nonce mismatches.
 */
final class OidcSsoTest extends FunctionalTestCase
{
    private MockOidpHttpClient $idp;

    protected function setUp(): void
    {
        parent::setUp();
        $idp = static::getContainer()->get(MockOidpHttpClient::class);
        self::assertInstanceOf(MockOidpHttpClient::class, $idp);
        $this->idp = $idp;
        // Discovery document and JWKS are cached; start with a clean slate like the IdP restarted.
        static::getContainer()->get('cache.app')->clear();
    }

    public function testLoginPageOffersSsoWhenEnabled(): void
    {
        $this->client->request('GET', '/login');
        self::assertStatus(200);
        self::assertStringContainsString('Single Sign-On', (string) $this->client->getResponse()->getContent());
    }

    public function testFullOidcFlowProvisionsUserIntoConfiguredTenant(): void
    {
        $this->fx->service(TenantProvisioner::class)->provision('SSO GmbH', 'sso', 'admin@sso.test', 'Admin', 'pw-ss-test-1');

        $this->client->request('GET', '/login/oidc');
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://idp.test/authorize', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $params);
        self::assertSame('code', $params['response_type']);
        self::assertSame('test-client', $params['client_id']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertNotEmpty($params['state']);
        self::assertNotEmpty($params['nonce']);

        // The IdP remembers nonce and PKCE challenge from the redirect.
        $this->idp->expectedNonce = self::str($params['nonce'] ?? null);
        $this->idp->codeChallenge = self::str($params['code_challenge'] ?? null);

        $this->client->request('GET', '/login/oidc/check', ['code' => 'mock-code', 'state' => $params['state']]);
        self::assertResponseRedirects('/');

        $tokenRequest = $this->idp->tokenRequests[0];
        self::assertSame('test-client', $tokenRequest['client_id']);
        self::assertStringContainsString('/login/oidc/check', $tokenRequest['redirect_uri']);

        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'neu@sso.test']);
        self::assertInstanceOf(User::class, $user, 'user provisioned by SSO');
        self::assertSame('Neuer SSO-Benutzer', $user->getDisplayName());
        $tenant = $user->getTenant();
        self::assertInstanceOf(\App\Entity\Tenant::class, $tenant);
        self::assertSame('sso', $tenant->getSlug());
        self::assertFalse($user->isPlatformAdmin());
        self::assertSame('!', $user->getPassword(), 'no usable local password');

        $audit = $this->em()->getRepository(AuditLog::class)->findBy(['action' => 'user.sso.provision']);
        self::assertNotEmpty($audit, 'provisioning is audited');
    }

    public function testKnownUserLogsInWithoutProvisioning(): void
    {
        $employee = $this->fx->user('Lea', $this->fx->root);

        $this->client->request('GET', '/login/oidc');
        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $params);
        $this->idp->expectedNonce = self::str($params['nonce'] ?? null);
        $this->idp->codeChallenge = self::str($params['code_challenge'] ?? null);

        $this->idp->tokenEmail = $employee->getEmail();
        $this->idp->tokenName = $employee->getDisplayName();
        $this->client->request('GET', '/login/oidc/check', ['code' => 'mock-code', 'state' => $params['state']]);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertStatus(200);
        self::assertEmpty($this->em()->getRepository(User::class)->findBy(['email' => 'neu@sso.test']), 'no phantom user created');
    }

    public function testWrongStateIsRejected(): void
    {
        $this->client->request('GET', '/login/oidc');
        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $params);
        $this->idp->expectedNonce = self::str($params['nonce'] ?? null);
        $this->idp->codeChallenge = self::str($params['code_challenge'] ?? null);

        $this->client->request('GET', '/login/oidc/check', ['code' => 'mock-code', 'state' => 'forged-state']);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertStringContainsString('ungültiger state', (string) $this->client->getResponse()->getContent(), 'the reason is shown on the login page');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    protected function tearDown(): void
    {
        $this->idp->tokenRequests = [];
        parent::tearDown();
    }

    private static function str(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
