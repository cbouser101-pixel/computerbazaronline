<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
?>
<div class="page-header">
    <div>
        <h1>User &amp; Role-Based Access Control</h1>
        <p>Manage authenticated team accounts, roles, and department-scoped permissions.</p>
    </div>
</div>

<section class="software-card">
    <h2 class="card-title-clean mb-12">Create Team Account</h2>
    <form method="POST" action="/users/create" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grid-3">
            <div class="field">
                <label for="uUser">Username *</label>
                <input id="uUser" name="username" type="text" class="form-control" required minlength="3" maxlength="80" autocomplete="off" spellcheck="false">
            </div>
            <div class="field">
                <label for="uEmail">Email *</label>
                <input id="uEmail" name="email" type="email" class="form-control" required maxlength="150">
            </div>
            <div class="field">
                <label for="uFull">Full Name *</label>
                <input id="uFull" name="full_name" type="text" class="form-control" required maxlength="120">
            </div>
            <div class="field">
                <label for="uPass">Password (12+ chars) *</label>
                <input id="uPass" name="password" type="password" class="form-control" required minlength="12" autocomplete="new-password">
            </div>
            <div class="field">
                <label for="uRole">Role *</label>
                <select id="uRole" name="role" class="form-control" required>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= $e($r) ?>" <?= $r === 'operator' ? 'selected' : '' ?>><?= $e($r) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="uDept">Department Scope (Optional)</label>
                <select id="uDept" name="department_id" class="form-control">
                    <option value="0">All Departments (Admin/Global)</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int) $d['id'] ?>"><?= $e((string) $d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Create Account</button>
    </form>
</section>

<section class="software-card flush">
    <div class="pagination">
        <strong><?= count($usersList) ?> Accounts</strong>
        <search>
            <form method="GET" action="/users" class="inline-form">
                <input type="search" name="q" value="<?= $e((string) $search) ?>" class="form-control" placeholder="Search users...">
                <button type="submit" class="btn btn-secondary btn-sm">Search</button>
            </form>
        </search>
    </div>

    <div tabindex="0" role="region" aria-labelledby="usersCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="usersCaption" class="visually-hidden">Team accounts</caption>
            <thead>
                <tr>
                    <th>User</th>
                    <th>Role &amp; Scope</th>
                    <th>Last Login (IST)</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($usersList as $u):
                    $uid = (int) $u['id'];
                    ?>
                    <tr>
                        <td data-label="User">
                            <strong><?= $e((string) $u['full_name']) ?></strong> (<?= $e((string) $u['username']) ?>)
                            <div class="text-muted"><?= $e((string) $u['email']) ?></div>
                        </td>
                        <td data-label="Role">
                            <form method="POST" action="/users/update" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="user_id" value="<?= $uid ?>">
                                <select name="role" class="form-control" aria-label="Role">
                                    <?php foreach ($roles as $r): ?>
                                        <option value="<?= $e($r) ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= $e($r) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="department_id" class="form-control" aria-label="Department scope">
                                    <option value="0">All</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?= (int) $d['id'] ?>" <?= (int) $u['department_id'] === (int) $d['id'] ? 'selected' : '' ?>><?= $e((string) $d['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="is_active" class="form-control" aria-label="Active status">
                                    <option value="1" <?= (int) $u['is_active'] === 1 ? 'selected' : '' ?>>Active</option>
                                    <option value="0" <?= (int) $u['is_active'] === 0 ? 'selected' : '' ?>>Disabled</option>
                                </select>
                                <button type="submit" class="btn btn-secondary btn-sm">Update</button>
                            </form>
                        </td>
                        <td data-label="Last Login"><?= $e(Clock::formatUtcToIst($u['last_login_at'] ? (string) $u['last_login_at'] : null)) ?></td>
                        <td data-label="Delete">
                            <?php if ($uid !== (int) $user['id']): ?>
                                <form method="POST" action="/users/delete" class="inline-form" data-confirm="Delete user <?= $e((string) $u['username']) ?>?">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            <?php else: ?>
                                <span class="badge badge-info">Current User</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
