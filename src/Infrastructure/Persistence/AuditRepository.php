<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;

final class AuditRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function log(
        ?int $userId,
        string $username,
        string $action,
        string $entityType = '',
        string $entityId = '',
        array $metadata = [],
        string $ipAddress = ''
    ): void {
        $json = $metadata !== []
            ? (string) json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO `audit_logs` (`user_id`, `username`, `action`, `entity_type`, `entity_id`, `metadata_json`, `ip_address`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($username !== '' ? $username : 'system', 0, 80),
            substr($action, 0, 80),
            substr($entityType, 0, 50),
            substr($entityId, 0, 64),
            $json,
            substr($ipAddress, 0, 64),
            Clock::utcNow(),
        ]);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(string $actionFilter = '', int $page = 1, int $perPage = 30): array
    {
        $where = '';
        $params = [];
        if ($actionFilter !== '') {
            $where = 'WHERE `action` = ?';
            $params[] = $actionFilter;
        }
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM `audit_logs` $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare("SELECT * FROM `audit_logs` $where ORDER BY `id` DESC LIMIT ? OFFSET ?");
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * @return list<string>
     */
    public function distinctActions(): array
    {
        return $this->pdo->query('SELECT DISTINCT `action` FROM `audit_logs` ORDER BY `action` ASC')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }
}
