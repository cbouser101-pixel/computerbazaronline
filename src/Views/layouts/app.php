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
$assetRoot = dirname(__DIR__, 3) . '/public/assets';
$cssVersion = (string) (@filemtime($assetRoot . '/css/app.css') ?: '1');
$jsVersion = (string) (@filemtime($assetRoot . '/js/app.js') ?: '1');

$flashSuccess = (string) ($_SESSION['flash_msg'] ?? '');
$flashError = (string) ($_SESSION['flash_err'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);

$renderNav = static function () use ($e, $user, $departments, $activeNav): string {
    ob_start();
    $isAdmin = RbacPolicy::isAdmin($user);
    ?>
    <div class="menu-title">Executive</div>
    <a href="/" class="nav-item <?= $activeNav === 'index' ? 'active' : '' ?>">Performance Matrices</a>
    <?php if (RbacPolicy::can($user, 'campaigns.view')): ?>
        <a href="/campaigns" class="nav-item <?= $activeNav === 'campaigns' ? 'active' : '' ?>">Campaigns</a>
    <?php endif; ?>

    <div class="menu-title">Departments</div>
    <?php foreach ($departments as $dept):
        if (!RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            continue;
        }
        $dName = (string) $dept['name'];
        if (in_array(strtolower($dName), ['complaints', 'accounts'], true)) {
            continue;
        }
        $displayNavName = strcasecmp($dName, 'Feedback') === 0
            ? 'Feedback & Complaints'
            : (strcasecmp($dName, 'Field Payment') === 0 ? 'Failed Payment' : $dName);
        $isActive = $activeNav === ('dept:' . $dept['slug']);
        if ($dName === 'Parcel') {
            foreach (['On the Way' => 'Parcel On the Way', 'Hold' => 'Parcel Hold'] as $parcelType => $parcelLabel): ?>
                <a href="/department?name=Parcel&amp;sub_type=<?= rawurlencode($parcelType) ?>" class="nav-item <?= $activeNav === ('dept:' . $dept['slug'] . ':' . $parcelType) ? 'active' : '' ?>"><span><?= $e($parcelLabel) ?></span></a>
            <?php endforeach;
            continue;
        }
        ?>
        <a href="/department?name=<?= rawurlencode($dName) ?>" class="nav-item <?= $isActive ? 'active' : '' ?>">
            <span><?= $e($displayNavName) ?></span>
        </a>
    <?php endforeach; ?>

    <?php if ($isAdmin): ?>
        <div class="menu-title">Administration</div>
        <a href="/integrations" class="nav-item <?= $activeNav === 'integrations' ? 'active' : '' ?>">CRM Integrations &amp; API</a>
        <a href="/department-settings" class="nav-item <?= $activeNav === 'dept_settings' ? 'active' : '' ?>">Calling &amp; Agent Setup</a>
        <a href="/users" class="nav-item <?= $activeNav === 'users' ? 'active' : '' ?>">Users &amp; RBAC</a>
        <a href="/settings" class="nav-item <?= $activeNav === 'settings' ? 'active' : '' ?>">Settings &amp; API Keys</a>
        <a href="/audit-logs" class="nav-item <?= $activeNav === 'audit' ? 'active' : '' ?>">Audit Trail</a>
        <a href="/database" class="nav-item <?= $activeNav === 'database' ? 'active' : '' ?>">Database Console</a>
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
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= rawurlencode($cssVersion) ?>">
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
                <a href="/" class="btn btn-secondary btn-sm">Performance Matrices</a>
                <a href="/department?name=HR+Calling" class="btn btn-primary btn-sm">HR Calling</a>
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

    <script defer nonce="<?= $e($nonce) ?>" src="/assets/js/app.js?v=<?= rawurlencode($jsVersion) ?>"></script>
</body>
</html>
