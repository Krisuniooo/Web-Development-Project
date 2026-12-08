<?php
$stylesheets[] = '/css/panel/limits.css';
$categoryIcons = [
    'racism' => 'fa-shield-halved',
    'harassment' => 'fa-hand',
    'profanity' => 'fa-comment-slash',
    'scam' => 'fa-link-slash',
];
?>

<div class="limits-intro">
    <p class="panel-content--description"><?= $t('limits.lead') ?></p>
    <button
        type="button"
        class="limits-check--trigger"
        data-message-check-open
        aria-haspopup="dialog"
        aria-controls="message-check-dialog"
    >
        <i class="fa-solid fa-vial" aria-hidden="true"></i>
        <span><?= $t('check.title') ?></span>
    </button>
</div>
<?php include __DIR__ . '/../components/panel-notice.html.php'; ?>

<?php if ($limits['channels'] === null): ?>
    <?php $errorText = 'channels.load_error'; ?>
    <?php include __DIR__ . '/../components/panel-error.html.php'; ?>
<?php elseif ($limits['channels'] === []): ?>
    <?php include __DIR__ . '/../components/no-channels.html.php'; ?>
<?php else: ?>
    <ul class="panel-cards">
        <?php foreach ($limits['channels'] as $item): ?>
            <?php
            $channel = $item['channel'];
            $channelId = $channel->getId();
            $name = $e($channel->getName());
            $isSaved = $channel->getId() === $savedChannelId;
            ?>
            <li class="panel-card">
                <div class="panel-card--head">
                    <span class="panel-card--icon" aria-hidden="true"><i class="fa-solid fa-hashtag"></i></span>
                    <div class="panel-card--identity">
                        <h2 class="panel-card--name" title="<?= $name ?>"><?= $name ?></h2>
                        <p class="panel-card--meta">
                            <span><?= sprintf($t('channels.slot'), $channel->getSlot()) ?></span>
                            <span class="limits-language">
                                <i class="fa-solid fa-language" aria-hidden="true"></i>
                                <?= $t('language.' . $channel->getLanguage()) ?>
                            </span>
                        </p>
                    </div>
                </div>
                <form method="post" action="/app/limits/rules" class="panel-card--body">
                    <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
                    <input type="hidden" name="channel" value="<?= $channelId ?>" />
                    <?php // the column names, for the eye only: every group of choices has its own name for screen readers ?>
                    <div class="limits-columns" aria-hidden="true">
                        <span></span>
                        <span><?= $t('limits.level') ?></span>
                        <span><?= $t('limits.action') ?></span>
                    </div>
                    <?php foreach ($item['rules'] as $category => $rule): ?>
                        <?php $field = 'rules[' . $e($category) . ']'; ?>
                        <div class="limits-rule">
                            <span class="limits-rule--name">
                                <span class="limits-rule--icon" aria-hidden="true"><i class="fa-solid <?= $categoryIcons[$category] ?? 'fa-sliders' ?>"></i></span>
                                <?= $t('category.' . $category) ?>
                            </span>
                            <div class="limits-choices is-level" role="radiogroup" aria-label="<?= $t('category.' . $category) ?>: <?= $t('limits.level') ?>">
                                <?php foreach ($limits['levels'] as $level): ?>
                                    <label class="limits-choice">
                                        <input type="radio" name="<?= $field ?>[level]" value="<?= $e($level) ?>"<?= $rule->getLevel() === $level ? ' checked' : '' ?> required />
                                        <span><?= $t('level.' . $level) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="limits-choices is-action" role="radiogroup" aria-label="<?= $t('category.' . $category) ?>: <?= $t('limits.action') ?>">
                                <?php foreach ($limits['actions'] as $action): ?>
                                    <label class="limits-choice">
                                        <input type="radio" name="<?= $field ?>[action]" value="<?= $e($action) ?>"<?= $rule->getAction() === $action ? ' checked' : '' ?> required />
                                        <span><?= $t('action.' . $action) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="limits-escalation-box">
                        <p class="limits-group--title">
                            <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>
                            <?= $t('limits.repeat_heading') ?>
                        </p>
                        <div class="limits-setting limits-escalation">
                            <div>
                                <span class="limits-rule--name"><?= $t('limits.escalation') ?></span>
                                <p class="limits-setting--hint"><?= $t('limits.escalation_hint') ?></p>
                            </div>
                            <div class="limits-choices is-escalation" role="radiogroup" aria-label="<?= $t('limits.escalation') ?>">
                                <?php foreach ($limits['escalationThresholds'] as $count): ?>
                                    <label class="limits-choice">
                                        <input type="radio" name="escalationAfter" value="<?= (int) $count ?>"<?= $channel->getEscalationAfter() === $count ? ' checked' : '' ?> required />
                                        <span><?= $t('escalation.' . $count) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="limits-setting limits-window">
                            <div>
                                <span class="limits-rule--name"><?= $t('limits.escalation_window') ?></span>
                            </div>
                            <div class="limits-choices is-window" role="radiogroup" aria-label="<?= $t('limits.escalation_window') ?>">
                                <?php foreach ($limits['escalationWindows'] as $minutes): ?>
                                    <label class="limits-choice">
                                        <input type="radio" name="escalationWindowMinutes" value="<?= (int) $minutes ?>"<?= $channel->getEscalationWindowMinutes() === $minutes ? ' checked' : '' ?> required />
                                        <span><?= $t('window.' . $minutes) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="limits-setting limits-timeout">
                            <div>
                                <span class="limits-rule--name"><?= $t('limits.timeout') ?></span>
                                <p class="limits-setting--hint"><?= $t('limits.timeout_hint') ?></p>
                            </div>
                            <div class="limits-choices is-timeout" role="radiogroup" aria-label="<?= $t('limits.timeout') ?>">
                                <?php foreach ($limits['timeoutDurations'] as $seconds): ?>
                                    <label class="limits-choice">
                                        <input type="radio" name="timeoutSeconds" value="<?= (int) $seconds ?>"<?= $channel->getTimeoutSeconds() === $seconds ? ' checked' : '' ?> required />
                                        <span><?= $t('timeout.' . $seconds) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <div class="limits-footer">
                        <p class="limits-hint"><?= $t('check.levels_hint') ?></p>
                        <?php // just saved: a tick replaces the text for a moment ?>
                        <button type="submit" class="panel-button is-primary<?= $isSaved ? ' is-saved' : '' ?>">
                            <span class="panel-button--text"><?= $t('limits.save') ?></span>
                            <i class="fa-solid fa-check panel-button--check" aria-hidden="true"></i>
                        </button>
                    </div>
                    <?php if ($isSaved): ?>
                        <span class="panel-hidden" role="status"><?= $t('limits.saved') ?></span>
                    <?php endif; ?>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php include __DIR__ . '/message-check.html.php'; ?>
