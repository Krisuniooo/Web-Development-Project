<?php
$stylesheets[] = '/css/panel/bugs.css';
$scripts[] = '/js/panel/bugs.js';
$bugReturnPath = is_string($_SERVER['REQUEST_URI'] ?? null) && str_starts_with($_SERVER['REQUEST_URI'], '/app')
    ? $_SERVER['REQUEST_URI']
    : '/app';
?>

<dialog id="bug-report-dialog" class="bugs-dialog" aria-labelledby="bugs-dialog-title">
    <div class="bugs-modal">
        <div class="bugs-modal--head">
            <div class="bugs-modal--heading">
                <span class="panel-card--icon" aria-hidden="true"><i class="fa-solid fa-bug"></i></span>
                <h2 id="bugs-dialog-title" class="panel-card--name"><?= $t('nav.bugs') ?></h2>
            </div>
            <button
                type="button"
                class="bugs-modal--close"
                data-bug-close
                aria-label="<?= $t('report.close') ?>"
                title="<?= $t('report.close') ?>"
            >
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>

        <p class="bugs-modal--lead"><?= $t('bugs.lead') ?></p>

        <form
            method="post"
            action="/app/bugs"
            enctype="multipart/form-data"
            class="bugs-form"
            data-max-bytes="<?= (int) $maxUploadBytes ?>"
            data-error-size="<?= $t('bugs.error.too_large') ?>"
            data-error-type="<?= $t('bugs.error.invalid_type') ?>"
        >
            <input type="hidden" name="csrf" value="<?= $e($csrfToken) ?>" />
            <input type="hidden" name="return" value="<?= $e($bugReturnPath) ?>" />

            <div class="bugs-field">
                <label for="bug-title" class="bugs-field--label"><?= $t('bugs.field.title') ?></label>
                <input
                    id="bug-title"
                    name="title"
                    type="text"
                    class="bugs-input"
                    required
                    minlength="3"
                    maxlength="120"
                    placeholder="<?= $t('bugs.field.title_placeholder') ?>"
                />
            </div>

            <div class="bugs-field">
                <label for="bug-description" class="bugs-field--label"><?= $t('bugs.field.description') ?></label>
                <textarea
                    id="bug-description"
                    name="description"
                    class="bugs-textarea"
                    rows="4"
                    required
                    minlength="10"
                    maxlength="2000"
                    placeholder="<?= $t('bugs.field.description_placeholder') ?>"
                ></textarea>
            </div>

            <div class="bugs-field">
                <label for="bug-screenshot" class="bugs-field--label"><?= $t('bugs.field.screenshot') ?></label>
                <div class="bugs-upload">
                    <input
                        id="bug-screenshot"
                        name="screenshot"
                        type="file"
                        class="bugs-upload--input"
                        accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp"
                    />
                    <div class="bugs-upload--meta" data-file-meta hidden>
                        <span class="bugs-upload--file" data-file-name></span>
                        <button type="button" class="bugs-upload--clear" data-file-clear>
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                            <?= $t('bugs.field.clear_file') ?>
                        </button>
                    </div>
                    <p class="bugs-upload--error" data-file-error role="alert" hidden></p>
                </div>
                <p class="bugs-upload--hint"><?= $t('bugs.form.hint') ?></p>
            </div>

            <div class="bugs-form--footer">
                <p class="bugs-form--note"><?= $t('bugs.field.file_hint') ?></p>
                <div class="bugs-form--actions">
                    <button type="button" class="panel-button is-quiet" data-bug-close><?= $t('report.close') ?></button>
                    <button type="submit" class="panel-button is-primary" data-bug-submit>
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                        <?= $t('bugs.submit') ?>
                    </button>
                </div>
            </div>
        </form>
    </div>
</dialog>
