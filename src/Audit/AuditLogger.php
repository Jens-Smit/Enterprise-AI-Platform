<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\AuditOutcome;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Writes append-only, hash-chained audit entries.
 *
 * Each entry stores the hash of its predecessor; any later modification or deletion of a
 * row breaks the chain and is detected by AuditChainVerifier. In addition, a database
 * trigger rejects UPDATE and DELETE on audit_log. Secrets are stripped from the context.
 */
final class AuditLogger
{
    /** Arbitrary constant used as PostgreSQL advisory lock id to serialize chain appends. */
    private const LOCK_ID = 7_340_001;

    private const SENSITIVE_KEY_PATTERN = '/(pass(word)?|secret|api[_-]?key|token|authorization|totp|credential)/i';

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(
        string $action,
        AuditOutcome $outcome = AuditOutcome::Success,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $context = [],
        ?Tenant $tenant = null,
        ?AuditActor $actor = null,
    ): void {
        $user = $this->security->getUser();
        $actor ??= $user instanceof User ? AuditActor::user($user) : AuditActor::system();
        $tenantId = $tenant?->getId()->toRfc4122() ?? ($user instanceof User ? $user->getTenant()?->getId()->toRfc4122() : null);
        $request = $this->requestStack->getMainRequest();

        $row = [
            'tenant_id' => $tenantId,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'actor_label' => null === $actor->label ? null : mb_substr($actor->label, 0, 200),
            'action' => mb_substr($action, 0, 80),
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'outcome' => $outcome->value,
            'context' => json_encode(self::sanitize($context), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            'ip_address' => $request?->getClientIp(),
            'correlation_id' => $request?->attributes->get(CorrelationId::ATTRIBUTE),
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ];

        $this->connection->transactional(static function (Connection $conn) use ($row): void {
            $conn->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK_ID]);
            $prev = $conn->fetchOne('SELECT hash FROM audit_log ORDER BY id DESC LIMIT 1');
            $row['prev_hash'] = \is_string($prev) ? $prev : str_repeat('0', 64);
            $row['hash'] = self::computeHash($row['prev_hash'], $row);
            $conn->insert('audit_log', $row);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function computeHash(string $prevHash, array $row): string
    {
        $fields = ['tenant_id', 'actor_type', 'actor_id', 'actor_label', 'action', 'resource_type', 'resource_id', 'outcome', 'context', 'ip_address', 'correlation_id', 'created_at'];
        $material = $prevHash;
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            $material .= "\x1f".(null === $value ? "\x00" : (string) $value);
        }

        return hash('sha256', $material);
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (\is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $clean[$key] = '[redacted]';
                continue;
            }
            if (\is_array($value)) {
                $clean[$key] = self::sanitize($value);
            } elseif (\is_string($value)) {
                $clean[$key] = mb_substr($value, 0, 1000);
            } elseif (null === $value || \is_scalar($value)) {
                $clean[$key] = $value;
            } elseif ($value instanceof \Stringable) {
                $clean[$key] = mb_substr((string) $value, 0, 1000);
            } else {
                $clean[$key] = get_debug_type($value);
            }
        }

        return $clean;
    }
}
