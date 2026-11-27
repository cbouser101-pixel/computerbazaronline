<?php
declare(strict_types=1);

namespace LeadOps\Security;

use LeadOps\Core\Clock;
use LeadOps\Core\Config;
use LeadOps\Core\Request;
use PDO;

final class AuthService
{
    private PDO $pdo;
    private Config $securityConfig;
    private RateLimiter $rateLimiter;
    /** @var array<string, mixed>|null */
    private ?array $cachedUser = null;

    public function __construct(PDO $pdo, Config $securityConfig, RateLimiter $rateLimiter)
    {
        $this->pdo = $pdo;
        $this->securityConfig = $securityConfig;
        $this->rateLimiter = $rateLimiter;
    }

    public function startSession(Request $request, string $savePath): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0750, true);
        }
        $isHttps = $request->isHttps();
        $cookieName = $isHttps
            ? (string) $this->securityConfig->get('session.name_https', '__Host-leadops_sid')
            : (string) $this->securityConfig->get('session.name_http', 'leadops_sid');

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.gc_probability', '1');
        @ini_set('session.gc_divisor', '100');
        @ini_set('session.gc_maxlifetime', '43200');
        // Avoid is_writable(): on Windows PHP it can return false for valid ACL directories.
        if (is_dir($savePath)) {
            session_save_path($savePath);
        }

        session_name($cookieName);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        $this->enforceSessionTimeouts();
    }

    private function enforceSessionTimeouts(): void
    {
        if (!isset($_SESSION['auth_user_id'])) {
            return;
        }
        $now = time();
        $idleLimit = (int) $this->securityConfig->get('session.idle_timeout', 1800);
        $absLimit = (int) $this->securityConfig->get('session.absolute_timeout', 43200);
        $lastActive = (int) ($_SESSION['auth_last_active'] ?? $now);
        $startedAt = (int) ($_SESSION['auth_started_at'] ?? $now);

        if (($now - $lastActive) > $idleLimit || ($now - $startedAt) > $absLimit) {
            $this->destroySession();
            return;
        }
        $_SESSION['auth_last_active'] = $now;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function user(): ?array
    {
        if ($this->cachedUser !== null) {
            return $this->cachedUser;
        }
        $uid = (int) ($_SESSION['auth_user_id'] ?? 0);
        if ($uid <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.*, d.name AS department_name FROM `users` u LEFT JOIN `departments` d ON d.id = u.department_id WHERE u.id = ? AND u.is_active = 1 LIMIT 1'
        );
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->destroySession();
            return null;
        }
        $this->cachedUser = $row;
        return $row;
    }

    /**
     * @return array{ok: bool, error: string, user?: array<string, mixed>}
     */
    public function attemptLogin(string $username, string $password, string $ip): array
    {
        $username = trim($username);
        $lockedUntil = $this->rateLimiter->isLoginLocked($username, $ip);
        if ($lockedUntil !== null) {
            return ['ok' => false, 'error' => 'Too many failed attempts. Please wait a few minutes before trying again.'];
        }

        $stmt = $this->pdo->prepare('SELECT * FROM `users` WHERE (`username` = ? OR `email` = ?) LIMIT 1');
        $stmt->execute([$username, $username]);
        $account = $stmt->fetch();

        $hash = $account['password_hash'] ?? '';
        $valid = $account && (int) ($account['is_active'] ?? 0) === 1 && is_string($hash) && password_verify($password, $hash);

        if (!$valid) {
            $max = (int) $this->securityConfig->get('login_rate_limit.max_attempts', 5);
            $base = (int) $this->securityConfig->get('login_rate_limit.base_lock_seconds', 300);
            $lockSec = $this->rateLimiter->recordLoginFailure($username, $ip, $max, $base);
            if ($lockSec > 0) {
                return ['ok' => false, 'error' => 'Too many failed attempts. Account temporarily locked for ' . (int) ceil($lockSec / 60) . ' minutes.'];
            }
            return ['ok' => false, 'error' => 'Invalid username or password.'];
        }

        $this->rateLimiter->clearLoginFailures($username, $ip);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        if (password_needs_rehash($hash, self::preferredHashAlgo())) {
            $newHash = self::hashPassword($password);
            $rehashStmt = $this->pdo->prepare('UPDATE `users` SET `password_hash` = ?, `updated_at` = ? WHERE `id` = ?');
            $rehashStmt->execute([$newHash, Clock::utcNow(), (int) $account['id']]);
        }

        $upd = $this->pdo->prepare('UPDATE `users` SET `last_login_at` = ?, `updated_at` = ? WHERE `id` = ?');
        $upd->execute([Clock::utcNow(), Clock::utcNow(), (int) $account['id']]);

        $_SESSION['auth_user_id'] = (int) $account['id'];
        $_SESSION['auth_started_at'] = time();
        $_SESSION['auth_last_active'] = time();
        CsrfGuard::rotate();
        $this->cachedUser = $account;

        return ['ok' => true, 'error' => '', 'user' => $account];
    }

    public function destroySession(): void
    {
        $this->cachedUser = null;
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'] ?? '/',
                    $params['domain'] ?? '',
                    (bool) ($params['secure'] ?? false),
                    (bool) ($params['httponly'] ?? true)
                );
            }
            @session_destroy();
        }
    }

    public static function preferredHashAlgo(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, self::preferredHashAlgo());
    }

    public function userCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM `users`')->fetchColumn();
    }
}
