<?php
declare(strict_types=1);

/**
 * One Guided Setup schedule row. Rendered with key `__KEY__` inside a `<template>` for new rows.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $row Row from GatheringWizardForm::scheduleRows(), or a blank new row.
 * @var array<int, string> $activityOptions Activity names keyed by ID for the initial choices.
 * @var bool $allowOther Whether Other entries may be scheduled.
 * @var array<string, list<string>> $rowErrors Messages keyed by field ('' for the whole row).
 */
$key = (string)$row['key'];
$values = $row['values'] + [
    'activity' => '', 'start' => '', 'duration' => '60', 'title' => '', 'description' => '', 'pre_register' => false,
];
$isExisting = !empty($row['id']);
$placed = !empty($row['placed']);
$readOnly = $row['readOnly'] ?? null;
$prefix = 'wizard-schedule-' . $key;
$name = static fn(string $field): string => sprintf('schedule[%s][%s]', $key, $field);
$label = (string)$values['title'] !== '' ? (string)$values['title'] : __('New schedule entry');
$durationOptions = [];
foreach (range(15, 240, 15) as $minutes) {
    $durationOptions[(string)$minutes] = $minutes < 60
        ? __('{0} minutes', $minutes)
        : ($minutes % 60 === 0
            ? __n('{0} hour', '{0} hours', intdiv($minutes, 60), intdiv($minutes, 60))
            : __('{0} hr {1} min', intdiv($minutes, 60), $minutes % 60));
}
if ($values['duration'] === 'existing') {
    $durationOptions = ['existing' => __('Keep current end')] + $durationOptions;
}
$durationOptions['other'] = __('No set end time');
$fieldError = static function (string $field) use ($rowErrors, $prefix): array {
    $messages = $rowErrors[$field] ?? [];

    return [
        $messages,
        $messages !== [] ? sprintf(' aria-invalid="true" aria-describedby="%s-%s-error"', h($prefix), h($field)) : '',
    ];
};
$rowMessages = $rowErrors[''] ?? [];
$activityName = $values['activity'] === 'other'
    ? __('Other')
    : (string)($activityOptions[(int)$values['activity']] ?? '');
