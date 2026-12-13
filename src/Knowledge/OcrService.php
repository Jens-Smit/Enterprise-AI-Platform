<?php

declare(strict_types=1);

namespace App\Knowledge;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Text recognition for scanned PDFs without a text layer (previously a documented
 * limitation). The PDF is rasterized with pdftoppm (poppler-utils) and each page is
 * read with tesseract; both binaries are called with fixed arguments and a timeout,
 * their output is never interpreted, and the whole run happens in the platform process
 * (no shell, no user-controlled arguments beyond the configured language).
 *
 * OCR is best-effort: if it is disabled or the binaries are missing, the document is
 * indexed exactly as before and the missing text layer is reported as an indexing
 * error by the caller.
 */
final class OcrService
{
    public function __construct(
        #[Autowire('%app.ocr_enabled%')]
        private readonly bool $enabled,
        #[Autowire('%app.ocr_pdftoppm_bin%')]
        private readonly string $pdftoppmBin,
        #[Autowire('%app.ocr_tesseract_bin%')]
        private readonly string $tesseractBin,
        #[Autowire('%app.ocr_language%')]
        private readonly string $language,
        #[Autowire('%app.ocr_max_pages%')]
        private readonly int $maxPages,
        #[Autowire('%app.ocr_dpi%')]
        private readonly int $dpi,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return array{text: string, pages: int}|null null when OCR is unavailable (disabled, binaries missing, rasterizing failed)
     */
    public function recognizePdf(string $pdfContent): ?array
    {
        if (!$this->enabled || !$this->binaryAvailable($this->pdftoppmBin) || !$this->binaryAvailable($this->tesseractBin)) {
            return null;
        }
        $dir = sys_get_temp_dir().'/eap-ocr-'.bin2hex(random_bytes(8));
        if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
            return null;
        }
        $pdf = $dir.'/in.pdf';
        if (false === file_put_contents($pdf, $pdfContent)) {
            return null;
        }
        try {
            $rasterize = new Process([$this->pdftoppmBin, '-r', (string) $this->dpi, '-png', '-f', '1', '-l', (string) $this->maxPages, $pdf, $dir.'/page']);
            $rasterize->setTimeout(120);
            $rasterize->run();
            if (!$rasterize->isSuccessful()) {
                return null;
            }
            $pages = glob($dir.'/page-*.png') ?: [];
            sort($pages, \SORT_NATURAL);
            if ([] === $pages) {
                return null;
            }
            $text = '';
            foreach ($pages as $page) {
                $tesseract = new Process([$this->tesseractBin, $page, 'stdout', '-l', $this->language, '--psm', '3']);
                $tesseract->setTimeout(120);
                $tesseract->run();
                if (!$tesseract->isSuccessful()) {
                    continue;
                }
                $text .= "\n".$tesseract->getOutput();
            }

            return ['text' => trim($text), 'pages' => \count($pages)];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function binaryAvailable(string $binary): bool
    {
        if (str_contains($binary, '/')) {
            return is_executable($binary);
        }
        $probe = new Process(['which', $binary]);
        $probe->run();

        return $probe->isSuccessful();
    }
}
