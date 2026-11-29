<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Entity\UserToken;
use App\Tests\Support\Fixtures;

/**
 * Authentication: login with mandatory MFA, brute-force protection, password reset without
 * account enumeration, session invalidation on deactivation, privilege escalation guard.
 */
final class SecurityTest extends FunctionalTestCase
{
    private function login(User $user, string $password = Fixtures::PASSWORD): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Anmelden')->form(['email' => $user->getEmail(), 'password' => $password]));
    }

    public function testLoginRequiresTotpWhenEnabled(): void
    {
        $secret = $this->fx->enableMfa($this->fx->admin);
        $this->login($this->fx->admin);
        $this->client->followRedirect();
        self::assertResponseRedirects('/2fa');

        // Without the second factor nothing is accessible.
        $this->client->request('GET', '/admin/users');
        self::assertResponseRedirects('/2fa');

        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['_auth_code' => '000000' === Fixtures::totpCode($secret) ? '111111' : '000000']));
        $this->client->request('GET', '/admin/users');
        self::assertResponseRedirects('/2fa');

        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['_auth_code' => Fixtures::totpCode($secret)]));
        $this->client->request('GET', '/admin/users');
        $this->assertStatus(200);
    }

    public function testPrivilegedUsersMustEnrolMfaBeforeUsingTheApp(): void
    {
        $this->login($this->fx->admin);
        $this->client->request('GET', '/admin/users');
        self::assertResponseRedirects('/account/mfa');
    }

    public function testTotpAttemptsAreThrottled(): void
    {
        $this->fx->enableMfa($this->fx->admin);
        $this->login($this->fx->admin);
        $statuses = [];
        for ($i = 0; $i < 7; ++$i) {
            $this->client->request('POST', '/2fa_check', ['_auth_code' => '12345'.$i]);
            $statuses[] = $this->client->getResponse()->getStatusCode();
        }
        self::assertContains(429, $statuses);
    }

    public function testWrongPasswordAndInactiveAccountsAreRejected(): void
    {
        $user = $this->fx->user('Ina', $this->fx->root);
        $this->login($user, 'falsches-passwort');
        $this->client->followRedirect();
        self::assertSelectorExists('.flash-error, .form-error, [role=alert]');
        $this->client->request('GET', '/chat');
        self::assertResponseRedirects('/login');

        // (entity is detached after the requests above, so update directly)
        $this->em()->getConnection()->executeStatement('UPDATE app_user SET active = false WHERE id = ?', [$user->getId()->toRfc4122()]);
        $this->login($user);
        $this->client->request('GET', '/chat');
        self::assertResponseRedirects('/login');
    }

    public function testDeactivationEndsExistingSessions(): void
    {
        $user = $this->fx->user('Dora', $this->fx->root);
        $this->login($user);
        $this->client->request('GET', '/chat');
        $this->assertStatus(200);

        $this->em()->getConnection()->executeStatement('UPDATE app_user SET active = false WHERE id = ?', [$user->getId()->toRfc4122()]);
        $this->client->request('GET', '/chat');
        self::assertResponseRedirects('/login');
    }

    public function testPasswordResetDoesNotRevealAccountsAndTokenIsSingleUse(): void
    {
        $user = $this->fx->user('Paul', $this->fx->root);

        $crawler = $this->client->request('GET', '/password/forgot');
        $this->client->submit($crawler->selectButton('Link anfordern')->form(['email' => 'niemand@unbekannt.test']));
        $unknown = $this->client->followRedirect()->filter('.flash-success')->text();
        self::assertEmailCount(0);

        $crawler = $this->client->request('GET', '/password/forgot');
        $this->client->submit($crawler->selectButton('Link anfordern')->form(['email' => $user->getEmail()]));
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);
        $known = $this->client->followRedirect()->filter('.flash-success')->text();
        self::assertSame($unknown, $known);

        $token = preg_match('#/password/reset/([0-9a-f.]+)#', (string) $email->getTextBody(), $m) ? $m[1] : self::fail('No reset link in e-mail.');

        $crawler = $this->client->request('GET', '/password/reset/'.$token);
        $this->assertStatus(200);
        $this->client->submit($crawler->selectButton('Passwort speichern')->form([
            'new_password[plainPassword][first]' => 'Ganz-Neues-Passwort-77!',
            'new_password[plainPassword][second]' => 'Ganz-Neues-Passwort-77!',
        ]));
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/password/reset/'.$token);
        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 410, 302]);

        $reloaded = $this->em()->find(User::class, $user->getId());
        self::assertNotNull($reloaded);
        $this->login($reloaded, 'Ganz-Neues-Passwort-77!');
        $this->client->request('GET', '/chat');
        $this->assertStatus(200);
    }

    public function testTokensAreStoredHashed(): void
    {
        $user = $this->fx->user('Tom', $this->fx->root);
        $token = $this->fx->service(\App\Service\UserTokenService::class)->issue($user, UserToken::PURPOSE_RESET, new \DateInterval('PT1H'));
        $secret = explode('.', $token, 2)[1] ?? self::fail('Unexpected token format.');

        $stored = (string) $this->em()->getConnection()->fetchOne('SELECT string_agg(t::text, \'|\') FROM user_token t WHERE user_id = ?', [$user->getId()->toRfc4122()]);
        self::assertStringNotContainsString($secret, $stored);
    }

    public function testStateChangingRequestsRequireCsrfToken(): void
    {
        $user = $this->fx->user('Cora', $this->fx->root);
        $agent = $this->fx->publish($this->fx->agent('A', $this->fx->provider()['chat']));
        $this->loginAs($user);
        $this->client->request('POST', '/chat/start/'.$agent->getId(), ['_token' => 'gefälscht']);
        $this->assertStatus(403);
    }

    public function testDepartmentLeadCannotEscalatePrivileges(): void
    {
        $lead = $this->fx->user('Lisa', $this->fx->root, ['Abteilungsleitung']);
        $this->loginAs($lead);
        foreach (['/admin/roles', '/admin/roles/new', '/admin/users/new', '/admin/providers', '/admin/settings'] as $url) {
            $this->client->request('GET', $url);
            $this->assertStatus(403);
        }

        $guard = $this->fx->service(\App\Security\RoleAssignmentGuard::class);
        self::assertFalse($guard->canAssign($lead, $this->fx->roles['Unternehmensadministrator']));
        self::assertTrue($guard->canAssign($this->fx->admin, $this->fx->roles['Unternehmensadministrator']));
    }

    public function testSecurityHeadersAreSet(): void
    {
        $this->client->request('GET', '/login');
        $headers = $this->client->getResponse()->headers;
        self::assertStringContainsString("default-src 'self'", (string) $headers->get('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertNotNull($headers->get('Referrer-Policy'));
    }

    public function testLogoutRequiresTheTokenFromTheLogoutLink(): void
    {
        $user = $this->fx->user('Lisa', $this->fx->root);
        $this->loginAs($user);

        // A foreign page cannot log the user out (no CSRF token).
        $this->client->request('GET', '/logout');
        $this->client->request('GET', '/chat');
        $this->assertStatus(200);

        $crawler = $this->client->request('GET', '/chat');
        $this->client->click($crawler->selectLink('Abmelden')->link());
        $this->client->request('GET', '/chat');
        self::assertResponseRedirects('/login');
    }
}
