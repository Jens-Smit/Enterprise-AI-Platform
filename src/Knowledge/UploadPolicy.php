<?php

declare(strict_types=1);

namespace App\Knowledge;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Allow-list based upload validation: extension AND detected content type must match.
 */
class UploadPolicy
{
    /** extension => accepted MIME types (as detected by libmagic) */
    public const ALLOWED = [
        'txt' => ['text/plain'],
        'md' => ['text/plain', 'text/markdown', 'text/x-markdown'],
        'csv' => ['text/plain', 'text/csv', 'application/csv'],
        'html' => ['text/html', 'text/plain'],
        'htm' => ['text/html', 'text/plain'],
        'pdf' => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
    ];

    public function __construct(private readonly int $uploadMaxBytes)
    {
    }

    /**
     * @return array{extension: string, mime: string}
     *
     * @throws UploadRejectedException
     */
    public function validate(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new UploadRejectedException('Der Upload ist fehlgeschlagen: '.$file->getErrorMessage());
        }
        $size = (int) $file->getSize();
        if ($size <= 0) {
            throw new UploadRejectedException('Die Datei ist leer.');
        }
        if ($size > $this->uploadMaxBytes) {
            throw new UploadRejectedException(\sprintf('Die Datei ist zu groß (max. %d MB).', intdiv($this->uploadMaxBytes, 1024 * 1024)));
        }
        $extension = strtolower(pathinfo($file->getClientOriginalName(), \PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$extension])) {
            throw new UploadRejectedException('Dateityp nicht erlaubt. Erlaubt: '.implode(', ', array_keys(self::ALLOWED)).'.');
        }
        $mime = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($file->getPathname());
        if (!\in_array($mime, self::ALLOWED[$extension], true)) {
            throw new UploadRejectedException(\sprintf('Der Dateiinhalt (%s) passt nicht zur Endung .%s.', $mime, $extension));
        }
        if (\in_array($extension, ['docx', 'odt'], true)) {
            $this->assertOfficeContainer($file->getPathname(), $extension);
        }

        return ['extension' => $extension, 'mime' => $this->canonicalMime($extension, $mime)];
    }

    public static function sanitizeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $name);
        $name = trim($name, ". \t");

        return '' === $name ? 'datei' : mb_substr($name, 0, 200);
    }

    private function assertOfficeContainer(string $path, string $extension): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            throw new UploadRejectedException('Die Office-Datei ist beschädigt.');
        }
        $entry = 'docx' === $extension ? 'word/document.xml' : 'content.xml';
        $stat = $zip->statName($entry);
        $zip->close();
        if (false === $stat) {
            throw new UploadRejectedException('Die Datei ist kein gültiges '.strtoupper($extension).'-Dokument.');
        }
        if ($stat['size'] > 50 * 1024 * 1024) {
            throw new UploadRejectedException('Das Dokument ist entpackt zu groß.');
        }
    }

    private function canonicalMime(string $extension, string $detected): string
    {
        return match ($extension) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'md' => 'text/markdown',
            'csv' => 'text/csv',
            'html', 'htm' => 'text/html',
            default => $detected,
        };
    }
}
