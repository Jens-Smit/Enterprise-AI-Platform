<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Transactional account e-mails (invitation, password reset).
 */
class AccountMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LinkGenerator $links,
        #[Autowire('%env(APP_NAME)%')]
        private readonly string $appName,
    ) {
    }

    public function invitationLink(string $token): string
    {
        return $this->links->absolute('app_invite_accept', ['token' => $token]);
    }

    public function sendInvitation(User $user, string $link, string $invitedBy): void
    {
        $this->mailer->send((new TemplatedEmail())
            ->to(new Address($user->getEmail(), $user->getDisplayName()))
            ->subject(\sprintf('Einladung zu %s', $this->appName))
            ->textTemplate('email/invitation.txt.twig')
            ->context(['user' => $user, 'link' => $link, 'invitedBy' => $invitedBy, 'appName' => $this->appName]));
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $this->mailer->send((new TemplatedEmail())
            ->to(new Address($user->getEmail(), $user->getDisplayName()))
            ->subject(\sprintf('%s: Passwort zurücksetzen', $this->appName))
            ->textTemplate('email/password_reset.txt.twig')
            ->context(['user' => $user, 'link' => $this->links->absolute('app_password_reset', ['token' => $token]), 'appName' => $this->appName]));
    }
}
