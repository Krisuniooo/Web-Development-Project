<?php $stylesheets[] = '/css/error.css'; ?>
<main class="error-page">
    <section class="error-box">
        <h1 class="error-code">500</h1>
        <p class="error-text"><?= $t('servererror.text') ?></p>
        <a href="/" class="error-back"><?= $t('notfound.back') ?></a>
    </section>
</main>
