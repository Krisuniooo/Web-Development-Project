<?php
$stylesheets[] = '/css/status.css';
$scripts[] = '/js/panel/local-time.js';

$state = static fn(?bool $isWorking): string => $isWorking === null ? 'unknown' : ($isWorking ? 'ok' : 'down');

$botItems = [];
foreach ($status['bots'] as $bot) {
    $lineState = $state($bot['isConnected']);
    $botItems[] = [
        'icon' => 'fa-robot',
        'name' => $e($bot['name']),
        'caption' => $t('status.bot'),
        'state' => $lineState,
        'label' => $t($lineState === 'unknown' ? 'status.unknown' : 'status.bot.' . $lineState),
        'hint' => ['ok' => null, 'down' => $t('status.bot.down_hint'), 'unknown' => $t('status.unknown_hint')][$lineState],
    ];
}

$modelItems = [];
foreach ($status['models'] as $model) {
    $lineState = $model['isReady'] ? 'ok' : 'down';
    $languages = implode(', ', array_map(fn(string $code): string => $t('language.' . $code), $model['languages']));
    $modelItems[] = [
        'icon' => 'fa-microchip',
        'name' => $e($model['label']),
        'caption' => $t('status.model.kind') . ($languages !== '' ? ' · ' . $languages : ''),
        'state' => $lineState,
        'label' => $t('status.model.' . $lineState),
        'hint' => $model['isReady'] ? null : $t('status.model.down_hint'),
    ];
}

$dbState = $status['isDatabaseReady'] ? 'ok' : 'down';
$infraItems = [[
    'icon' => 'fa-database',
    'name' => $t('status.db'),
    'caption' => $t('status.db.caption'),
    'state' => $dbState,
    'label' => $t('status.db.' . $dbState),
    'hint' => $status['isDatabaseReady'] ? null : $t('status.db.down_hint'),
]];

if ($status['isMailReady'] !== null) {
    $mailState = $status['isMailReady'] ? 'ok' : 'down';
    $infraItems[] = [
        'icon' => 'fa-envelope',
        'name' => $t('status.mail'),
        'caption' => $t('status.mail.caption'),
        'state' => $mailState,
        'label' => $t('status.mail.' . $mailState),
        'hint' => $status['isMailReady'] ? null : $t('status.mail.down_hint'),
    ];
}

$groups = [
    ['id' => 'status-bots', 'title' => 'status.group.bots', 'items' => $botItems],
    ['id' => 'status-models', 'title' => 'status.group.models', 'items' => $modelItems],
    ['id' => 'status-infra', 'title' => 'status.group.infrastructure', 'items' => $infraItems],
];

$allStates = array_column(array_merge($botItems, $modelItems, $infraItems), 'state');
$overall = in_array('down', $allStates, true)
    ? 'down'
    : (in_array('unknown', $allStates, true) ? 'unknown' : 'ok');
$checkedAt = $status['checkedAt'];
?>

<div class="status-page">
    <?php include __DIR__ . '/components/header.html.php'; ?>
    <main class="status">
        <div class="status-head">
            <div>
                <h1 class="status-title"><?= $t('status.title') ?></h1>
                <p class="status-description"><?= $t('status.lead') ?></p>
            </div>
            <a href="/status" class="status-refresh">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
                <?= $t('status.refresh') ?>
            </a>
        </div>

        <div class="status-banner is-<?= $overall ?>" role="status">
            <span class="status-banner--dot" aria-hidden="true"></span>
            <div class="status-banner--text">
                <p class="status-banner--summary"><?= $t('status.summary.' . $overall) ?></p>
                <p class="status-banner--time">
                    <?= sprintf(
                        $t('status.checked_at'),
                        '<time datetime="' . $checkedAt->format(DATE_ATOM) . '" data-local="full">' . $checkedAt->format('Y-m-d H:i:s') . ' UTC</time>',
                    ) ?>
                </p>
            </div>
        </div>

        <?php foreach ($groups as $group): ?>
            <section class="status-group" aria-labelledby="<?= $group['id'] ?>">
                <h2 id="<?= $group['id'] ?>" class="status-group--title"><?= $t($group['title']) ?></h2>
                <ul class="status-list">
                    <?php foreach ($group['items'] as $item): ?>
                        <li class="status-item is-<?= $item['state'] ?>">
                            <span class="status-item--icon" aria-hidden="true"><i class="fa-solid <?= $item['icon'] ?>"></i></span>
                            <span class="status-item--who">
                                <span class="status-item--name"><?= $item['name'] ?></span>
                                <span class="status-item--caption"><?= $item['caption'] ?></span>
                            </span>
                            <span class="status-pill is-<?= $item['state'] ?>"><?= $item['label'] ?></span>
                            <?php if ($item['hint'] !== null): ?>
                                <span class="status-item--hint"><?= $item['hint'] ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    </main>
    <?php include __DIR__ . '/components/footer.html.php'; ?>
</div>
