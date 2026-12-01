<?php

declare(strict_types=1);

namespace App\Knowledge;

use Smalot\PdfParser\Parser as PdfParser;

/**
 * Extracts plain text from supported document formats.
 */
class TextExtractor
{
    private const MAX_XML_BYTES = 50 * 1024 * 1024;

    public function extract(string $content, string $mime): string
    {
        $text = match ($mime) {
            'text/plain', 'text/markdown', 'text/csv' => $this->toUtf8($content),
            'text/html' => $this->fromHtml($this->toUtf8($content)),
            'application/pdf' => $this->fromPdf($content),
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => $this->fromZipXml($content, 'word/document.xml', 'docx'),
            'application/vnd.oasis.opendocument.text' => $this->fromZipXml($content, 'content.xml', 'odt'),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported document type "%s".', $mime)),
        };

        return $this->normalize($text);
    }

    public function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Remove control characters except tab and newline.
        $text = (string) preg_replace('/[^\P{C}\t\n]+/u', '', $text);
        $text = (string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = (string) preg_replace("/ *\n */", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    private function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        return (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    private function fromHtml(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/section|/article)\b[^>]*>#i', "\n", $html);

        return html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }

    private function fromPdf(string $content): string
    {
        try {
            $document = (new PdfParser())->parseContent($content);

            return $document->getText();
        } catch (\Throwable $e) {
            throw new \RuntimeException('PDF konnte nicht gelesen werden: '.$e->getMessage(), 0, $e);
        }
    }

    private function fromZipXml(string $content, string $entry, string $format): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'eap');
        if (false === $tmp) {
            throw new \RuntimeException('Temporary file could not be created.');
        }
        try {
            file_put_contents($tmp, $content);
            $zip = new \ZipArchive();
            if (true !== $zip->open($tmp, \ZipArchive::RDONLY)) {
                throw new \RuntimeException(strtoupper($format).'-Datei konnte nicht geöffnet werden.');
            }
            $stat = $zip->statName($entry);
            if (false === $stat || $stat['size'] > self::MAX_XML_BYTES) {
                $zip->close();
                throw new \RuntimeException(strtoupper($format).'-Datei enthält keinen lesbaren Text.');
            }
            $xml = $zip->getFromName($entry);
            $zip->close();
            if (false === $xml) {
                throw new \RuntimeException(strtoupper($format).'-Inhalt konnte nicht gelesen werden.');
            }
        } finally {
            @unlink($tmp);
        }

        $dom = new \DOMDocument();
        // No network access, no entity substitution (XXE safe); huge documents rejected above.
        if (!$dom->loadXML($xml, \LIBXML_NONET | \LIBXML_COMPACT)) {
            throw new \RuntimeException(strtoupper($format).'-XML ist ungültig.');
        }

        return 'docx' === $format ? $this->docxText($dom) : $this->odtText($dom);
    }

    private function docxText(\DOMDocument $dom): string
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $paragraphs = [];
        foreach ($xpath->query('//w:body//w:p') ?: [] as $p) {
            if (!$p instanceof \DOMElement) {
                continue;
            }
            $line = '';
            foreach ($xpath->query('.//w:t|.//w:tab|.//w:br', $p) ?: [] as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                $line .= match ($node->localName) {
                    'tab' => "\t",
                    'br' => "\n",
                    default => $node->textContent,
                };
            }
            $paragraphs[] = $line;
        }

        return implode("\n", $paragraphs);
    }

    private function odtText(\DOMDocument $dom): string
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
        $paragraphs = [];
        foreach ($xpath->query('//text:p|//text:h') ?: [] as $p) {
            if (!$p instanceof \DOMElement) {
                continue;
            }
            $paragraphs[] = $p->textContent;
        }

        return implode("\n", $paragraphs);
    }
}
