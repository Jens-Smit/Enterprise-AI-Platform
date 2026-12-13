<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\PiiDetector;
use PHPUnit\Framework\TestCase;

/**
 * Structural personal-data pre-screening: counts per category, checksum-validated
 * IBAN/credit card, and never the matched values.
 */
final class PiiDetectorTest extends TestCase
{
    private PiiDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new PiiDetector();
    }

    public function testDetectsCommonGermanPersonalData(): void
    {
        $text = "Kontakt: max.mustermann@example.org, Tel: +49 30 12345678.\nIBAN: DE44 5001 0517 5407 3249 31.\nKarte: 4111 1111 1111 1111.";

        $findings = $this->detector->detect($text);

        $byCategory = array_column($findings, 'count', 'category');
        self::assertSame(1, $byCategory['email']);
        self::assertSame(1, $byCategory['iban']);
        self::assertSame(1, $byCategory['credit_card']);
        self::assertSame(1, $byCategory['phone']);
    }

    public function testRejectsChecksumInvalidNumbers(): void
    {
        $findings = $this->detector->detect('Karte: 1234567812345678.');

        self::assertSame([], $findings, 'a Luhn-invalid number must not be flagged as credit card');

        $findings = $this->detector->detect('IBAN: DE00 5001 0517 5407 3249 31.');
        $categories = array_column($findings, 'category');

        self::assertNotContains('iban', $categories, 'a mod-97-invalid IBAN must not be flagged');
    }

    public function testCountsMultipleOccurrencesPerCategory(): void
    {
        $findings = $this->detector->detect('a@example.com und b@example.com und c@example.com');

        self::assertSame([['category' => 'email', 'count' => 3]], $findings);
    }

    public function testReturnsNoFindingsForOrdinaryBusinessText(): void
    {
        $findings = $this->detector->detect("Urlaubsanspruch: 30 Tage pro Jahr. Die Kantine öffnet um 11:30 Uhr.");

        self::assertSame([], $findings);
    }

    public function testEmptyTextHasNoFindings(): void
    {
        self::assertSame([], $this->detector->detect('   '));
    }
}
