<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\UploadPolicy;
use App\Knowledge\UploadRejectedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadPolicyTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function upload(string $content, string $clientName): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    public function testAcceptsPlainText(): void
    {
        self::assertSame(['extension' => 'txt', 'mime' => 'text/plain'], (new UploadPolicy(1024 * 1024))->validate($this->upload('Hallo Welt', 'notiz.txt')));
    }

    public function testRejectsDisallowedExtension(): void
    {
        $this->expectException(UploadRejectedException::class);
        (new UploadPolicy(1024 * 1024))->validate($this->upload('<?php echo 1;', 'shell.php'));
    }

    public function testRejectsContentNotMatchingExtension(): void
    {
        $this->expectException(UploadRejectedException::class);
        (new UploadPolicy(1024 * 1024))->validate($this->upload("%PDF-1.4\n%âãÏÓ\n1 0 obj\n<<>>\nendobj\n", 'getarnt.txt'));
    }

    public function testRejectsZipDisguisedAsDocx(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $this->files[] = $path;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('payload.exe', 'MZ');
        $zip->close();

        $this->expectException(UploadRejectedException::class);
        (new UploadPolicy(1024 * 1024))->validate(new UploadedFile($path, 'bericht.docx', null, null, true));
    }

    public function testRejectsTooLargeAndEmptyFiles(): void
    {
        $policy = new UploadPolicy(10);
        try {
            $policy->validate($this->upload(str_repeat('a', 11), 'gross.txt'));
            self::fail('too large file accepted');
        } catch (UploadRejectedException) {
        }
        $this->expectException(UploadRejectedException::class);
        $policy->validate($this->upload('', 'leer.txt'));
    }

    #[DataProvider('filenames')]
    public function testSanitizeFilename(string $input, string $expected): void
    {
        self::assertSame($expected, UploadPolicy::sanitizeFilename($input));
    }

    /** @return iterable<array{string, string}> */
    public static function filenames(): iterable
    {
        yield ['../../etc/passwd', 'passwd'];
        yield ['..\\..\\boot.ini', 'boot.ini'];
        yield ['Bericht <2026>.pdf', 'Bericht _2026_.pdf'];
        yield ['...', 'datei'];
        yield ['Übersicht März.docx', 'Übersicht März.docx'];
    }
}
