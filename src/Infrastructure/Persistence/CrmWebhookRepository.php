<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;
use PDOException;

final class CrmWebhookRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $eventKey, array $payload): void
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            "INSERT INTO `crm_webhook_outbox` (`event_key`, `payload_json`, `status`, `attempts`, `run_after`, `locked_until`, `last_error`, `created_at`, `updated_at`)
             VALUES (?, ?, 'pending', 0, ?, NULL, '', ?, ?)"
        );
        try {
            $stmt->execute([
                $eventKey,
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $now,
                $now,
                $now,
            ]);
        } catch (PDOException $e) {
            $check = $this->pdo->prepare('SELECT `id` FROM `crm_webhook_outbox` WHERE `event_key` = ? LIMIT 1');
            $check->execute([$eventKey]);
            if (!$check->fetchColumn()) {
                throw $e;
            }
        }
    }

    /**
     * @return list<int>
     */
    public function dueIds(int $limit = 10): array
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `crm_webhook_outbox`
             WHERE (`status` = 'pending' AND `run_after` <= ?)
                OR (`status` = 'sending' AND `locked_until` IS NOT NULL AND `locked_until` < ?)
             ORDER BY `id` ASC LIMIT ?"
        );
        $stmt->bindValue(1, $now);
        $stmt->bindValue(2, $now);
        $stmt->bindValue(3, max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * @return array{id: int, event_key: string, payload_json: string, attempts: int}|null
     */
    public function claim(int $id): ?array
    {
        $now = Clock::utcNow();
        $upd = $this->pdo->prepare(
            "UPDATE `crm_webhook_outbox`
             SET `status` = 'sending', `attempts` = `attempts` + 1, `locked_until` = ?, `updated_at` = ?
             WHERE `id` = ? AND ((`status` = 'pending' AND `run_after` <= ?)
                OR (`status` = 'sending' AND `locked_until` IS NOT NULL AND `locked_until` < ?))"
        );
        $upd->execute([Clock::utcAfterSeconds(30), $now, $id, $now, $now]);
        if ($upd->rowCount() !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT `id`, `event_key`, `payload_json`, `attempts` FROM `crm_webhook_outbox` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function markDelivered(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `crm_webhook_outbox` SET `status` = 'delivered', `locked_until` = NULL, `last_error` = '', `updated_at` = ? WHERE `id` = ?"
        );
        $stmt->execute([Clock::utcNow(), $id]);
    }

    public function markFailed(int $id, int $attempts, string $error): void
    {
        $terminal = $attempts >= 12;
        $delay = min(3600, 30 * (2 ** min(7, max(0, $attempts - 1))));
        $stmt = $this->pdo->prepare(
            'UPDATE `crm_webhook_outbox` SET `status` = ?, `run_after` = ?, `locked_until` = NULL, `last_error` = ?, `updated_at` = ? WHERE `id` = ?'
        );
        $stmt->execute([
            $terminal ? 'failed' : 'pending',
            Clock::utcAfterSeconds($delay),
            substr($error, 0, 1000),
            Clock::utcNow(),
            $id,
        ]);
    }
}