?>
<div class="border rounded p-3 mb-3" data-wizard-rows-target="row" data-row-key="<?= h($key) ?>"
    data-row-existing="<?= $isExisting ? 'true' : 'false' ?>" data-row-label="<?= h($label) ?>"
    data-row-removed="<?= !empty($row['removed']) ? 'true' : 'false' ?>">
    <input type="hidden" name="<?= h($name('id')) ?>" value="<?= h((string)($row['id'] ?? '')) ?>">
    <?php if ($isExisting) : ?>
        <input type="hidden" name="<?= h($name('modified')) ?>" value="<?= h((string)$row['modified']) ?>">
        <input type="hidden" name="<?= h($name('fingerprint')) ?>" value="<?= h((string)$row['fingerprint']) ?>">
    <?php endif; ?>
    <input type="hidden" name="<?= h($name('removed')) ?>" value="<?= !empty($row['removed']) ? '1' : '0' ?>"
        data-wizard-rows-removed>
    <?php if ($readOnly !== null) : ?>
        <?php foreach (['activity', 'start', 'duration', 'title', 'description'] as $field) : ?>
            <input type="hidden" name="<?= h($name($field)) ?>" value="<?= h((string)$values[$field]) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="<?= h($name('pre_register')) ?>" value="<?= $values['pre_register'] ? '1' : '0' ?>">
        <p class="h6 mb-1"><?= h($label) ?></p>
        <p class="mb-1"><?= h($activityName) ?> · <?= h(str_replace('T', ' ', (string)$values['start'])) ?></p>
        <p class="form-text mb-0"><?= h($readOnly) ?></p>
    <?php else : ?>
    <fieldset data-wizard-rows-fields<?= !empty($row['removed']) ? ' disabled hidden' : '' ?>>
        <legend class="h6" data-wizard-rows-legend><?= h($label) ?></legend>
        <?php if ($rowMessages !== []) : ?>
            <div class="alert alert-danger py-2" role="alert"><?= h(implode(' ', $rowMessages)) ?></div>
        <?php endif; ?>
        <div class="row g-3">
            <div class="col-md-6">
                <?php [$activityErrors, $activityAria] = $fieldError('gathering_activity_id'); ?>
                <label class="form-label" for="<?= h($prefix) ?>-activity"><?= __('Activity') ?></label>
                <?php if ($placed) : ?>
                    <input type="hidden" name="<?= h($name('activity')) ?>"
                        value="<?= h((string)$values['activity']) ?>">
                    <input type="text" class="form-control" id="<?= h($prefix) ?>-activity" readonly
                        value="<?= h($activityName) ?>" aria-describedby="<?= h($prefix) ?>-placed">
                <?php else : ?>
                    <select class="form-select<?= $activityErrors ? ' is-invalid' : '' ?>"
                        id="<?= h($prefix) ?>-activity"
                        name="<?= h($name('activity')) ?>" required data-wizard-schedule-activity
                        data-selected="<?= h((string)$values['activity']) ?>"<?= $activityAria ?>>
                        <option value=""><?= __('Choose an activity') ?></option>
                        <?php foreach ($activityOptions as $activityId => $activityLabel) : ?>
                            <?php $isSelected = (string)$activityId === (string)$values['activity']; ?>
                            <option value="<?= (int)$activityId ?>"<?= $isSelected ? ' selected' : '' ?>>
                                <?= h($activityLabel) ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($allowOther || $values['activity'] === 'other') : ?>
                            <option value="other"<?= $values['activity'] === 'other' ? ' selected' : '' ?>>
                                <?= __('Other') ?>
                            </option>
                        <?php endif; ?>
                    </select>
                <?php endif; ?>
                <?php foreach ($activityErrors as $message) : ?>
                    <div class="invalid-feedback d-block" id="<?= h($prefix) ?>-gathering_activity_id-error">
                        <?= h($message) ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="col-md-6">
                <?php [$titleErrors, $titleAria] = $fieldError('display_title'); ?>
                <label class="form-label" for="<?= h($prefix) ?>-title"><?= __('Title') ?></label>
                <input type="text" class="form-control<?= $titleErrors ? ' is-invalid' : '' ?>"
                    id="<?= h($prefix) ?>-title"
                    name="<?= h($name('title')) ?>" required maxlength="255" value="<?= h((string)$values['title']) ?>"
                    data-action="input->wizard-rows#relabel" data-wizard-rows-title
                    placeholder="<?= __('e.g., Opening Court, Heavy Tournament') ?>"<?= $titleAria ?>>
                <?php foreach ($titleErrors as $message) : ?>
                    <div class="invalid-feedback" id="<?= h($prefix) ?>-display_title-error"><?= h($message) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="col-12">
                <?php ob_start(); ?>
                <label class="form-label small mb-1" for="<?= h($prefix) ?>-duration"><?= __('Duration') ?></label>
                <select class="form-select" id="<?= h($prefix) ?>-duration" name="<?= h($name('duration')) ?>">
                    <?php foreach ($durationOptions as $value => $optionLabel) : ?>
                        <?php $isSelected = (string)$value === (string)$values['duration']; ?>
                        <option value="<?= h((string)$value) ?>"<?= $isSelected ? ' selected' : '' ?>>
                            <?= h($optionLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php $durationControl = (string)ob_get_clean(); ?>
                <?= $this->element('quarter_hour_datetime', [
                    'field' => "schedule.$key.start",
                    'label' => __('Scheduled time frame'),
                    'timeLabel' => __('Start time'),
                    'required' => true,
                    'value' => (string)$values['start'] !== '' ? (string)$values['start'] : null,
                    'idPrefix' => $prefix . '-start',
                    'help' => __('In the event timezone, within the gathering\'s dates and times.'),
                    'inputAttributes' => ['data-wizard-schedule-start' => true],
                    'trailing' => $durationControl,
                ]) ?>
                <?php foreach (($rowErrors['start_datetime'] ?? []) as $message) : ?>
                    <div class="invalid-feedback d-block"><?= h($message) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="col-12">
                <label class="form-label" for="<?= h($prefix) ?>-description">
                    <?= __('Description (optional)') ?>
                </label>
                <textarea class="form-control" id="<?= h($prefix) ?>-description" rows="2"
                    name="<?= h($name('description')) ?>"><?= h((string)$values['description']) ?></textarea>
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input type="hidden" name="<?= h($name('pre_register')) ?>" value="0">
                    <input type="checkbox" class="form-check-input" id="<?= h($prefix) ?>-preregister"
                        name="<?= h($name('pre_register')) ?>" value="1"<?=
                            $values['pre_register'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="<?= h($prefix) ?>-preregister">
                        <?= __('Attendees can pre-register for this activity') ?>
                    </label>
                </div>
            </div>
        </div>
        <?php if ($placed) : ?>
            <p class="form-text" id="<?= h($prefix) ?>-placed">
                <?= __('Award court placements use this entry, '
                    . 'so its activity cannot change and it cannot be removed here.') ?>
            </p>
        <?php else : ?>
            <div class="text-end mt-2">
                <button type="button" class="btn btn-outline-secondary btn-sm"
                    data-action="wizard-rows#remove">
                    <?= __('Remove') ?> <span class="visually-hidden" data-wizard-rows-name><?= h($label) ?></span>
                </button>
            </div>
        <?php endif; ?>
    </fieldset>
    <div data-wizard-rows-removal<?= empty($row['removed']) ? ' hidden' : '' ?>>
        <div class="d-flex align-items-center gap-2">
            <span><?= __('Will be removed:') ?> <strong data-wizard-rows-name><?= h($label) ?></strong></span>
            <button type="button" class="btn btn-link btn-sm" data-action="wizard-rows#undo">
                <?= __('Undo') ?>
                <span class="visually-hidden">
                    <?= __('removal of') ?> <span data-wizard-rows-name><?= h($label) ?></span>
                </span>
            </button>
        </div>
    </div>
    <?php endif; ?>
</div>
