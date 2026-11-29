<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds absolute links for e-mails from the configured DEFAULT_URI instead of the
 * request's Host header (prevents host-header poisoning of reset/invite links).
 */
final class LinkGenerator
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $baseUri,
    ) {
    }

    /**
     * @param array<string, string> $parameters
     */
    public function absolute(string $route, array $parameters = []): string
    {
        $path = $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
        $base = rtrim($this->baseUri, '/');
        $basePath = parse_url($base, \PHP_URL_PATH);
        // The router already prefixes the base path when running behind a sub-directory.
        if (\is_string($basePath) && '' !== $basePath && str_starts_with($path, $basePath.'/')) {
            $path = substr($path, \strlen($basePath));
        }

        return $base.$path;
    }
}
