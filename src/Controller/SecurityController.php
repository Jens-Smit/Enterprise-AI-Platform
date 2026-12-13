<?php

declare(strict_types=1);

namespace App\Controller;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Entity\UserToken;
use App\Enum\AuditOutcome;
use App\Form\NewPasswordType;
use App\Repository\UserRepository;
use App\Repository\UserTokenRepository;
use App\Service\AccountMailer;
use App\Security\Oidc\OidcClient;
use App\Service\UserTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractAppController
{
    public function __construct(
        private readonly UserTokenService $tokens,
        private readonly UserTokenRepository $tokenRepository,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly OidcClient $oidc,
    ) {
    }

    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if (null !== $this->getUser() && $this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'oidcEnabled' => $this->oidc->isEnabled(),
        ]);
    }

    /**
     * Starts the OIDC authorization code flow (PKCE): state, nonce and code verifier
     * are stored in the session and consumed by the OidcAuthenticator callback.
     */
    #[Route('/login/oidc', name: 'app_oidc_login', methods: ['GET'])]
    public function oidcLogin(Request $request): Response
    {
        if (!$this->oidc->isEnabled()) {
            throw $this->createNotFoundException();
        }
        $redirectUri = $this->generateUrl('app_oidc_check', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $authorization = $this->oidc->buildAuthorizationRequest($redirectUri);
        $request->getSession()->set('oidc_flow', [
            'state' => $authorization['state'],
            'nonce' => $authorization['nonce'],
            'verifier' => $authorization['codeVerifier'],
        ]);

        return $this->redirect($authorization['location']);
    }

    #[Route('/login/oidc/check', name: 'app_oidc_check', methods: ['GET'])]
    public function oidcCheck(): never
    {
        throw new \LogicException('Handled by the OidcAuthenticator.');
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET', 'POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the logout listener of the firewall.');
    }

    #[Route('/password/forgot', name: 'app_password_forgot', methods: ['GET', 'POST'])]
    public function forgot(
        Request $request,
        UserRepository $users,
        AccountMailer $mailer,
        LoggerInterface $logger,
        #[Autowire(service: 'limiter.password_reset')] RateLimiterFactory $passwordResetLimiter,
    ): Response {
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'password_forgot');
            $email = mb_strtolower(trim((string) $request->request->get('email')));
            $limit = $passwordResetLimiter->create(hash('sha256', $email.'|'.$request->getClientIp()))->consume();
            $user = filter_var($email, \FILTER_VALIDATE_EMAIL) ? $users->findOneByEmail($email) : null;

            if ($limit->isAccepted() && null !== $user && $user->isActive()) {
                $token = $this->tokens->issue($user, UserToken::PURPOSE_RESET, new \DateInterval('PT1H'));
                try {
                    $mailer->sendPasswordReset($user, $token);
                    $this->audit->log('auth.password_reset.requested', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), tenant: $user->getTenant(), actor: AuditActor::anonymous('Passwort-vergessen-Formular'));
                } catch (\Throwable $e) {
                    $logger->error('Password reset mail could not be sent.', ['exception' => $e]);
                }
            }
            // Identical answer whether or not the account exists (no user enumeration).
            $this->addFlash('success', 'Falls ein aktives Konto zu dieser Adresse existiert, wurde eine E-Mail mit einem Link zum Zurücksetzen versendet. Der Link ist eine Stunde gültig.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/forgot.html.twig');
    }

    #[Route('/password/reset/{token}', name: 'app_password_reset', methods: ['GET', 'POST'])]
    public function reset(Request $request, string $token): Response
    {
        return $this->handleTokenPassword($request, $token, UserToken::PURPOSE_RESET, 'security/reset.html.twig', 'auth.password_reset.completed');
    }

    #[Route('/password/invite/{token}', name: 'app_invite_accept', methods: ['GET', 'POST'])]
    public function acceptInvite(Request $request, string $token): Response
    {
        return $this->handleTokenPassword($request, $token, UserToken::PURPOSE_INVITE, 'security/invite.html.twig', 'auth.invite.accepted');
    }

    private function handleTokenPassword(Request $request, string $token, string $purpose, string $template, string $auditAction): Response
    {
        $userToken = $this->tokens->find($token, $purpose);
        if (null === $userToken || !$userToken->getUser()->isActive()) {
            $this->addFlash('error', 'Der Link ist ungültig oder abgelaufen. Bitte fordern Sie einen neuen an.');

            return $this->redirectToRoute('app_login');
        }
        $user = $userToken->getUser();
        $form = $this->createForm(NewPasswordType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->applyPassword($user, (string) $form->get('plainPassword')->getData());
            $this->tokens->consume($userToken);
            $this->tokenRepository->invalidateForUser($user);
            $this->audit->log($auditAction, AuditOutcome::Success, 'user', $user->getId()->toRfc4122(), tenant: $user->getTenant(), actor: AuditActor::user($user));
            $this->addFlash('success', 'Ihr Passwort wurde gesetzt. Sie können sich jetzt anmelden.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render($template, ['form' => $form, 'user' => $user]);
    }

    private function applyPassword(User $user, string $plain): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $plain));
        $this->em->flush();
    }
}
