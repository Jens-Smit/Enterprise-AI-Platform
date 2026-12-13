<?php

declare(strict_types=1);

namespace App\Controller;

use App\Metrics\MetricsRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Prometheus scrape endpoint. Access requires the bearer token from METRICS_TOKEN;
 * without a configured token the endpoint answers 404 so unconfigured deployments
 * expose nothing. The token is compared in constant time.
 */
final class MetricsController
{
    public function __construct(
        private readonly MetricsRegistry $registry,
        #[Autowire('%env(default:app.metrics_token_empty:METRICS_TOKEN)%')]
        private readonly string $token,
    ) {
    }

    #[Route('/metrics', name: 'app_metrics', methods: ['GET'])]
    public function metrics(Request $request): Response
    {
        if ('' === trim($this->token)) {
            throw new NotFoundHttpException();
        }
        $presented = (string) $request->headers->get('Authorization');
        $expected = 'Bearer '.trim($this->token);
        if (!hash_equals($expected, $presented)) {
            return new Response('Invalid metrics token.', 401, ['Content-Type' => 'text/plain']);
        }

        return new Response($this->registry->renderPrometheus(), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }
}
