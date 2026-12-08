<?php
$stylesheets[] = '/css/admin.css';
$scripts[] = '/js/panel/local-time.js';
$activeStatus = is_string($statusFilter ?? null) ? $statusFilter : '';
$activeCategory = is_string($categoryFilter ?? null) ? $categoryFilter : '';
$confirmId = is_int($confirmDeleteId ?? null) ? $confirmDeleteId : null;
$statusQuery = $activeStatus !== '' ? '&status=' . urlencode($activeStatus) : '';
$totalMatchingBugs = $activeStatus !== '' ? (int) ($bugCounts[$activeStatus] ?? 0) : (int) ($bugCounts['all'] ?? 0);
?>

<div class="admin-shell">
    <header class="admin-header">
        <div class="admin-header--brand">
            <a href="/" class="admin-brand--link">
                <img src="/assets/icons/logo.svg" alt="" width="44" height="22" />
                <span class="admin-brand--name"><?= $t('app.name') ?></span>
            </a>
            <span class="admin-badge"><?= $t('admin.badge') ?></span>
        </div>
        <div class="admin-header--controls">
            <span class="admin-account--name">
                <i class="fa-solid fa-user-shield" aria-hidden="true"></i>
                <?= $e($admin['username']) ?>
            </span>
            <form method="post" action="/admin/logout" class="admin-inline-form">
                <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                <button type="submit" class="admin-logout"><?= $t('account.logout') ?></button>
            </form>
            <?php include __DIR__ . '/../components/nav-settings.html.php'; ?>
        </div>
    </header>

    <main class="admin-main">
        <div class="admin-top">
            <h1 class="admin-title"><?= $t('admin.title') ?></h1>
            <p class="admin-lead"><?= $t('admin.lead') ?></p>
        </div>

        <?php if ($notice !== null): ?>
            <p class="admin-notice<?= $notice['isError'] ? ' is-error' : '' ?>" role="<?= $notice['isError'] ? 'alert' : 'status' ?>">
                <i class="fa-solid <?= $notice['isError'] ? 'fa-circle-exclamation' : 'fa-circle-check' ?>" aria-hidden="true"></i>
                <?= $t($notice['text']) ?>
            </p>
        <?php endif; ?>

        <nav class="admin-tabs" aria-label="<?= $t('admin.tabs.label') ?>">
            <a href="/admin?tab=bugs" class="admin-tab<?= $activeTab === 'bugs' ? ' is-active' : '' ?>">
                <i class="fa-solid fa-bug" aria-hidden="true"></i>
                <?= $t('admin.tabs.bugs') ?>
                <span class="admin-count"><?= (int) ($bugCounts['all'] ?? 0) ?></span>
            </a>
            <a href="/admin?tab=flagged" class="admin-tab<?= $activeTab === 'flagged' ? ' is-active' : '' ?>">
                <i class="fa-solid fa-flag" aria-hidden="true"></i>
                <?= $t('admin.tabs.flagged') ?>
                <span class="admin-count"><?= (int) $flaggedCount ?></span>
            </a>
        </nav>

        <?php if ($activeTab === 'bugs'): ?>
            <nav class="admin-filters" aria-label="<?= $t('admin.bugs.filter_label') ?>">
                <a href="/admin?tab=bugs" class="admin-filter<?= $activeStatus === '' ? ' is-active' : '' ?>">
                    <?= $t('admin.bugs.filter.all') ?>
                    <span class="admin-count"><?= (int) ($bugCounts['all'] ?? 0) ?></span>
                </a>
                <a href="/admin?tab=bugs&amp;status=open" class="admin-filter<?= $activeStatus === 'open' ? ' is-active' : '' ?>">
                    <?= $t('admin.bugs.filter.open') ?>
                    <span class="admin-count"><?= (int) ($bugCounts['open'] ?? 0) ?></span>
                </a>
                <a href="/admin?tab=bugs&amp;status=resolved" class="admin-filter<?= $activeStatus === 'resolved' ? ' is-active' : '' ?>">
                    <?= $t('admin.bugs.filter.resolved') ?>
                    <span class="admin-count"><?= (int) ($bugCounts['resolved'] ?? 0) ?></span>
                </a>
            </nav>

            <?php if ($bugReports === null): ?>
                <p class="admin-empty is-error" role="alert"><?= $t('admin.bugs.load_error') ?></p>
            <?php elseif ($bugReports === []): ?>
                <p class="admin-empty">
                    <i class="fa-solid fa-inbox" aria-hidden="true"></i>
                    <?= $t($activeStatus === '' ? 'admin.bugs.empty' : 'admin.bugs.empty_filter') ?>
                </p>
            <?php else: ?>
                <ul class="admin-list">
                    <?php foreach ($bugReports as $report): ?>
                        <?php
                        $reportId = $report->getId();
                        $isResolved = $report->isResolved();
                        $isConfirming = $confirmId === $reportId;
                        $createdAt = $report->getCreatedAt()?->setTimezone(new DateTimeZone('UTC'));
                        $hasShot = $report->getScreenshotPath() !== null;
                        $platformName = ucfirst((string) ($report->getPlatform() ?? ''));
                        ?>
                        <li class="admin-card<?= $isResolved ? ' is-resolved' : '' ?><?= $isConfirming ? ' is-confirming' : '' ?>">
                            <div class="admin-card--head">
                                <div class="admin-card--title-group">
                                    <div class="admin-card--title-row">
                                        <h2 class="admin-card--title"><?= $e($report->getTitle()) ?></h2>
                                        <span class="admin-pill<?= $isResolved ? ' is-resolved' : ' is-open' ?>">
                                            <?= $t($isResolved ? 'admin.bugs.status.resolved' : 'admin.bugs.status.open') ?>
                                        </span>
                                    </div>
                                    <p class="admin-card--meta">
                                        <span><?= $e($platformName . ': ' . ($report->getServerName() ?? '')) ?></span>
                                        <span><?= sprintf($t('admin.bugs.by'), $e($report->getReporterName())) ?></span>
                                        <?php if ($createdAt !== null): ?>
                                            <time datetime="<?= $createdAt->format(DATE_ATOM) ?>" data-local="short"><?= $createdAt->format('d.m H:i') ?></time>
                                        <?php endif; ?>
                                    </p>
                                </div>
                                <div class="admin-card--actions">
                                    <?php if ($isConfirming): ?>
                                        <span class="admin-confirm--text"><?= $t('admin.bugs.confirm_delete') ?></span>
                                        <a href="/admin?tab=bugs<?= $e($statusQuery) ?>" class="admin-btn">
                                            <?= $t('admin.bugs.confirm_delete_cancel') ?>
                                        </a>
                                        <form method="post" action="/admin/bugs/delete" class="admin-inline-form">
                                            <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                                            <input type="hidden" name="id" value="<?= $reportId ?>" />
                                            <input type="hidden" name="filter" value="<?= $e($activeStatus) ?>" />
                                            <button type="submit" class="admin-btn is-delete-confirm">
                                                <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                                <?= $t('admin.bugs.confirm_delete_yes') ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" action="/admin/bugs/status" class="admin-inline-form">
                                            <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                                            <input type="hidden" name="id" value="<?= $reportId ?>" />
                                            <input type="hidden" name="status" value="<?= $isResolved ? 'open' : 'resolved' ?>" />
                                            <input type="hidden" name="filter" value="<?= $e($activeStatus) ?>" />
                                            <button type="submit" class="admin-btn is-status">
                                                <i class="fa-solid <?= $isResolved ? 'fa-rotate-left' : 'fa-check' ?>" aria-hidden="true"></i>
                                                <?= $t($isResolved ? 'admin.bugs.reopen' : 'admin.bugs.resolve') ?>
                                            </button>
                                        </form>
                                        <a
                                            href="/admin?tab=bugs<?= $e($statusQuery) ?>&amp;confirm_delete=<?= $reportId ?>"
                                            class="admin-btn is-delete"
                                        >
                                            <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                            <?= $t('admin.bugs.delete') ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="admin-card--body">
                                <p class="admin-card--description"><?= nl2br($e($report->getDescription())) ?></p>
                                <?php if ($hasShot): ?>
                                    <a
                                        href="/admin/bugs/<?= $reportId ?>/screenshot"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="admin-shot--link"
                                        title="<?= $t('admin.bugs.open_screenshot') ?>"
                                    >
                                        <img
                                            src="/admin/bugs/<?= $reportId ?>/screenshot"
                                            alt="<?= sprintf($t('admin.bugs.screenshot_alt'), $e($report->getTitle())) ?>"
                                            class="admin-shot--img"
                                            loading="lazy"
                                        />
                                    </a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (count($bugReports) < $totalMatchingBugs): ?>
                    <p class="admin-truncated"><?= sprintf($t('admin.list.truncated'), count($bugReports), $totalMatchingBugs) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        <?php else: ?>
            <nav class="admin-filters" aria-label="<?= $t('admin.flagged.filter_label') ?>">
                <a href="/admin?tab=flagged" class="admin-filter<?= $activeCategory === '' ? ' is-active' : '' ?>">
                    <?= $t('admin.bugs.filter.all') ?>
                </a>
                <?php foreach ($categories as $category): ?>
                    <a
                        href="/admin?tab=flagged&amp;category=<?= $e($category) ?>"
                        class="admin-filter<?= $activeCategory === $category ? ' is-active' : '' ?>"
                    >
                        <?= $t('category.' . $category) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($flaggedEvents === null): ?>
                <p class="admin-empty is-error" role="alert"><?= $t('admin.flagged.load_error') ?></p>
            <?php elseif ($flaggedEvents === []): ?>
                <p class="admin-empty">
                    <i class="fa-solid fa-flag" aria-hidden="true"></i>
                    <?= $t('admin.flagged.empty') ?>
                </p>
            <?php else: ?>
                <ul class="admin-list">
                    <?php foreach ($flaggedEvents as $event): ?>
                        <?php
                        $markedAt = ($event['markedWrongAt'] ?? $event['createdAt'])?->setTimezone(new DateTimeZone('UTC'));
                        $scorePct = $event['score'] !== null ? round($event['score'] * 100) . '%' : '—';
                        $platformName = ucfirst($event['platform']);
                        ?>
                        <li class="admin-card admin-flagged--item">
                            <div class="admin-card--head">
                                <div class="admin-card--title-group">
                                    <div class="admin-card--title-row">
                                        <span class="admin-pill is-category"><?= $t('category.' . $event['category']) ?></span>
                                        <span class="admin-pill is-meta"><?= $t('logs.action.' . $event['action']) ?></span>
                                        <span class="admin-pill is-meta"><?= $e($event['model']) ?> · <?= $e(strtoupper($event['language'])) ?> · <?= $e($scorePct) ?></span>
                                    </div>
                                    <p class="admin-card--meta">
                                        <span><?= $e($platformName . ': ' . $event['serverName'] . ' / #' . $event['channelName']) ?></span>
                                        <?php if ($event['authorName'] !== null): ?>
                                            <span><?= $e($event['authorName']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($markedAt !== null): ?>
                                            <time datetime="<?= $markedAt->format(DATE_ATOM) ?>" data-local="short"><?= $markedAt->format('d.m H:i') ?></time>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            </div>
                            <div class="admin-card--body">
                                <p class="admin-card--description<?= $event['content'] === null ? ' is-gone' : '' ?>">
                                    <?= $event['content'] === null ? $t('logs.no_content') : $e($event['content']) ?>
                                </p>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (count($flaggedEvents) < (int) $filteredFlaggedCount): ?>
                    <p class="admin-truncated"><?= sprintf($t('admin.list.truncated'), count($flaggedEvents), (int) $filteredFlaggedCount) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php include __DIR__ . '/../components/footer.html.php'; ?>
</div>
