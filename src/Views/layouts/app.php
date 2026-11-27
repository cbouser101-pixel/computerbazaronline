<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$user = $user ?? [];
$departments = $departments ?? [];
$activeNav = $activeNav ?? '';
$pageTitle = $pageTitle ?? 'LeadOps Enterprise';
$nonce = $cspNonce ?? '';

$flashSuccess = (string) ($_SESSION['flash_msg'] ?? '');
$flashError = (string) ($_SESSION['flash_err'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);

$renderNav = static function () use ($e, $user, $departments, $activeNav): string {
    ob_start();
    $isAdmin = RbacPolicy::isAdmin($user);
    ?>
    <div class="menu-title">Executive</div>
    <a href="/" class="nav-item <?= $activeNav === 'index' ? 'active' : '' ?>">Performance Matrices</a>
    <a href="/performance" class="nav-item <?= $activeNav === 'performance' ? 'active' : '' ?>">Full Analytics</a>
    <a href="/departments" class="nav-item <?= $activeNav === 'departments' ? 'active' : '' ?>">Departments Hub</a>

    <div class="menu-title">Operations</div>
    <a href="/contacts" class="nav-item <?= $activeNav === 'contacts' ? 'active' : '' ?>">All Contacts Directory</a>
    <a href="/calls" class="nav-item <?= $activeNav === 'calls' ? 'active' : '' ?>">Call Ledger</a>
    <a href="/campaigns" class="nav-item <?= $activeNav === 'campaigns' ? 'active' : '' ?>">Voice Campaigns</a>
    <a href="/interviews" class="nav-item <?= $activeNav === 'interviews' ? 'active' : '' ?>">Interview Pipeline</a>
    <?php if (RbacPolicy::can($user, 'leads.import')): ?>
        <a href="/upload" class="nav-item <?= $activeNav === 'upload' ? 'active' : '' ?>">CSV Bulk Import</a>
    <?php endif; ?>

    <div class="menu-title">Departments</div>
    <?php foreach ($departments as $dept):
        if (!RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            continue;
        }
        $isActive = $activeNav === ('dept:' . $dept['slug']);
        ?>
        <a href="/department?name=<?= rawurlencode((string) $dept['name']) ?>" class="nav-item <?= $isActive ? 'active' : '' ?>">
            <span><?= $e((string) $dept['name']) ?></span>
            <span class="nav-count"><?= (int) $dept['contact_count'] ?></span>
        </a>
    <?php endforeach; ?>

    <?php if ($isAdmin): ?>
        <div class="menu-title">Administration</div>
        <a href="/department-settings" class="nav-item <?= $activeNav === 'dept_settings' ? 'active' : '' ?>">Calling &amp; Agent Setup</a>
        <a href="/users" class="nav-item <?= $activeNav === 'users' ? 'active' : '' ?>">Users &amp; RBAC</a>
        <a href="/settings" class="nav-item <?= $activeNav === 'settings' ? 'active' : '' ?>">Settings &amp; API Keys</a>
        <a href="/audit-logs" class="nav-item <?= $activeNav === 'audit' ? 'active' : '' ?>">Audit Trail</a>
    <?php endif; ?>
    <?php
    return (string) ob_get_clean();
};
$navHtml = $renderNav();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= $e($csrf) ?>">
    <title><?= $e($pageTitle) ?> - LeadOps Enterprise</title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
    <aside class="sidebar" aria-label="Primary sidebar">
        <a href="/" class="sidebar-brand">
            <div class="brand-icon" aria-hidden="true">L</div>
            <div>
                <div class="brand-text">LeadOps Enterprise</div>
                <div class="brand-sub">v4.0 Production</div>
            </div>
        </a>
        <nav class="sidebar-nav" aria-label="Main navigation">
            <?= $navHtml ?>
        </nav>
        <div class="sidebar-footer">
            <span><?= $e((string) ($user['role'] ?? 'user')) ?></span>
            <span>PHP <?= PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ?></span>
        </div>
    </aside>

    <dialog class="Drawer" id="mobileDrawer" aria-label="Navigation menu">
        <div class="Drawer-scroller">
            <nav class="Drawer-sheet" aria-label="Mobile navigation">
                <div class="Drawer-head">
                    <strong>LeadOps Navigation</strong>
                    <button type="button" id="drawer-close" class="btn btn-secondary btn-sm" aria-label="Close menu" autofocus>Close</button>
                </div>
                <?= $navHtml ?>
            </nav>
        </div>
    </dialog>

    <div class="main-wrapper">
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" id="drawer-open" class="btn btn-secondary btn-sm drawer-open-btn" aria-label="Open navigation menu" aria-expanded="false" aria-controls="mobileDrawer">Menu</button>
                <span class="text-muted">CRM /</span>
                <strong><?= $e($pageTitle) ?></strong>
            </div>
            <div class="topbar-right">
                <a href="/calls" class="btn btn-secondary btn-sm">Call Ledger</a>
                <a href="/campaigns" class="btn btn-primary btn-sm">Voice Campaigns</a>
                <form method="POST" action="/logout" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button type="submit" class="btn btn-secondary btn-sm">Sign out (<?= $e((string) ($user['username'] ?? '')) ?>)</button>
                </form>
            </div>
        </header>

        <main class="content-area">
            <?php if ($flashSuccess !== ''): ?>
                <div class="alert alert-success" role="status">
                    <span><?= $e($flashSuccess) ?></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss-alert aria-label="Dismiss notification">Dismiss</button>
                </div>
            <?php endif; ?>
            <?php if ($flashError !== ''): ?>
                <div class="alert alert-danger" role="alert">
                    <span><?= $e($flashError) ?></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss-alert aria-label="Dismiss alert">Dismiss</button>
                </div>
            <?php endif; ?>

            <?= $content ?? '' ?>
        </main>
    </div>

    <dialog id="confirmActionDialog" class="app-dialog" aria-labelledby="confirmActionTitle">
        <div class="dialog-header">
            <h1 id="confirmActionTitle" class="dialog-title">Confirm Action</h1>
            <button type="button" class="btn btn-secondary btn-sm" data-close-dialog aria-label="Close">Close</button>
        </div>
        <div class="dialog-body">
            <p id="confirmActionMessage">Are you sure you want to proceed?</p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog autofocus>Cancel</button>
            <button type="button" id="confirmActionProceed" class="btn btn-danger">Confirm</button>
        </div>
    </dialog>

    <script defer nonce="<?= $e($nonce) ?>" src="/assets/js/app.js"></script>
</body>
</html>
