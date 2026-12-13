<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Security\CspNonce;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Presentation helpers: dates in the tenant's time zone and compact numbers.
 */
final class AppExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly CspNonce $cspNonce,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('csp_nonce', $this->cspNonce->get(...))];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('dt', $this->formatDate(...)),
            new TwigFilter('tokens', $this->formatTokens(...)),
            new TwigFilter('filesize', $this->formatSize(...)),
            new TwigFilter('pii_category', self::piiCategoryLabel(...)),
        ];
    }

    public function formatDate(?\DateTimeInterface $date, string $format = 'd.m.Y H:i'): string
    {
        if (null === $date) {
            return '–';
        }
        $user = $this->security->getUser();
        $tz = $user instanceof User && null !== $user->getTenant() ? $user->getTenant()->getTimezone() : 'Europe/Berlin';
        try {
            $zone = new \DateTimeZone($tz);
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }

        return \DateTimeImmutable::createFromInterface($date)->setTimezone($zone)->format($format);
    }

    public function formatTokens(int|float|null $value): string
    {
        $value = (float) ($value ?? 0);
        if ($value >= 1_000_000) {
            return number_format($value / 1_000_000, 2, ',', '.').' Mio.';
        }

        return number_format($value, 0, ',', '.');
    }

    public function formatSize(?int $bytes): string
    {
        if (null === $bytes) {
            return '–';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $size = (float) $bytes;
        while ($size >= 1024 && $i < \count($units) - 1) {
            $size /= 1024;
            ++$i;
        }

        return number_format($size, 0 === $i ? 0 : 1, ',', '.').' '.$units[$i];
    }

    /**
     * German labels for the PII screening categories shown in the document view.
     */
    public static function piiCategoryLabel(string $category): string
    {
        return match ($category) {
            'email' => 'E-Mail-Adresse',
            'iban' => 'IBAN',
            'credit_card' => 'Kreditkartennummer',
            'phone' => 'Telefonnummer',
            'social_insurance_number' => 'Sozialversicherungsnummer',
            'tax_number' => 'Steuernummer',
            'ip_address' => 'IP-Adresse',
            default => $category,
        };
    }
}
