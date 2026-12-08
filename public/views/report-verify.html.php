<?php $stylesheets[] = '/css/login.css'; ?>

<main class="login">
    <div class="login-box">
        <a href="/" class="login-brand">
            <img src="/assets/icons/logo.svg" alt="" class="login-brand--logo" width="56" height="28" />
            <span class="login-brand--name"><?= $t('app.name') ?></span>
        </a>
        <?php if ($verified !== null): ?>
            <h1 class="login-title"><?= $t('report.verify_page.ok_title') ?></h1>
            <p class="login-description"><?= sprintf($t('report.verify_page.ok_text'), $e($verified['email']), $e($verified['name'])) ?></p>
        <?php else: ?>
            <h1 class="login-title"><?= $t('report.verify_page.invalid_title') ?></h1>
            <p class="login-error" role="alert"><?= $t('report.verify_page.invalid_text') ?></p>
        <?php endif; ?>
        <a href="/app" class="login-platform"><?= $t('report.verify_page.back') ?></a>
        <?php include __DIR__ . '/components/nav-settings.html.php'; ?>
    </div>
</main>
