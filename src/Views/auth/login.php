<?php
declare(strict_types=1);

use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$nonce = $cspNonce ?? '';
$assetRoot = dirname(__DIR__, 3) . '/public/assets';
$cssVersion = (string) (@filemtime($assetRoot . '/css/app.css') ?: '1');
$jsVersion = (string) (@filemtime($assetRoot . '/js/app.js') ?: '1');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in - <?= $e($appName ?? 'LeadOps Enterprise') ?></title>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= rawurlencode($cssVersion) ?>">
</head>
<body>
    <main class="login-shell">
        <section class="login-card" aria-labelledby="loginHeading">
            <div class="flex-gap mb-12">
                <div class="brand-icon" aria-hidden="true">L</div>
                <div>
                    <strong class="brand-text"><?= $e($appName ?? 'LeadOps Enterprise') ?></strong>
                    <div class="brand-sub">Secure CRM &amp; Voice Operations</div>
                </div>
            </div>

            <h1 id="loginHeading">Sign in</h1>
            <p class="text-muted mb-12">Enter your dashboard credentials to continue.</p>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger" role="alert"><?= $e((string) $error) ?></div>
            <?php endif; ?>
            <?php if (!empty($notice)): ?>
                <div class="alert alert-success" role="status"><?= $e((string) $notice) ?></div>
            <?php endif; ?>
            <?php if (!empty($needsSetup)): ?>
                <div class="alert alert-info" role="status">
                    <?php if (!empty($canBootstrap)): ?>
                        Initial administrator account is configured via environment variables. Run <code>php bin/seed.php</code> or sign in.
                    <?php else: ?>
                        Set <code>DASHBOARD_ADMIN_USER</code> and a 12+ character <code>DASHBOARD_ADMIN_PASSWORD</code> in <code>.env</code>, then run <code>php bin/seed.php</code>.
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="/login" data-validate="true">
                <input type="hidden" name="_csrf" value="<?= $e((string) ($csrfToken ?? '')) ?>">

                <div class="field">
                    <label for="username">Username or Email <span aria-hidden="true">*</span></label>
                    <input
                        id="username"
                        name="username"
                        type="text"
                        class="form-control"
                        autocomplete="username"
                        autocorrect="off"
                        autocapitalize="none"
                        spellcheck="false"
                        enterkeyhint="next"
                        maxlength="80"
                        required
                        autofocus
                    >
                </div>

                <div class="field">
                    <label for="password">Password <span aria-hidden="true">*</span></label>
                    <div class="password-wrap">
                        <input
                            id="password"
                            name="password"
                            type="password"
                            class="form-control"
                            autocomplete="current-password"
                            enterkeyhint="done"
                            required
                        >
                        <button type="button" class="btn btn-secondary" data-toggle-password="password" aria-pressed="false" aria-label="Show password">Show</button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary">Sign in to dashboard</button>
            </form>
        </section>
    </main>
    <script defer nonce="<?= $e($nonce) ?>" src="/assets/js/app.js?v=<?= rawurlencode($jsVersion) ?>"></script>
</body>
</html>
