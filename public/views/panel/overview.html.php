<?php
$stylesheets[] = '/css/panel/overview.css';
$scripts[] = '/js/panel/overview.js';

// each line: its icon, its name with what it is under it, its state (ok, down or unknown),
// the short text for that state, and for a state that is not ok what it means for the chat, as safe HTML
$state = fn(?bool $isWorking): string => $isWorking === null ? 'unknown' : ($isWorking ? 'ok' : 'down');
$bot = $state($overview['isBotConnected']);
$botText = $bot === 'unknown' ? 'status.unknown' : 'status.bot.' . $bot;
$botHint = ['ok' => null, 'down' => $t('status.bot.down_hint'), 'unknown' => $t('status.unknown_hint')][$bot];

// the bot is connected, but on this channel nobody lets it delete anything, so it does not check the chat here
if ($bot === 'ok' && $botIsModerator === false && $botName !== null) {
    $bot = 'down';
    $botText = 'status.bot.not_moderator';
    $botHint = sprintf($t('status.bot.not_moderator_hint'), $e($botName));
} elseif ($bot === 'ok' && $overview['missingPermissions'] !== []) {
    $bot = 'down';
    $botText = 'status.bot.missing_permissions';
    $parts = array_map(
        fn(array $entry): string => '#' . $e($entry['name']) . ' (' . implode(', ', array_map(
            fn(string $perm): string => $t('channels.perm.' . $perm),
            $entry['permissions'],
        )) . ')',
        $overview['missingPermissions'],
    );
    $botHint = sprintf($t('status.bot.missing_permissions_hint'), implode(', ', $parts));
}

$statusLines = [['fa-robot', $t('status.bot'), $e($currentPlatformName), $bot, $botText, $botHint]];

foreach ($overview['models'] as $model) {
    $statusLines[] = [
        'fa-microchip',
        $e($model['label']),
        $t('status.model.kind'),
        $model['isReady'] ? 'ok' : 'down',
        $model['isReady'] ? 'status.model.ok' : 'status.model.down',
        $model['isReady'] ? null : $t('status.model.down_hint'),
    ];
}

$stats = $overview['stats'];
$reportVerified = $reportSettings !== null && $reportSettings['email'] !== null && $reportSettings['verifiedAt'] !== null;
$reportPending = $reportSettings !== null && $reportSettings['email'] !== null && $reportSettings['verifiedAt'] === null;
?>

<div class="overview-intro">
    <p class="panel-content--description"><?= $t('overview.lead') ?></p>
    <?php if ($reportSettings !== null): ?>
        <button
            type="button"
            class="overview-report--trigger<?= $reportVerified ? ' is-active' : '' ?>"
            data-report-open
            aria-haspopup="dialog"
            aria-controls="weekly-report-dialog"
            title="<?= $t('report.title') ?>"
        >
            <i class="fa-regular fa-envelope" aria-hidden="true"></i>
            <span><?= $t('report.button') ?></span>
            <?php if ($reportVerified): ?>
                <span class="overview-report--dot" aria-hidden="true"></span>
            <?php elseif ($reportPending): ?>
                <span class="overview-report--dot is-pending" aria-hidden="true"></span>
            <?php endif; ?>
        </button>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../components/panel-notice.html.php'; ?>

