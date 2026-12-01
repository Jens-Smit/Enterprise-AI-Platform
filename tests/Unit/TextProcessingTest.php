<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\TextChunker;
use App\Knowledge\TextExtractor;
use PHPUnit\Framework\TestCase;

final class TextProcessingTest extends TestCase
{
    public function testShortTextIsOneChunk(): void
    {
        self::assertSame(['Ein kurzer Absatz.'], (new TextChunker())->chunk('Ein kurzer Absatz.'));
        self::assertSame([], (new TextChunker())->chunk("  \n\n "));
    }

    public function testLongTextIsSplitWithinLimitAndOverlap(): void
    {
        $paragraphs = [];
        for ($i = 1; $i <= 40; ++$i) {
            $paragraphs[] = "Absatz {$i}: ".str_repeat('Wort ', 30);
        }
        $chunks = (new TextChunker(500, 80))->chunk(implode("\n\n", $paragraphs));

        self::assertGreaterThan(5, \count($chunks));
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(500, mb_strlen($chunk));
            self::assertNotSame('', trim($chunk));
        }
        // Nothing gets lost: every paragraph marker appears in some chunk.
        $all = implode("\n", $chunks);
        for ($i = 1; $i <= 40; ++$i) {
            self::assertStringContainsString("Absatz {$i}:", $all);
        }
    }

    public function testVeryLongWordIsHardSplit(): void
    {
        foreach ((new TextChunker(100, 10))->chunk(str_repeat('x', 1000)) as $chunk) {
            self::assertLessThanOrEqual(100, mb_strlen($chunk));
        }
    }

    public function testHtmlExtractionDropsScriptsAndMarkup(): void
    {
        $text = (new TextExtractor())->extract('<html><head><style>body{}</style><script>alert(1)</script></head><body><h1>Titel</h1><p>Inhalt &amp; mehr</p></body></html>', 'text/html');

        self::assertStringContainsString('Titel', $text);
        self::assertStringContainsString('Inhalt & mehr', $text);
        self::assertStringNotContainsString('alert', $text);
        self::assertStringNotContainsString('<', $text);
    }

    public function testDocxExtraction(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Erster Absatz</w:t></w:r></w:p><w:p><w:r><w:t>Zweiter Absatz</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $text = (new TextExtractor())->extract((string) file_get_contents($file), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        unlink($file);

        self::assertStringContainsString('Erster Absatz', $text);
        self::assertStringContainsString('Zweiter Absatz', $text);
    }

    public function testLatin1IsConvertedAndControlCharsRemoved(): void
    {
        $text = (new TextExtractor())->extract(mb_convert_encoding("Gr\u{00FC}\u{00DF}e\x07 aus K\u{00F6}ln", 'ISO-8859-1', 'UTF-8'), 'text/plain');

        self::assertSame('Grüße aus Köln', $text);
    }

    public function testUnsupportedTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TextExtractor())->extract('MZ', 'application/x-msdownload');
    }
}
