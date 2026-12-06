<?php
$appName = $lang->text('app.name');
$metaTitle = $pageTitle ?? $appName;
$metaDescription = $pageDescription ?? $lang->text('meta.description');
$ogLocale = $lang->code() === 'pl' ? 'pl_PL' : 'en_US';
?>
<!doctype html>
<html lang="<?= $e($lang->code()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($metaTitle) ?></title>
    <meta name="description" content="<?= $e($metaDescription) ?>">
    <meta property="og:site_name" content="<?= $e($appName) ?>">
    <meta property="og:title" content="<?= $e($metaTitle) ?>">
    <meta property="og:description" content="<?= $e($metaDescription) ?>">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="<?= $ogLocale ?>">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= $e($metaTitle) ?>">
    <meta name="twitter:description" content="<?= $e($metaDescription) ?>">

    <?php // the icons are served from here, so no script from another site runs on the pages ?>
    <link rel="stylesheet" href="/assets/fontawesome/css/fontawesome.min.css">
    <link rel="stylesheet" href="/assets/fontawesome/css/solid.min.css">
    <link rel="stylesheet" href="/assets/fontawesome/css/regular.min.css">
    <link rel="stylesheet" href="/css/style.css">
    <?php foreach ($stylesheets ?? [] as $stylesheet): ?>
        <link rel="stylesheet" href="<?= $e($stylesheet) ?>">
    <?php endforeach; ?>
    <script src="/js/themeInit.js"></script>
    <script src="/js/theme.js" defer></script>
</head>
<body>
    <?= $content ?>
    <?php foreach ($scripts ?? [] as $script): ?>
        <script src="<?= $e($script) ?>"></script>
    <?php endforeach; ?>
</body>
</html>
