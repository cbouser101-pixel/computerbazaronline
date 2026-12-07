<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;

final class ApiKeyRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @param list<string> $scopes
     * @return array{id: int, raw_key: string, prefix: string}
     */
    public function create(string $label, ?int $departmentId, string $defaultSource, array $scopes, int $rateLimitPerMin, ?int $createdBy): array
    {
        $rawKey = 'lo_live_' . bin2hex(random_bytes(24));
        $prefix = substr($rawKey, 0, 14);
        $hash = hash('sha256', $rawKey);
        $now = Clock::utcNow();

        $stmt = $this->pdo->prepare(
            'INSERT INTO `api_keys` (`label`, `key_prefix`, `key_hash`, `department_id`, `default_source`, `scopes_json`, `rate_limit_per_min`, `is_active`, `created_by`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
        );
        $stmt->execute([
            $label,
            $prefix,
            $hash,
            $departmentId,
            $defaultSource,
            json_encode(array_values($scopes)),
            max(10, min(5000, $rateLimitPerMin)),
            $createdBy,
            $now,
        ]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'raw_key' => $rawKey,
            'prefix' => $prefix,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function verify(string $rawKey, string $requiredScope = 'leads:ingest'): ?array
    {
        $rawKey = trim($rawKey);
        if ($rawKey === '') {
            return null;
        }
        $hash = hash('sha256', $rawKey);
        $stmt = $this->pdo->prepare(
            'SELECT k.*, d.name AS department_name, d.slug AS department_slug FROM `api_keys` k LEFT JOIN `departments` d ON d.id = k.department_id WHERE k.key_hash = ? AND k.is_active = 1 AND k.revoked_at IS NULL LIMIT 1'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $scopes = json_decode((string) $row['scopes_json'], true);
        if (!is_array($scopes) || (!in_array($requiredScope, $scopes, true) && !in_array('*', $scopes, true))) {
            return null;
        }
        $upd = $this->pdo->prepare('UPDATE `api_keys` SET `last_used_at` = ? WHERE `id` = ?');
        $upd->execute([Clock::utcNow(), (int) $row['id']]);
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        return $this->pdo->query(
            'SELECT k.id, k.label, k.key_prefix, k.department_id, k.default_source, k.scopes_json, k.rate_limit_per_min, k.is_active, k.last_used_at, k.created_at, k.revoked_at, d.name AS department_name, d.slug AS department_slug
             FROM `api_keys` k LEFT JOIN `departments` d ON d.id = k.department_id ORDER BY k.id DESC'
        )->fetchAll();
    }

    public function revoke(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE `api_keys` SET `is_active` = 0, `revoked_at` = ? WHERE `id` = ?');
        $stmt->execute([Clock::utcNow(), $id]);
    }
}
