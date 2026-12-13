<?php

declare(strict_types=1);

namespace App\Knowledge;

/**
 * Picks the document storage backend from the APP_STORAGE_DRIVER environment variable
 * ("local", default, or "s3"). Wired as the factory of the DocumentStorageInterface
 * alias so every consumer receives the configured backend.
 */
final class StorageSelector
{
    public function __construct(
        private readonly string $driver,
        private readonly FileStorage $local,
        private readonly S3Storage $s3,
    ) {
    }

    public function select(): DocumentStorageInterface
    {
        return match (strtolower(trim($this->driver))) {
            '', 'local' => $this->local,
            's3' => $this->s3,
            default => throw new \InvalidArgumentException(\sprintf('Unbekannter Wert "%s" für APP_STORAGE_DRIVER (erlaubt: local, s3).', $this->driver)),
        };
    }
}