<div class="overview-top">
    <?php // no visible title: the dots say enough, and a screen reader still hears what the group is ?>
    <section class="overview-card is-status" aria-label="<?= $t('status.heading') ?>">
        <ul class="overview-card--rows">
            <?php foreach ($statusLines as [$icon, $name, $caption, $lineState, $text, $hint]): ?>
                <li class="overview-card--row overview-service is-<?= $lineState ?>">
                    <span class="overview-number--icon" aria-hidden="true"><i class="fa-solid <?= $icon ?>"></i></span>
                    <span class="overview-service--who">
                        <span class="overview-service--name"><?= $name ?></span>
                        <span class="overview-service--caption"><?= $caption ?></span>
                    </span>
                    <span class="overview-pill is-<?= $lineState ?>"><?= $t($text) ?></span>
                    <?php if ($hint !== null): ?>
                        <span class="overview-service--hint"><?= $hint ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="overview-card" aria-labelledby="overview-period-title">
        <div class="overview-head">
            <h2 id="overview-period-title" class="overview-card--title"><?= sprintf($t('overview.period_title'), $overview['days']) ?></h2>
            <?php // the period is a link, so a page with it can be bookmarked or sent ?>
            <nav class="overview-periods" aria-label="<?= $t('overview.periods') ?>">
                <?php foreach ($overview['periods'] as $days): ?>
                    <a href="/app?days=<?= (int) $days ?>" class="overview-periods--link<?= $days === $overview['days'] ? ' is-active' : '' ?>"><?= sprintf($t('overview.days'), $days) ?></a>
                <?php endforeach; ?>
            </nav>
        </div>

        <?php if ($stats === null): ?>
            <?php $errorText = 'overview.load_error'; ?>
            <?php include __DIR__ . '/../components/panel-error.html.php'; ?>
        <?php else: ?>
            <?php
            // each number: its icon, what it counts and the value; a failed action means a bad message is still in the chat
            $numbers = [
                ['fa-magnifying-glass', 'overview.checked', $stats['checked'], false],
                ['fa-shield-halved', 'overview.acted', $stats['acted'], false],
                ['fa-triangle-exclamation', 'overview.failed', $stats['failed'], $stats['failed'] > 0],
            ];
            ?>
            <ul class="overview-card--rows">
                <?php foreach ($numbers as [$icon, $label, $value, $isError]): ?>
                    <li class="overview-card--row overview-number<?= $isError ? ' is-error' : '' ?>">
                        <span class="overview-number--icon" aria-hidden="true"><i class="fa-solid <?= $icon ?>"></i></span>
                        <span class="overview-card--label"><?= $t($label) ?></span>
                        <span class="overview-number--value"><?= (int) $value ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php if ($stats !== null): ?>
    <?php
    $series = $stats['actionsByDay'];
    $dayCount = count($series);
    $totalDeleted = array_sum(array_column($series, 'deleted'));
    $totalFlagged = array_sum(array_column($series, 'flagged'));
    $totalChartActions = $totalDeleted + $totalFlagged;
    $dayTotals = array_map(static fn(array $point): int => $point['deleted'] + $point['flagged'], $series);
    $peakActions = $dayTotals === [] ? 0 : max($dayTotals);
    // even ceiling so the middle gridline is always a whole number
    $scaleMax = $peakActions <= 2 ? 2 : ($peakActions % 2 === 0 ? $peakActions : $peakActions + 1);
    $scaleMid = intdiv($scaleMax, 2);
    $shortDay = static fn(string $isoDate): string => substr($isoDate, 8, 2) . '.' . substr($isoDate, 5, 2);
    $isDense = $dayCount > 10;
    // on 30 days, show 5 evenly spaced date ticks along the bottom instead of crowding every bar
    $axisTicks = $isDense && $dayCount > 1
        ? array_map(
            fn(int $step): string => $shortDay($series[(int) round($step * ($dayCount - 1) / 4)]['day']),
            range(0, 4),
        )
        : array_map(fn(array $point): string => $shortDay($point['day']), $series);
    ?>
    <div class="overview-charts">
        <section class="overview-section" aria-labelledby="overview-chart-title">
            <div class="overview-head">
                <h2 id="overview-chart-title" class="overview-title"><?= $t('overview.chart_title') ?></h2>
                <p class="overview-chart--meta">
                    <span class="overview-chart--legend is-deleted"><?= sprintf($t('overview.chart_deleted'), $totalDeleted) ?></span>
                    <span class="overview-chart--legend is-flagged"><?= sprintf($t('overview.chart_flagged'), $totalFlagged) ?></span>
                </p>
            </div>

            <div class="overview-chart<?= $isDense ? ' is-dense' : '' ?><?= $totalChartActions === 0 ? ' is-empty' : '' ?>">
                <div class="overview-chart--grid">
                    <div class="overview-chart--yaxis" aria-hidden="true">
                        <span><?= $scaleMax ?></span>
                        <span><?= $scaleMid ?></span>
                        <span>0</span>
                    </div>
                    <div class="overview-chart--plot">
                        <div class="overview-chart--lines" aria-hidden="true">
                            <span></span>
                            <span></span>
                            <span></span>
                        </div>
                        <ul class="overview-chart--bars" style="--days: <?= max(1, $dayCount) ?>">
                            <?php foreach ($series as $index => $point): ?>
                                <?php
                                $deleted = $point['deleted'];
                                $flagged = $point['flagged'];
                                $dayTotal = $deleted + $flagged;
                                $label = $shortDay($point['day']);
                                $height = $dayTotal === 0 ? 0 : max(4, round($dayTotal / $scaleMax * 100, 1));
                                $edgeMargin = $isDense ? intdiv($dayCount, 4) : 2;
                                $edge = $index < $edgeMargin ? ' is-start' : ($index >= $dayCount - $edgeMargin ? ' is-end' : '');
                                $tooltip = sprintf($t('overview.chart_tooltip'), $e($label), $deleted, $flagged);
                                ?>
                                <li
                                    class="overview-chart--col<?= $dayTotal === 0 ? ' is-zero' : '' ?><?= $edge ?>"
                                    tabindex="0"
                                    aria-label="<?= $tooltip ?>"
                                >
                                    <span class="overview-chart--tooltip" aria-hidden="true"><?= $tooltip ?></span>
                                    <?php if ($dayTotal === 0): ?>
                                        <span class="overview-chart--bar"></span>
                                    <?php else: ?>
                                        <span class="overview-chart--stack" style="--height: <?= $height ?>%">
                                            <?php if ($deleted > 0): ?>
                                                <span class="overview-chart--bar is-deleted" style="--share: <?= $deleted ?>"></span>
                                            <?php endif; ?>
                                            <?php if ($flagged > 0): ?>
                                                <span class="overview-chart--bar is-flagged" style="--share: <?= $flagged ?>"></span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php if ($totalChartActions === 0): ?>
                            <p class="overview-chart--empty"><?= $t('overview.chart_empty') ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="overview-chart--xaxis<?= $isDense ? ' is-spaced' : '' ?>" style="--days: <?= max(1, $dayCount) ?>" aria-hidden="true">
                    <?php foreach ($axisTicks as $tick): ?>
                        <span><?= $e($tick) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <?php
        $categories = $stats['categories'];
        $totalBroken = array_sum($categories);
        $mostBroken = max($categories === [] ? [0] : $categories);
        $categoryKeys = array_keys($categories);
        $axisCount = count($categoryKeys);
        $isDiamond = $axisCount === 4;
        $viewW = $isDiamond ? 380 : 340;
        $viewH = $isDiamond ? 256 : 252;
        $cx = $isDiamond ? 190.0 : 170.0;
        $cy = $isDiamond ? 128.0 : 142.0;
        $radius = $isDiamond ? 74.0 : 82.0;
        $ringScales = [1 / 3, 2 / 3, 1.0];
        $radarPoint = static function (int $index, float $scale) use ($axisCount, $cx, $cy, $radius): array {
            $angle = -M_PI / 2 + ($index * 2 * M_PI / max(1, $axisCount));

            return [
                round($cx + $radius * $scale * cos($angle), 1),
                round($cy + $radius * $scale * sin($angle), 1),
            ];
        };
        $formatPoints = static fn(array $points): string => implode(' ', array_map(
            static fn(array $point): string => $point[0] . ',' . $point[1],
            $points,
        ));
        $outerVertices = array_map(static fn(int $i): array => $radarPoint($i, 1.0), range(0, max(0, $axisCount - 1)));
        $dataPoints = [];
        foreach ($categoryKeys as $index => $category) {
            $count = (int) $categories[$category];
            // keep a small hub offset for 0 so a single broken category still draws a clear wedge toward its corner
            $ratio = $mostBroken === 0 ? 0.0 : ($count === 0 ? 0.07 : 0.1 + 0.9 * ($count / $mostBroken));
            $dataPoints[] = $radarPoint($index, $ratio);
        }
        $triangleLabels = [
            [170.0, 24.0, 'middle'],
            [260.0, 212.0, 'middle'],
            [80.0, 212.0, 'middle'],
        ];
        // tuned for 4 axes (diamond) so side labels ("Spam i oszustwa", "Nękanie") sit cleanly without clipping
        $diamondLabels = [
            [190.0, 24.0, 'middle'],
            [276.0, 124.0, 'start'],
            [190.0, 224.0, 'middle'],
            [104.0, 124.0, 'end'],
        ];
        ?>
        <section class="overview-section" aria-labelledby="overview-rules-title">
            <div class="overview-head">
                <h2 id="overview-rules-title" class="overview-title"><?= $t('overview.rules') ?></h2>
                <?php if ($totalBroken > 0): ?>
                    <p class="overview-chart--meta"><?= sprintf($t('overview.chart_total'), $totalBroken) ?></p>
                <?php endif; ?>
            </div>
            <div class="overview-card overview-rules<?= $mostBroken === 0 ? ' is-empty' : '' ?>">
                <?php if ($axisCount >= 3): ?>
                    <svg class="overview-radar--svg" viewBox="0 0 <?= $viewW ?> <?= $viewH ?>" aria-hidden="true">
                        <?php foreach ($ringScales as $ringIndex => $scale): ?>
                            <?php $ring = array_map(static fn(int $i): array => $radarPoint($i, $scale), range(0, $axisCount - 1)); ?>
                            <polygon
                                class="overview-radar--ring<?= $ringIndex === count($ringScales) - 1 ? ' is-outer' : '' ?>"
                                points="<?= $formatPoints($ring) ?>"
                            />
                        <?php endforeach; ?>

                        <?php foreach ($outerVertices as [$vx, $vy]): ?>
                            <line class="overview-radar--spoke" x1="<?= $cx ?>" y1="<?= $cy ?>" x2="<?= $vx ?>" y2="<?= $vy ?>" />
                        <?php endforeach; ?>

                        <?php if ($mostBroken > 0): ?>
                            <polygon class="overview-radar--area" points="<?= $formatPoints($dataPoints) ?>" />
                            <?php foreach ($categoryKeys as $index => $category): ?>
                                <?php
                                $count = (int) $categories[$category];
                                [$dx, $dy] = $dataPoints[$index];
                                $isTop = $count === $mostBroken;
                                $share = (int) round($count / $totalBroken * 100);
                                ?>
                                <circle
                                    class="overview-radar--dot<?= $isTop ? ' is-top' : ($count === 0 ? ' is-zero' : '') ?>"
                                    cx="<?= $dx ?>"
                                    cy="<?= $dy ?>"
                                    r="<?= $isTop ? 5 : ($count === 0 ? 3 : 4) ?>"
                                >
                                    <title><?= $t('category.' . $category) ?>: <?= $count ?> (<?= $share ?>%)</title>
                                </circle>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php foreach ($categoryKeys as $index => $category): ?>
                            <?php
                            $count = (int) $categories[$category];
                            $isTop = $mostBroken > 0 && $count === $mostBroken;
                            [$lx, $ly, $anchor] = match ($axisCount) {
                                3 => $triangleLabels[$index],
                                4 => $diamondLabels[$index],
                                default => [...$radarPoint($index, 1.28), 'middle'],
                            };
                            $subtext = $totalBroken > 0 ? $count . ' · ' . round($count / $totalBroken * 100) . '%' : '0';
                            ?>
                            <g class="overview-radar--axis<?= $isTop ? ' is-top' : '' ?>">
                                <text class="overview-radar--label" x="<?= $lx ?>" y="<?= $ly ?>" text-anchor="<?= $anchor ?>"><?= $t('category.' . $category) ?></text>
                                <text class="overview-radar--value" x="<?= $lx ?>" y="<?= $ly + 16 ?>" text-anchor="<?= $anchor ?>"><?= $subtext ?></text>
                            </g>
                        <?php endforeach; ?>
                    </svg>
                <?php endif; ?>

                <?php if ($mostBroken === 0): ?>
                    <p class="overview-rules--empty"><?= $t('overview.rules_empty') ?></p>
                <?php else: ?>
                    <?php // exact values for screen readers, since the triangle above is hidden from them ?>
                    <ul class="panel-hidden">
                        <?php foreach ($categories as $category => $count): ?>
                            <li><?= $t('category.' . $category) ?>: <?= (int) $count ?> (<?= round($count / $totalBroken * 100) ?>%)</li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="overview-columns">
        <section class="overview-section" aria-labelledby="overview-channels-title">
            <h2 id="overview-channels-title" class="overview-title"><?= $t('overview.channels') ?></h2>
            <?php if ($stats['channels'] === []): ?>
                <?php include __DIR__ . '/../components/no-channels.html.php'; ?>
            <?php else: ?>
                <ul class="overview-list">
                    <?php foreach ($stats['channels'] as $item): ?>
                        <?php
                        $channel = $item['channel'];
                        $name = $e($channel->getName());
                        $status = $e($channel->getStatus());
                        ?>
                        <li class="overview-row">
                            <span class="overview-row--name" title="#<?= $name ?>">#<?= $name ?></span>
                            <span class="overview-row--meta">
                                <span class="panel-card--status is-<?= $status ?>"><?= $t('channels.status.' . $channel->getStatus()) ?></span>
                                <span><?= $e($item['model']) ?></span>
                                <span><?= $t('language.' . $channel->getLanguage()) ?></span>
                            </span>
                            <span class="overview-row--count"><?= sprintf($t('overview.channel_counts'), $item['checked'], $item['acted']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="overview-section" aria-labelledby="overview-authors-title">
            <h2 id="overview-authors-title" class="overview-title"><?= $t('overview.authors') ?></h2>
            <?php if ($stats['authors'] === []): ?>
                <p class="overview-empty"><?= $t('overview.rules_empty') ?></p>
            <?php else: ?>
                <ol class="overview-list">
                    <?php foreach ($stats['authors'] as $place => $author): ?>
                        <?php $authorName = $e($author['name']); ?>
                        <li class="overview-author">
                            <span class="overview-author--place"><?= $place + 1 ?></span>
                            <?php include __DIR__ . '/../components/author-avatar.html.php'; ?>
                            <span class="overview-author--who">
                                <span class="overview-author--name" title="<?= $authorName ?>"><?= $authorName ?></span>
                                <span class="overview-author--id">ID <?= $e($author['id']) ?></span>
                            </span>
                            <span class="overview-author--rule" title="<?= sprintf($t('overview.most_often'), $t('category.' . $author['category'])) ?>"><?= $t('category.' . $author['category']) ?></span>
                            <span class="overview-row--count"><?= sprintf($t($author['events'] === 1 ? 'overview.times_one' : 'overview.times'), $author['events']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p class="overview-note"><?= $t('overview.authors_note') ?></p>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>

<?php if ($reportSettings !== null): ?>
    <dialog id="weekly-report-dialog" class="overview-report--dialog" aria-labelledby="overview-report-title">
        <div class="overview-report--modal">
            <div class="overview-report--head">
                <div class="overview-report--heading">
                    <span class="overview-number--icon" aria-hidden="true"><i class="fa-regular fa-envelope"></i></span>
                    <div>
                        <h2 id="overview-report-title" class="overview-card--title"><?= $t('report.title') ?></h2>
                        <?php if ($reportSettings['sentAt'] !== null): ?>
                            <p class="overview-report--sent"><?= sprintf($t('report.last_sent'), $e($reportSettings['sentAt'])) ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <button type="button" class="overview-report--close" data-report-close aria-label="<?= $t('report.close') ?>" title="<?= $t('report.close') ?>">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>
            <p class="overview-report--lead"><?= $t('report.lead') ?></p>
            <?php if (!$smtpConfigured): ?>
                <p class="overview-report--warn" role="status">
                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                    <?= $t('report.not_configured') ?>
                </p>
            <?php endif; ?>
            <?php if ($reportPending): ?>
                <p class="overview-report--pending" role="status">
                    <i class="fa-regular fa-clock" aria-hidden="true"></i>
                    <?= $t('report.pending_notice') ?>
                </p>
            <?php endif; ?>
            <form method="post" action="/app/report/settings" class="overview-report--form">
                <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                <div class="overview-report--field">
                    <label for="report-email" class="overview-report--label"><?= $t('report.email') ?></label>
                    <input
                        id="report-email"
                        type="email"
                        name="email"
                        value="<?= $e($reportSettings['email'] ?? '') ?>"
                        placeholder="<?= $t('report.placeholder') ?>"
                        maxlength="254"
                        autocomplete="email"
                        class="overview-report--input"
                    />
                </div>
                <div class="overview-report--field">
                    <label for="report-language" class="overview-report--label"><?= $t('report.language') ?></label>
                    <select id="report-language" name="language" class="overview-report--select">
                        <?php foreach (\App\Lang::SUPPORTED as $code): ?>
                            <option value="<?= $e($code) ?>"<?= $code === $reportSettings['language'] ? ' selected' : '' ?>><?= $t('language.' . $code) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="overview-report--actions">
                    <button type="button" class="panel-button is-quiet" data-report-close><?= $t('report.close') ?></button>
                    <button type="submit" class="panel-button is-primary"><?= $t('report.save') ?></button>
                </div>
            </form>
            <?php if ($reportVerified && $smtpConfigured): ?>
                <form method="post" action="/app/report/send" class="overview-report--test">
                    <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                    <button type="submit" class="panel-button is-tonal">
                        <i class="fa-regular fa-paper-plane" aria-hidden="true"></i>
                        <?= $t('report.send_now') ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </dialog>
<?php endif; ?>
