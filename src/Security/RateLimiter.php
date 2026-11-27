<?php
declare(strict_types=1);

namespace LeadOps\Security;

use LeadOps\Core\Clock;
use PDO;

final class RateLimiter
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function isLoginLocked(string $username, string $ip): ?string
    {
        $key = $this->loginKey($username, $ip);
        $stmt = $this->pdo->prepare('SELECT `locked_until` FROM `login_attempts` WHERE `attempt_key` = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row || empty($row['locked_until'])) {
            return null;
        }
        $now = Clock::utcNow();
        if ((string) $row['locked_until'] > $now) {
            return (string) $row['locked_until'];
        }
        return null;
    }

    /**
     * @return int Remaining seconds if newly locked, else 0.
     */
    public function recordLoginFailure(string $username, string $ip, int $maxAttempts = 5, int $baseLockSec = 300): int
    {
        $key = $this->loginKey($username, $ip);
        $now = Clock::utcNow();

        $stmt = $this->pdo->prepare('SELECT `failures`, `locked_until` FROM `login_attempts` WHERE `attempt_key` = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        $failures = $row ? ((int) $row['failures'] + 1) : 1;
        $lockedUntil = null;
        $lockSeconds = 0;

        if ($failures >= $maxAttempts) {
            $tier = (int) floor(($failures - $maxAttempts) / $maxAttempts);
            $lockSeconds = min(3600, $baseLockSec * (1 << min(3, $tier)));
            $lockedUntil = Clock::utcAfterSeconds($lockSeconds);
        }

        if ($row) {
            $upd = $this->pdo->prepare(
                'UPDATE `login_attempts` SET `failures` = ?, `locked_until` = ?, `last_attempt_at` = ? WHERE `attempt_key` = ?'
            );
            $upd->execute([$failures, $lockedUntil, $now, $key]);
        } else {
            $ins = $this->pdo->prepare(
                'INSERT INTO `login_attempts` (`attempt_key`, `username`, `ip_address`, `failures`, `locked_until`, `last_attempt_at`) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$key, substr($username, 0, 80), substr($ip, 0, 64), $failures, $lockedUntil, $now]);
        }

        return $lockSeconds;
    }

    public function clearLoginFailures(string $username, string $ip): void
    {
        $key = $this->loginKey($username, $ip);
        $stmt = $this->pdo->prepare('DELETE FROM `login_attempts` WHERE `attempt_key` = ?');
        $stmt->execute([$key]);
    }

    public function allowApiHit(string $scope, string $identifier, int $limitPerMinute): bool
    {
        $bucket = hash('sha256', $scope . '|' . $identifier);
        $now = Clock::utcNow();
        $nextExpiry = Clock::utcAfterSeconds(60);

        $stmt = $this->pdo->prepare('SELECT `hit_count`, `window_expires_at` FROM `rate_limit_buckets` WHERE `bucket_key` = ?');
        $stmt->execute([$bucket]);
        $row = $stmt->fetch();

        if (!$row) {
            $ins = $this->pdo->prepare('INSERT INTO `rate_limit_buckets` (`bucket_key`, `hit_count`, `window_expires_at`) VALUES (?, 1, ?)');
            $ins->execute([$bucket, $nextExpiry]);
            return true;
        }

        if ((string) $row['window_expires_at'] <= $now) {
            $upd = $this->pdo->prepare('UPDATE `rate_limit_buckets` SET `hit_count` = 1, `window_expires_at` = ? WHERE `bucket_key` = ?');
            $upd->execute([$nextExpiry, $bucket]);
            return true;
        }

        $count = (int) $row['hit_count'] + 1;
        $upd = $this->pdo->prepare('UPDATE `rate_limit_buckets` SET `hit_count` = ? WHERE `bucket_key` = ?');
        $upd->execute([$count, $bucket]);
        return $count <= $limitPerMinute;
    }

    private function loginKey(string $username, string $ip): string
    {
        return hash('sha256', strtolower(trim($username)) . '|' . trim($ip));
    }
}
