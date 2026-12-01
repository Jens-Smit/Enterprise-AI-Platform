<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liveness/readiness probes for container orchestration. No authentication, no details.
 */
final class HealthController
{
    #[Route('/health/live', name: 'app_health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok']);
    }

    #[Route('/health/ready', name: 'app_health_ready', methods: ['GET'])]
    public function ready(
        Connection $connection,
        #[Autowire('%app.storage_dir%')] string $storageDir,
    ): JsonResponse {
        $checks = ['database' => false, 'storage' => false];
        try {
            $checks['database'] = 1 === (int) $connection->fetchOne('SELECT 1');
        } catch (\Throwable) {
        }
        $checks['storage'] = is_dir($storageDir) && is_writable($storageDir);
        $ok = !\in_array(false, $checks, true);

        return new JsonResponse(['status' => $ok ? 'ok' : 'unavailable', 'checks' => $checks], $ok ? 200 : 503);
    }
}
