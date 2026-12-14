<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\OcrService;
use PHPUnit\Framework\TestCase;

/**
 * OCR pipeline with stub binaries: the exact tesseract/pdftoppm calls are verified
 * against scripts that mimic the real tools, so the test does not depend on installed
 * OCR packages. Availability detection and the disabled/unavailable cases are covered
 * with bogus paths.
 */
final class OcrServiceTest extends TestCase
{
    private string $binDir;

    protected function setUp(): void
    {
        $this->binDir = sys_get_temp_dir().'/eap-ocr-test-'.bin2hex(random_bytes(4));
        mkdir($this->binDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->binDir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->binDir);
    }

    public function testRecognizesTextThroughStubBinaries(): void
    {
        $this->writeStub('pdftoppm.sh', <<<'SH'
            #!/bin/sh
            # args: -r DPI -png -f 1 -l MAX in.pdf outprefix
            echo "rasterized ${2}dpi" > "${9%/*}/page-1.png"
            echo "rasterized ${2}dpi" > "${9%/*}/page-2.png"
            SH);
        $this->writeStub('tesseract.sh', <<<'SH'
            #!/bin/sh
            echo "OCR-Text von Seite $(basename "$1") Sprache $4"
            SH);
        $service = new OcrService(true, $this->binDir.'/pdftoppm.sh', $this->binDir.'/tesseract.sh', 'deu+eng', 25, 200);

        $result = $service->recognizePdf('%PDF-1.4 stub');

        self::assertNotNull($result);
        self::assertSame(2, $result['pages']);
        self::assertStringContainsString('OCR-Text von Seite page-1.png', $result['text']);
        self::assertStringContainsString('Sprache deu+eng', $result['text']);
    }

    public function testReturnsNullWhenDisabled(): void
    {
        $service = new OcrService(false, 'pdftoppm', 'tesseract', 'deu', 25, 200);

        self::assertNull($service->recognizePdf('%PDF-1.4 stub'));
        self::assertFalse($service->isEnabled());
    }

    public function testReturnsNullWhenBinariesAreMissing(): void
    {
        $service = new OcrService(true, $this->binDir.'/missing-pdftoppm', $this->binDir.'/missing-tesseract', 'deu', 25, 200);

        self::assertNull($service->recognizePdf('%PDF-1.4 stub'));
    }

    public function testReturnsNullWhenRasterizingFails(): void
    {
        $this->writeStub('pdftoppm.sh', "#!/bin/sh\nexit 1\n");
        $this->writeStub('tesseract.sh', "#!/bin/sh\necho text\n");
        $service = new OcrService(true, $this->binDir.'/pdftoppm.sh', $this->binDir.'/tesseract.sh', 'deu', 25, 200);

        self::assertNull($service->recognizePdf('%PDF-1.4 stub'));
    }

    private function writeStub(string $name, string $script): void
    {
        $path = $this->binDir.'/'.$name;
        file_put_contents($path, $script);
        chmod($path, 0o700);
    }
}
