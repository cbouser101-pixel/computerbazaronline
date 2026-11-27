<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Security\AuthService;
use LeadOps\Security\RbacPolicy;
use PDO;

final class UserRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(string $search = ''): array
    {
        if ($search !== '') {
            $term = '%' . $search . '%';
            $stmt = $this->pdo->prepare(
                'SELECT u.id, u.username, u.email, u.full_name, u.role, u.department_id, u.is_active, u.last_login_at, u.created_at, d.name AS department_name
                 FROM `users` u LEFT JOIN `departments` d ON d.id = u.department_id
                 WHERE u.username LIKE ? OR u.email LIKE ? OR u.full_name LIKE ?
                 ORDER BY u.id DESC'
            );
            $stmt->execute([$term, $term, $term]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query(
            'SELECT u.id, u.username, u.email, u.full_name, u.role, u.department_id, u.is_active, u.last_login_at, u.created_at, d.name AS department_name
             FROM `users` u LEFT JOIN `departments` d ON d.id = u.department_id
             ORDER BY u.id DESC'
        )->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `users` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(
        string $username,
        string $email,
        string $fullName,
        string $plainPassword,
        string $role,
        ?int $departmentId,
        bool $isActive = true
    ): int {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            'INSERT INTO `users` (`username`, `email`, `full_name`, `password_hash`, `role`, `department_id`, `is_active`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $username,
            $email,
            $fullName,
            AuthService::hashPassword($plainPassword),
            $role,
            $departmentId,
            $isActive ? 1 : 0,
            $now,
            $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateStatusAndRole(int $id, string $role, ?int $departmentId, bool $isActive): void
    {
        $stmt = $this->pdo->prepare('UPDATE `users` SET `role` = ?, `department_id` = ?, `is_active` = ?, `updated_at` = ? WHERE `id` = ?');
        $stmt->execute([$role, $departmentId, $isActive ? 1 : 0, Clock::utcNow(), $id]);
    }

    public function updatePassword(int $id, string $newPlainPassword): void
    {
        $stmt = $this->pdo->prepare('UPDATE `users` SET `password_hash` = ?, `updated_at` = ? WHERE `id` = ?');
        $stmt->execute([AuthService::hashPassword($newPlainPassword), Clock::utcNow(), $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `users` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    public function seedInitialAdmin(string $username, string $password): bool
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM `users`')->fetchColumn();
        if ($count > 0) {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9_.@-]{3,80}$/', $username) || strlen($password) < 12) {
            return false;
        }
        $email = str_contains($username, '@') ? $username : ($username . '@leadops.local');
        $this->create($username, $email, 'System Administrator', $password, RbacPolicy::ROLE_SUPER_ADMIN, null, true);
        return true;
    }
}
