<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Audit\AuditLogger;
use App\Controller\Admin\AuditController;
use PHPUnit\Framework\TestCase;

final class AuditHashTest extends TestCase
{
    /** @return array<string, string|null> */
    private static function row(): array
    {
        return ['tenant_id' => null, 'actor_type' => 'user', 'actor_id' => '1', 'actor_label' => 'a@b.de', 'action' => 'login', 'resource_type' => null, 'resource_id' => null, 'outcome' => 'success', 'context' => '{}', 'ip_address' => '127.0.0.1', 'correlation_id' => null, 'created_at' => '2026-01-01 10:00:00'];
    }

    public function testHashDependsOnEveryFieldAndPredecessor(): void
    {
        $prev = str_repeat('0', 64);
        $hash = AuditLogger::computeHash($prev, self::row());

        self::assertSame($hash, AuditLogger::computeHash($prev, self::row()));
        self::assertNotSame($hash, AuditLogger::computeHash(str_repeat('1', 64), self::row()));
        foreach (array_keys(self::row()) as $field) {
            $changed = self::row();
            $changed[$field] = null === $changed[$field] ? 'x' : $changed[$field].'x';
            self::assertNotSame($hash, AuditLogger::computeHash($prev, $changed), $field.' must be covered by the hash');
        }
        // null and empty string must not collide
        $empty = self::row();
        $empty['resource_type'] = '';
        self::assertNotSame($hash, AuditLogger::computeHash($prev, $empty));
    }

    public function testSecretsAreRedactedFromContext(): void
    {
        $clean = AuditLogger::sanitize(['apiKey' => 'sk-123', 'nested' => ['password' => 'x', 'token' => 'y', 'name' => 'ok'], 'long' => str_repeat('a', 5000), 'obj' => new \stdClass()]);

        self::assertSame('[redacted]', $clean['apiKey']);
        self::assertSame('[redacted]', $clean['nested']['password']);
        self::assertSame('[redacted]', $clean['nested']['token']);
        self::assertSame('ok', $clean['nested']['name']);
        self::assertSame(1000, mb_strlen($clean['long']));
        self::assertSame('stdClass', $clean['obj']);
    }

    public function testCsvExportNeutralisesFormulas(): void
    {
        self::assertSame("'=HYPERLINK(\"x\")", AuditController::csvSafe('=HYPERLINK("x")'));
        self::assertSame("'+1", AuditController::csvSafe('+1'));
        self::assertSame("'@SUM(A1)", AuditController::csvSafe('@SUM(A1)'));
        self::assertSame('normal', AuditController::csvSafe('normal'));
    }
}
