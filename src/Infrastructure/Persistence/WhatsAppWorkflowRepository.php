<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Core\Crypto;
use PDO;

final class WhatsAppWorkflowRepository
{
    private PDO $pdo;
    private Crypto $crypto;

    public function __construct(PDO $pdo, Crypto $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $sql = 'SELECT w.*, d.name AS department_name, d.slug AS department_slug
                FROM `whatsapp_workflows` w
                INNER JOIN `departments` d ON d.id = w.department_id
                ORDER BY w.department_id ASC, w.id DESC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveForDepartment(int $departmentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT w.*, d.name AS department_name, d.slug AS department_slug
             FROM `whatsapp_workflows` w
             INNER JOIN `departments` d ON d.id = w.department_id
             WHERE w.department_id = ? AND w.is_active = 1 AND d.enabled = 1
             ORDER BY w.id ASC'
        );
        $stmt->execute([$departmentId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT w.*, d.name AS department_name, d.slug AS department_slug
             FROM `whatsapp_workflows` w
             INNER JOIN `departments` d ON d.id = w.department_id
             WHERE w.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data, ?int $createdBy): int
    {
        $now = Clock::utcNow();
        $authType = (string) ($data['auth_type'] ?? 'none');
        $rawSecret = (string) ($data['auth_secret'] ?? '');
        $encryptedSecret = ($authType !== 'none' && $rawSecret !== '') ? $this->crypto->encrypt($rawSecret) : '';

        $stmt = $this->pdo->prepare(
            'INSERT INTO `whatsapp_workflows`
             (`department_id`, `lead_type_filter`, `name`, `webhook_url`, `http_method`, `auth_type`,
              `auth_header_name`, `auth_secret_encrypted`, `template_name`, `template_language`,
              `is_active`, `sent_count`, `last_triggered_at`, `last_status`, `last_error`,
              `created_by`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $data['department_id'],
            trim((string) ($data['lead_type_filter'] ?? '')),
            (string) $data['name'],
            (string) $data['webhook_url'],
            strtoupper((string) ($data['http_method'] ?? 'POST')) === 'GET' ? 'GET' : 'POST',
            $authType,
            (string) ($data['auth_header_name'] ?? 'Authorization'),
            $encryptedSecret,
            trim((string) ($data['template_name'] ?? '')),
            trim((string) ($data['template_language'] ?? 'en')) ?: 'en',
            !empty($data['is_active']) ? 1 : 0,
            'idle',
            '',
            $createdBy,
            $now,
            $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return;
        }
        $authType = (string) ($data['auth_type'] ?? 'none');
        $rawSecret = (string) ($data['auth_secret'] ?? '');
        if ($authType === 'none') {
            $encryptedSecret = '';
        } elseif ($rawSecret !== '') {
            $encryptedSecret = $this->crypto->encrypt($rawSecret);
        } else {
            $encryptedSecret = (string) ($existing['auth_secret_encrypted'] ?? '');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE `whatsapp_workflows`
             SET `department_id` = ?, `lead_type_filter` = ?, `name` = ?, `webhook_url` = ?,
                 `http_method` = ?, `auth_type` = ?, `auth_header_name` = ?, `auth_secret_encrypted` = ?,
                 `template_name` = ?, `template_language` = ?, `is_active` = ?, `updated_at` = ?
             WHERE `id` = ?'
        );
        $stmt->execute([
            (int) $data['department_id'],
            trim((string) ($data['lead_type_filter'] ?? '')),
            (string) $data['name'],
            (string) $data['webhook_url'],
            strtoupper((string) ($data['http_method'] ?? 'POST')) === 'GET' ? 'GET' : 'POST',
            $authType,
            (string) ($data['auth_header_name'] ?? 'Authorization'),
            $encryptedSecret,
            trim((string) ($data['template_name'] ?? '')),
            trim((string) ($data['template_language'] ?? 'en')) ?: 'en',
            !empty($data['is_active']) ? 1 : 0,
            Clock::utcNow(),
            $id,
        ]);
    }

    public function toggleActive(int $id, bool $active): void
    {
        $stmt = $this->pdo->prepare('UPDATE `whatsapp_workflows` SET `is_active` = ?, `updated_at` = ? WHERE `id` = ?');
        $stmt->execute([$active ? 1 : 0, Clock::utcNow(), $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `whatsapp_workflows` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $workflow
     */
    public function decryptSecret(array $workflow): string
    {
        $stored = (string) ($workflow['auth_secret_encrypted'] ?? '');
        if ($stored === '') {
            return '';
        }
        try {
            return $this->crypto->decrypt($stored);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function wasAlreadySent(int $workflowId, int $leadId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `whatsapp_dispatch_logs` WHERE `workflow_id` = ? AND `lead_id` = ? AND `is_test` = 0 AND `status` = 'sent' LIMIT 1"
        );
        $stmt->execute([$workflowId, $leadId]);
        return (bool) $stmt->fetchColumn();
    }

    public function recordDispatch(
        int $workflowId,
        ?int $leadId,
        ?int $departmentId,
        string $phoneE164,
        string $templateName,
        bool $ok,
        int $httpCode,
        string $responseBody,
        string $errorMessage,
        bool $isTest
    ): void {
        $now = Clock::utcNow();
        $status = $ok ? 'sent' : 'failed';

        $ins = $this->pdo->prepare(
            'INSERT INTO `whatsapp_dispatch_logs`
             (`workflow_id`, `lead_id`, `department_id`, `phone_e164`, `template_name`, `status`,
              `http_code`, `response_body`, `error_message`, `is_test`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $workflowId,
            $leadId,
            $departmentId,
            $phoneE164,
            $templateName,
            $status,
            $httpCode,
            mb_substr($responseBody, 0, 1000),
            mb_substr($errorMessage, 0, 500),
            $isTest ? 1 : 0,
            $now,
        ]);

        if (!$isTest) {
            $upd = $this->pdo->prepare(
                'UPDATE `whatsapp_workflows`
                 SET `sent_count` = `sent_count` + ?, `last_triggered_at` = ?, `last_status` = ?, `last_error` = ?, `updated_at` = ?
                 WHERE `id` = ?'
            );
            $upd->execute([
                $ok ? 1 : 0,
                $now,
                $status,
                mb_substr($errorMessage, 0, 500),
                $now,
                $workflowId,
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentLogs(int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));
        $sql = "SELECT l.*, w.name AS workflow_name, d.name AS department_name
                FROM `whatsapp_dispatch_logs` l
                INNER JOIN `whatsapp_workflows` w ON w.id = l.workflow_id
                LEFT JOIN `departments` d ON d.id = l.department_id
                ORDER BY l.id DESC
                LIMIT {$limit}";
        return $this->pdo->query($sql)->fetchAll();
    }
}
