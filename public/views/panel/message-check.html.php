<?php
$stylesheets[] = '/css/panel/message-check.css';
$scripts[] = '/js/panel/message-check.js';
?>

<?php // opened from the top-right trigger button on Limits; asks the model only once opened ?>
<dialog
    id="message-check-dialog"
    class="message-check"
    aria-labelledby="message-check-title"
    data-status-url="/app/model-status"
    data-check-url="/app/check-message"
    data-csrf="<?= $e($csrfToken) ?>"
    data-text-model-ready="<?= $t('check.model.ready') ?>"
    data-text-model-down="<?= $t('check.model.down') ?>"
    data-text-checking="<?= $t('check.checking') ?>"
    data-text-allowed="<?= $t('check.allowed') ?>"
    data-text-breaks="<?= $t('check.breaks') ?>"
    data-text-network="<?= $t('check.error.network') ?>"
    data-text-unexpected="<?= $t('check.error.unexpected') ?>"
>
    <div class="message-check--modal">
        <div class="message-check--head">
            <div class="message-check--head-main">
                <span class="message-check--icon" aria-hidden="true"><i class="fa-solid fa-vial"></i></span>
                <div class="message-check--heading">
                    <h2 id="message-check-title" class="message-check--title"><?= $t('check.title') ?></h2>
                    <p class="message-check--hint"><?= $t('check.hint') ?></p>
                </div>
            </div>
            <button type="button" class="message-check--close" data-message-check-close aria-label="<?= $t('report.close') ?>" title="<?= $t('report.close') ?>">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>

        <div class="message-check--body">
            <div class="message-check--input">
                <form class="message-check--form">
                    <label for="message-check-text" class="message-check--label"><?= $t('check.text') ?></label>
                    <textarea
                        id="message-check-text"
                        name="text"
                        class="message-check--text"
                        rows="3"
                        maxlength="<?= (int) $messageCheck['maxLength'] ?>"
                        placeholder="<?= $t('check.placeholder') ?>"
                        required
                    ></textarea>

                    <div class="message-check--actions">
                        <label class="message-check--field">
                            <span class="message-check--label"><?= $t('check.language') ?></span>
                            <select name="language" class="message-check--language">
                                <?php foreach ($messageCheck['languages'] as $code): ?>
                                    <option value="<?= $e($code) ?>"<?= $code === $messageCheck['language'] ? ' selected' : '' ?>><?= $t('language.' . $code) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <span class="message-check--status" role="status" data-model-status><?= $t('check.model.checking') ?></span>
                        <?php // the script turns it on once the model is ready ?>
                        <button type="submit" class="message-check--submit" disabled><?= $t('check.submit') ?></button>
                    </div>
                </form>

                <p class="message-check--error" role="alert" data-error hidden></p>
            </div>

            <div class="message-check--output">
                <p class="message-check--empty" data-empty><?= $t('check.empty') ?></p>

                <div class="message-check--result" data-result hidden>
                    <table class="message-check--table">
                        <thead>
                            <tr>
                                <th scope="col"><?= $t('check.category') ?></th>
                                <th scope="col"><?= $t('check.score') ?></th>
                                <?php foreach ($messageCheck['levels'] as $level): ?>
                                    <th scope="col" class="message-check--level"><?= $t('level.' . $level) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody data-rows></tbody>
                    </table>
                    <p class="message-check--legend">
                        <span><i class="fa-solid fa-check message-check--allowed" aria-hidden="true"></i> <?= $t('check.allowed') ?></span>
                        <span><i class="fa-solid fa-xmark message-check--breaks" aria-hidden="true"></i> <?= $t('check.breaks') ?></span>
                        <span><?= $t('check.levels_hint') ?></span>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <?php // one row of the table, filled in by the script for every category ?>
    <template data-row-template>
        <tr>
            <th scope="row" data-name></th>
            <td class="message-check--score-cell">
                <span class="message-check--score">
                    <span class="message-check--bar" aria-hidden="true"><span class="message-check--bar-fill" data-bar></span></span>
                    <span class="message-check--percent" data-score></span>
                </span>
            </td>
            <?php foreach ($messageCheck['levels'] as $level): ?>
                <?php // the label is shown next to the mark on a narrow box, where the table has no header row ?>
                <td class="message-check--level" data-level="<?= $e($level) ?>" data-label="<?= $t('level.' . $level) ?>"></td>
            <?php endforeach; ?>
        </tr>
    </template>
</dialog>
