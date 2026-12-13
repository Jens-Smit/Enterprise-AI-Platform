<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Entity\Tenant;

/**
 * Backend-neutral storage for uploaded document files. Implementations must never derive
 * a physical location from user input; keys are always "<tenant-uuid>/<random-uuid>.bin".
 */
interface DocumentStorageInterface
{
    /**
     * Persists the file at $sourceFile and returns its storage key and integrity data.
     *
     * @return array{path: string, sha256: string, size: int}
     */
    public function store(Tenant $tenant, string $sourceFile): array;

    /**
     * @throws \RuntimeException when the stored file is missing or unreadable
     */
    public function read(string $relative): string;

    /**
     * Removes the stored file; a missing file is not an error.
     */
    public function delete(string $relative): void;

    /**
     * Cheap availability check for the readiness probe. Never throws: an unconfigured
     * or unreachable backend simply reports false.
     */
    public function isHealthy(): bool;
}
