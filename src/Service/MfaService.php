<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditLogger;
use App\Entity\User;
use App\Security\Crypto\SecretBox;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

/**
 * TOTP enrolment: secret generation (encrypted at rest), QR code rendering and confirmation.
 */
class MfaService
{
    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly SecretBox $secretBox,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Starts (or restarts) enrolment for a user without active MFA. */
    public function beginEnrolment(User $user): void
    {
        if ($user->isMfaEnabled()) {
            throw new \DomainException('MFA ist bereits aktiv.');
        }
        if (null === $user->getPlainTotpSecret()) {
            $secret = $this->totp->generateSecret();
            $user->setTotpSecret($this->secretBox->encrypt($secret), $secret);
            $this->em->flush();
        }
    }

    public function qrCodeSvg(User $user): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd()));

        return $writer->writeString($this->totp->getQRContent($user));
    }

    public function confirm(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if ($user->isMfaEnabled() || !$this->verify($user, $code)) {
            return false;
        }
        $user->setMfaEnabled(true);
        $this->em->flush();
        $this->audit->log('auth.mfa.enrolled', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), tenant: $user->getTenant());

        return true;
    }

    /** Verifies a code against the active secret (used to confirm sensitive self-service actions). */
    public function verify(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        return null !== $user->getPlainTotpSecret() && 1 === preg_match('/^\d{6}$/', $code) && $this->totp->checkCode($user, $code);
    }

    public function reset(User $user): void
    {
        $user->setTotpSecret(null, null);
        $this->em->flush();
        $this->audit->log('auth.mfa.reset', resourceType: 'user', resourceId: $user->getId()->toRfc4122(), tenant: $user->getTenant());
    }
}
