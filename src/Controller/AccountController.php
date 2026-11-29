<?php

declare(strict_types=1);

namespace App\Controller;

use App\Audit\AuditLogger;
use App\Form\NewPasswordType;
use App\Repository\AuditLogRepository;
use App\Repository\UserTokenRepository;
use App\Security\PermissionChecker;
use App\Service\DataExportService;
use App\Service\MfaService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/account')]
final class AccountController extends AbstractAppController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'app_account', methods: ['GET', 'POST'])]
    public function index(Request $request, UserPasswordHasherInterface $hasher, UserTokenRepository $tokens): Response
    {
        $user = $this->currentUser();
        $form = $this->createForm(NewPasswordType::class, null, ['require_current' => true]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$hasher->isPasswordValid($user, (string) $form->get('currentPassword')->getData())) {
                $this->addFlash('error', 'Das aktuelle Passwort ist nicht korrekt.');
            } else {
                $user->setPassword($hasher->hashPassword($user, (string) $form->get('plainPassword')->getData()));
                $tokens->invalidateForUser($user);
                $this->em->flush();
                $this->audit->log('auth.password.changed', resourceType: 'user', resourceId: $user->getId()->toRfc4122());
                $this->addFlash('success', 'Ihr Passwort wurde geändert.');

                return $this->redirectToRoute('app_account');
            }
        }

        return $this->render('account/index.html.twig', ['form' => $form, 'user' => $user]);
    }

    #[Route('/mfa', name: 'app_account_mfa', methods: ['GET', 'POST'])]
    public function mfa(Request $request, MfaService $mfa, PermissionChecker $permissions): Response
    {
        $user = $this->currentUser();
        $mandatory = $permissions->isPrivileged($user) || (bool) $user->getTenant()?->isMfaRequiredForAll();

        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'account_mfa');
            $action = (string) $request->request->get('action');
            if ('confirm' === $action) {
                if ($mfa->confirm($user, (string) $request->request->get('code'))) {
                    $this->addFlash('success', 'Die Zwei-Faktor-Anmeldung ist jetzt aktiv.');

                    return $this->redirectToRoute('app_dashboard');
                }
                $this->addFlash('error', 'Der Code ist ungültig. Prüfen Sie die Uhrzeit Ihres Geräts und versuchen Sie es erneut.');
            } elseif ('disable' === $action) {
                if ($mandatory) {
                    $this->addFlash('error', 'Für Ihr Konto ist die Zwei-Faktor-Anmeldung verpflichtend.');
                } elseif (!$user->isMfaEnabled() || !$mfa->verify($user, (string) $request->request->get('code'))) {
                    $this->addFlash('error', 'Zum Deaktivieren ist ein gültiger Code erforderlich.');
                } else {
                    $mfa->reset($user);
                    $this->addFlash('success', 'Die Zwei-Faktor-Anmeldung wurde deaktiviert.');
                }
            }

            return $this->redirectToRoute('app_account_mfa');
        }

        $qr = null;
        if (!$user->isMfaEnabled()) {
            $mfa->beginEnrolment($user);
            $qr = $mfa->qrCodeSvg($user);
        }

        return $this->render('account/mfa.html.twig', [
            'user' => $user,
            'mandatory' => $mandatory,
            'qr' => $qr,
            'secret' => $user->isMfaEnabled() ? null : $user->getPlainTotpSecret(),
        ]);
    }

    #[Route('/export', name: 'app_account_export', methods: ['POST'])]
    public function export(Request $request, DataExportService $export): Response
    {
        $this->requireCsrf($request, 'account_export');
        $user = $this->member();
        $this->audit->log('account.export', resourceType: 'user', resourceId: $user->getId()->toRfc4122());
        $response = new JsonResponse($export->export($user));
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'datenexport-'.date('Y-m-d').'.json'));

        return $response;
    }

    #[Route('/inspections', name: 'app_account_inspections', methods: ['GET'])]
    public function inspections(AuditLogRepository $auditLogs): Response
    {
        $user = $this->member();

        return $this->render('account/inspections.html.twig', [
            'entries' => $auditLogs->findInspectionsOfUser($user->requireTenant()->getId()->toRfc4122(), $user->getId()->toRfc4122()),
        ]);
    }
}
