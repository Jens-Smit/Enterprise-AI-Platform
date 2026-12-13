<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Entity\Tenant;
use Symfony\Component\Uid\Uuid;

/**
 * Local-volume implementation of {@see DocumentStorageInterface}. Stores uploaded files
 * outside the web root. Paths are generated, never taken from user input, and every read
 * is confined to the storage directory (no path traversal).
 */
class FileStorage implements DocumentStorageInterface
{
    public function __construct(private readonly string $storageDir)
    {
    }

    /**
     * @return array{path: string, sha256: string, size: int}
     */
    public function store(Tenant $tenant, string $sourceFile): array
    {
        $relative = $tenant->getId()->toRfc4122().'/'.Uuid::v4()->toRfc4122().'.bin';
        $target = $this->absolute($relative);
        $dir = \dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Storage directory could not be created.');
        }
        if (!copy($sourceFile, $target)) {
            throw new \RuntimeException('File could not be stored.');
        }
        chmod($target, 0o640);

        return ['path' => $relative, 'sha256' => (string) hash_file('sha256', $target), 'size' => (int) filesize($target)];
    }

    public function absolute(string $relative): string
    {
        if (!preg_match('#^[0-9a-f-]{36}/[0-9a-f-]{36}\.bin$#', $relative)) {
            throw new \InvalidArgumentException('Invalid storage path.');
        }

        return rtrim($this->storageDir, '/').'/'.$relative;
    }

    public function read(string $relative): string
    {
        $content = file_get_contents($this->absolute($relative));
        if (false === $content) {
            throw new \RuntimeException('Stored file is missing.');
        }

        return $content;
    }

    public function delete(string $relative): void
    {
        $path = $this->absolute($relative);
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function isHealthy(): bool
    {
        return is_dir($this->storageDir) && is_writable($this->storageDir);
    }
}
