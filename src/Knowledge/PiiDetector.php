<?php

declare(strict_types=1);

namespace App\Knowledge;

/**
 * Pattern-based pre-screening of extracted document text for personal data
 * (previously a documented limitation: no automatic detection at all).
 *
 * Findings are counts per category — never the matched values — so no personal
 * data enters the audit log, metrics or the database through this detector.
 * The assessment stays with humans: the knowledge base classification and the
 * document-level review remain the actual controls; this detector only makes
 * the risk visible early.
 *
 * Categories: email, iban (also validates the German mod-97 style check),
 * credit_card (Luhn validated, so sequential "1234567812345678" does not match),
 * phone (German formats), social insurance / tax numbers (German formats),
 * ip_address. Purely structural: no semantic detection, no images, no OCR text
 * beyond what was extracted.
 */
final class PiiDetector
{
    private const PATTERNS = [
        'email' => '/[a-z0-9!#$%&\'*+\\/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&\'*+\\/=?^_`{|}~-]+)*@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+/i',
        'iban' => '/\b[A-Z]{2}[0-9]{2}(?:[ ]?[A-Z0-9]{4}){2,7}(?:[ ]?[A-Z0-9]{1,4})?\b/',
        'credit_card' => '/\b(?:[0-9][ -]?){13,19}\b/',
        'phone' => '/(?:\+49|0049|0)[ \-\/]?[2-9][0-9]{1,5}(?:[ \-\/]?[0-9]{3,}){2,}/',
        'social_insurance_number' => '/\b[0-9]{2}[ ]?[0-9]{6}[ ]?[A-Z][ ]?[0-9]{3}\b/',
        'tax_number' => '/\b[0-9]{2}\/[0-9]{3}\/[0-9]{5}\b/',
        'ip_address' => '/\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b/',
    ];

    private const MAX_TEXT_BYTES = 4 * 1024 * 1024;

    /**
     * @return list<array{category: string, count: int}> sorted by category; only categories with at least one match
     */
    public function detect(string $text): array
    {
        if ('' === trim($text)) {
            return [];
        }
        // Very large texts are truncated for screening only; the findings are a hint, not a proof.
        if (\strlen($text) > self::MAX_TEXT_BYTES) {
            $text = substr($text, 0, self::MAX_TEXT_BYTES);
        }
        // IBAN and credit card numbers are detected first and their spans are removed
        // before the (looser) phone scan runs — otherwise every digit-heavy bank
        // reference would also count as a phone number.
        $findings = [];
        foreach (['iban', 'credit_card'] as $category) {
            preg_match_all(self::PATTERNS[$category], $text, $matches, \PREG_OFFSET_CAPTURE);
            $count = 0;
            foreach ($matches[0] as $match) {
                if ($this->plausible($category, $match[0])) {
                    ++$count;
                } else {
                    continue;
                }
                $text = substr($text, 0, $match[1]).str_repeat(' ', \strlen($match[0])).substr($text, $match[1] + \strlen($match[0]));
            }
            if ($count > 0) {
                $findings[] = ['category' => $category, 'count' => $count];
            }
        }
        foreach (self::PATTERNS as $category => $pattern) {
            if (\in_array($category, ['iban', 'credit_card'], true)) {
                continue;
            }
            preg_match_all($pattern, $text, $matches);
            if ([] !== $matches[0]) {
                $findings[] = ['category' => $category, 'count' => \count($matches[0])];
            }
        }

        return $findings;
    }

    /**
     * Category-specific plausibility checks (checksums where they exist).
     */
    private function plausible(string $category, string $match): bool
    {
        $digits = (string) preg_replace('/\D/', '', $match);
        if ('' === $digits) {
            return false;
        }
        if ('credit_card' === $category) {
            return $this->luhn($digits);
        }
        if ('iban' === $category) {
            return $this->ibanChecksum(str_replace(' ', '', $match));
        }

        return true;
    }

    /**
     * @param non-empty-string $digits 13-19 digits
     */
    private function luhn(string $digits): bool
    {
        if (\strlen($digits) < 13 || \strlen($digits) > 19) {
            return false;
        }
        $sum = 0;
        $double = false;
        for ($i = \strlen($digits) - 1; $i >= 0; --$i) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }

        return 0 === $sum % 10;
    }

    /**
     * mod-97 check as required by ISO 13616 (rearranged: country code + check digits moved to the end).
     */
    private function ibanChecksum(string $iban): bool
    {
        if (\strlen($iban) < 15 || \strlen($iban) > 34 || !preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/', $iban)) {
            return false;
        }
        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($rearranged) as $char) {
            $numeric .= ctype_digit($char) ? $char : (string) (\ord($char) - 55);
        }

        return 1 === self::mod97($numeric);
    }

    /**
     * Modulo 97 on arbitrarily long digit strings (ISO 13616), without bcmath.
     */
    private static function mod97(string $digits): int
    {
        $remainder = 0;
        foreach (str_split($digits, 9) as $chunk) {
            $remainder = (int) ((int) ($remainder.$chunk) % 97);
        }

        return $remainder;
    }
}
