<?php $stylesheets[] = '/css/error.css'; ?>
<main class="error-page">
    <section class="error-box">
        <h1 class="error-code">403</h1>
        <p class="error-text"><?= $t('forbidden.text') ?></p>
        <a href="/app/servers" class="error-back"><?= $t('forbidden.back') ?></a>
    </section>
</main>
