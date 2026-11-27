<?php
declare(strict_types=1);

namespace LeadOps\Security;

final class RbacPolicy
{
    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MANAGER = 'manager';
    public const ROLE_OPERATOR = 'operator';
    public const ROLE_VIEWER = 'viewer';

    /** @var list<string> */
    public const ALL_ROLES = [
        self::ROLE_SUPER_ADMIN,
        self::ROLE_ADMIN,
        self::ROLE_MANAGER,
        self::ROLE_OPERATOR,
        self::ROLE_VIEWER,
    ];

    /** @var array<string, list<string>> */
    private const PERMISSIONS = [
        self::ROLE_VIEWER => [
            'dashboard.view',
            'leads.view',
            'calls.view',
            'interviews.view',
            'campaigns.view',
        ],
        self::ROLE_OPERATOR => [
            'dashboard.view',
            'leads.view',
            'leads.create',
            'leads.edit',
            'leads.call',
            'leads.export',
            'calls.view',
            'calls.export',
            'interviews.view',
            'interviews.edit',
            'campaigns.view',
        ],
        self::ROLE_MANAGER => [
            'dashboard.view',
            'leads.view',
            'leads.create',
            'leads.edit',
            'leads.delete',
            'leads.call',
            'leads.import',
            'leads.export',
            'leads.transfer',
            'calls.view',
            'calls.delete',
            'calls.export',
            'interviews.view',
            'interviews.edit',
            'campaigns.view',
            'campaigns.manage',
            'campaigns.launch',
        ],
        self::ROLE_ADMIN => [
            'dashboard.view',
            'leads.view',
            'leads.create',
            'leads.edit',
            'leads.delete',
            'leads.call',
            'leads.import',
            'leads.export',
            'leads.transfer',
            'calls.view',
            'calls.delete',
            'calls.export',
            'interviews.view',
            'interviews.edit',
            'campaigns.view',
            'campaigns.manage',
            'campaigns.launch',
            'departments.configure',
            'users.manage',
            'settings.manage',
            'audit.view',
            'api_keys.manage',
        ],
        self::ROLE_SUPER_ADMIN => ['*'],
    ];

    /**
     * @param array<string, mixed> $user
     */
    public static function can(array $user, string $permission): bool
    {
        $role = (string) ($user['role'] ?? '');
        $perms = self::PERMISSIONS[$role] ?? [];
        if (in_array('*', $perms, true)) {
            return true;
        }
        return in_array($permission, $perms, true);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function canAccessDepartment(array $user, int $departmentId): bool
    {
        $role = (string) ($user['role'] ?? '');
        if (in_array($role, [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN], true)) {
            return true;
        }
        $scopedDept = $user['department_id'] ?? null;
        if ($scopedDept === null || (int) $scopedDept === 0) {
            return true;
        }
        return (int) $scopedDept === $departmentId;
    }

    public static function isAdmin(array $user): bool
    {
        return in_array((string) ($user['role'] ?? ''), [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN], true);
    }
}
