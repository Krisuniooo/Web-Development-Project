<?php
$stylesheets[] = '/css/login.css';
$stylesheets[] = '/css/admin.css';
?>

<main class="login">
    <div class="login-box admin-login--box">
        <div class="admin-login--brand">
            <a href="/" class="login-brand">
                <img src="/assets/icons/logo.svg" alt="" class="login-brand--logo" width="56" height="28" />
                <span class="login-brand--name"><?= $t('app.name') ?></span>
            </a>
            <span class="admin-badge"><?= $t('admin.badge') ?></span>
        </div>
        <h1 class="login-title"><?= $t('admin.login.title') ?></h1>
        <p class="login-description"><?= $t('admin.login.description') ?></p>
        <?php if ($loginError !== null): ?>
            <p class="login-error" role="alert"><?= $t($loginError) ?></p>
        <?php endif; ?>
        <form method="post" action="/admin/login" class="admin-login--form">
            <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
            <div class="admin-field">
                <label for="admin-username" class="admin-field--label"><?= $t('admin.login.username') ?></label>
                <input
                    id="admin-username"
                    name="username"
                    type="text"
                    class="admin-input"
                    required
                    autocomplete="username"
                    maxlength="64"
                />
            </div>
            <div class="admin-field">
                <label for="admin-password" class="admin-field--label"><?= $t('admin.login.password') ?></label>
                <input
                    id="admin-password"
                    name="password"
                    type="password"
                    class="admin-input"
                    required
                    autocomplete="current-password"
                    maxlength="<?= \App\Service\AdminAuth::maxPasswordBytes() ?>"
                />
            </div>
            <button type="submit" class="admin-submit">
                <i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i>
                <?= $t('admin.login.submit') ?>
            </button>
        </form>
        <?php include __DIR__ . '/../components/nav-settings.html.php'; ?>
    </div>
</main>
