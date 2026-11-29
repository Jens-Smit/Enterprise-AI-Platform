<?php

declare(strict_types=1);

namespace App\Knowledge;

/**
 * Splits text into overlapping chunks along paragraph and sentence boundaries.
 */
class TextChunker
{
    public function __construct(private readonly int $maxChars = 1500, private readonly int $overlap = 200)
    {
        if ($this->overlap >= $this->maxChars) {
            throw new \InvalidArgumentException('Overlap must be smaller than the chunk size.');
        }
    }

    /**
     * @return list<string>
     */
    public function chunk(string $text): array
    {
        $text = trim($text);
        if ('' === $text) {
            return [];
        }
        $units = [];
        foreach (preg_split("/\n{2,}/", $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ('' === $paragraph) {
                continue;
            }
            if (mb_strlen($paragraph) <= $this->maxChars) {
                $units[] = $paragraph;
                continue;
            }
            foreach ($this->splitLong($paragraph) as $piece) {
                $units[] = $piece;
            }
        }

        $chunks = [];
        $current = '';
        foreach ($units as $unit) {
            $candidate = '' === $current ? $unit : $current."\n\n".$unit;
            if (mb_strlen($candidate) <= $this->maxChars) {
                $current = $candidate;
                continue;
            }
            $chunks[] = $current;
            $tail = $this->tail($current);
            $current = '' !== $tail && mb_strlen($tail."\n\n".$unit) <= $this->maxChars ? $tail."\n\n".$unit : $unit;
        }
        if ('' !== $current) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function splitLong(string $paragraph): array
    {
        $sentences = preg_split('/(?<=[.!?…])\s+/u', $paragraph) ?: [$paragraph];
        $pieces = [];
        $current = '';
        foreach ($sentences as $sentence) {
            while (mb_strlen($sentence) > $this->maxChars) {
                if ('' !== $current) {
                    $pieces[] = $current;
                    $current = '';
                }
                $pieces[] = mb_substr($sentence, 0, $this->maxChars);
                $sentence = mb_substr($sentence, $this->maxChars - $this->overlap);
            }
            $candidate = '' === $current ? $sentence : $current.' '.$sentence;
            if (mb_strlen($candidate) > $this->maxChars) {
                $pieces[] = $current;
                $current = $sentence;
            } else {
                $current = $candidate;
            }
        }
        if ('' !== $current) {
            $pieces[] = $current;
        }

        return $pieces;
    }

    private function tail(string $chunk): string
    {
        if (mb_strlen($chunk) <= $this->overlap) {
            return '';
        }
        $tail = mb_substr($chunk, -$this->overlap);
        // Start the overlap at a word boundary.
        $space = mb_strpos($tail, ' ');

        return false === $space ? $tail : trim(mb_substr($tail, $space + 1));
    }
}
