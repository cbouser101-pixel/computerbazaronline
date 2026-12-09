<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Core\Crypto;
use PDO;

final class SettingsRepository
{
    private PDO $pdo;
    private Crypto $crypto;

    public function __construct(PDO $pdo, Crypto $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    public function get(string $key, string $default = ''): string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT `setting_value`, `is_encrypted` FROM `system_settings` WHERE `setting_key` = ? LIMIT 1');
            $stmt->execute([$key]);
            $row = $stmt->fetch();
        } catch (\Throwable $e) {
            return $default;
        }
        if (!$row) {
            return $default;
        }
        $val = (string) $row['setting_value'];
        if ((int) $row['is_encrypted'] === 1 && $val !== '') {
            try {
                return $this->crypto->decrypt($val);
            } catch (\Throwable $e) {
                return $default;
            }
        }
        return $val;
    }

    public function set(string $key, string $value, bool $encrypt = false, ?int $userId = null): void
    {
        $stored = ($encrypt && $value !== '') ? $this->crypto->encrypt($value) : $value;
        $isEnc = ($encrypt && $value !== '') ? 1 : 0;
        $now = Clock::utcNow();

        $exists = $this->pdo->prepare('SELECT 1 FROM `system_settings` WHERE `setting_key` = ?');
        $exists->execute([$key]);
        if ($exists->fetchColumn()) {
            $upd = $this->pdo->prepare('UPDATE `system_settings` SET `setting_value` = ?, `is_encrypted` = ?, `updated_by` = ?, `updated_at` = ? WHERE `setting_key` = ?');
            $upd->execute([$stored, $isEnc, $userId, $now, $key]);
        } else {
            $ins = $this->pdo->prepare('INSERT INTO `system_settings` (`setting_key`, `setting_value`, `is_encrypted`, `updated_by`, `updated_at`) VALUES (?, ?, ?, ?, ?)');
            $ins->execute([$key, $stored, $isEnc, $userId, $now]);
        }
    }

    public static function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len === 0) {
            return 'Not configured';
        }
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($secret, 0, 4) . str_repeat('•', 8) . substr($secret, -4);
    }
}
