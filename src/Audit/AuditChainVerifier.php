<?php

declare(strict_types=1);

namespace App\Audit;

use Doctrine\DBAL\Connection;

/**
 * Recomputes the hash chain over the complete audit log.
 */
final class AuditChainVerifier
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{valid: bool, checked: int, brokenAtId: string|null, reason: string|null}
     *
     * @phpstan-impure
     */
    public function verify(int $batchSize = 1000): array
    {
        $prev = str_repeat('0', 64);
        $lastId = 0;
        $checked = 0;
        do {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT id, tenant_id, actor_type, actor_id, actor_label, action, resource_type, resource_id, outcome,
                        context::text AS context, ip_address, correlation_id, to_char(created_at, 'YYYY-MM-DD HH24:MI:SS') AS created_at,
                        prev_hash, hash
                   FROM audit_log WHERE id > ? ORDER BY id ASC LIMIT ?",
                [$lastId, $batchSize],
            );
            foreach ($rows as $row) {
                ++$checked;
                if ($row['prev_hash'] !== $prev) {
                    return ['valid' => false, 'checked' => $checked, 'brokenAtId' => (string) $row['id'], 'reason' => 'Verkettung unterbrochen (Eintrag gelöscht oder eingefügt).'];
                }
                if (AuditLogger::computeHash($prev, $row) !== $row['hash']) {
                    return ['valid' => false, 'checked' => $checked, 'brokenAtId' => (string) $row['id'], 'reason' => 'Inhalt verändert (Hash stimmt nicht).'];
                }
                $prev = (string) $row['hash'];
                $lastId = (int) $row['id'];
            }
        } while (\count($rows) === $batchSize);

        return ['valid' => true, 'checked' => $checked, 'brokenAtId' => null, 'reason' => null];
    }
}
