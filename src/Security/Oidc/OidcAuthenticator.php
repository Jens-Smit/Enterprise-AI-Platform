<?php

declare(strict_types=1);

namespace App\Security\Oidc;

use App\Metrics\MetricsRegistry;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Handles the OIDC callback (route app_oidc_check). The authorization flow itself is
 * started by SecurityController::oidcLogin, which stores state, nonce and PKCE verifier
 * in the session. Two-factor authentication is not bypassed: users with a configured
 * TOTP continue through the regular 2FA step of the firewall.
 */
final class OidcAuthenticator extends AbstractAuthenticator
{
    private const SESSION_KEY = 'oidc_flow';

    public function __construct(
        private readonly OidcClient $client,
        private readonly OidcUserLoader $userLoader,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly MetricsRegistry $metrics,
    ) {
    }

    public function supports(Request $request): bool
    {
        return 'app_oidc_check' === $request->attributes->get('_route') && $request->query->has('code');
    }

    public function authenticate(Request $request): Passport
    {
        $flow = $request->getSession()->get(self::SESSION_KEY);
        $request->getSession()->remove(self::SESSION_KEY);
        if (!\is_array($flow) || !isset($flow['state'], $flow['nonce'], $flow['verifier'])) {
            throw new CustomUserMessageAuthenticationException('Die Anmeldung konnte nicht fortgesetzt werden. Bitte erneut versuchen.');
        }
        try {
            $claims = $this->client->exchangeCode(
                (string) $request->query->get('code'),
                $this->urlGenerator->generate('app_oidc_check', [], UrlGeneratorInterface::ABSOLUTE_URL),
                (string) $flow['verifier'],
                (string) $request->query->get('state', ''),
                (string) $flow['state'],
                (string) $flow['nonce'],
            );
        } catch (OidcException $e) {
            throw new CustomUserMessageAuthenticationException($e->getMessage());
        }

        $email = $claims['email'];

        return new SelfValidatingPassport(
            new UserBadge($email, fn () => $this->userLoader->load($email, $claims['name'])),
            [new RememberMeBadge()],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $this->metrics->increment('sso_logins_total', ['result' => 'success']);

        return new RedirectResponse($this->urlGenerator->generate('app_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $this->metrics->increment('sso_logins_total', ['result' => 'failure']);
        $session = $request->getSession();
        if ($session instanceof \Symfony\Component\HttpFoundation\Session\Session) {
            $session->getFlashBag()->add('error', $exception->getMessage() ?: 'Die Anmeldung über SSO ist fehlgeschlagen.');
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login'));
    }
}
