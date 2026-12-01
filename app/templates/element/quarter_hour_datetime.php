<?php
declare(strict_types=1);

/**
 * Date plus quarter-hour time controls that submit one `Y-m-d\TH:i` field.
 *
 * Other controllers keep targeting the submitted hidden field through `inputAttributes`;
 * it emits `change` whenever the visible choices form a new value.
 *
 * @var \App\View\AppView $this
 * @var string $field Submitted field name
 * @var string $label Group label
 * @var bool|null $required Whether a date and time are required
 * @var mixed $value Initial `Y-m-d\TH:i` value or date object; defaults to the form source value
 * @var string|null $help Help text below the controls
 * @var string|null $idPrefix Document-unique ID prefix
 * @var array<string, mixed>|null $inputAttributes Attributes for the submitted hidden field
 * @var string|null $timeLabel Label for the time select (defaults to "Time")
 * @var string|null $trailing Pre-rendered, labeled control shown as a third column in the same group
 */
$required = $required ?? false;
$timeLabel = $timeLabel ?? __('Time');
$trailing = $trailing ?? null;
$columns = $trailing !== null ? ['col-sm-5', 'col-sm-3', 'col-sm-4'] : ['col-sm-7', 'col-sm-5'];
$help = $help ?? null;
$id = $idPrefix ?? str_replace('_', '-', $field);
$parts = $this->Timezone->dateTimeInputParts($value ?? $this->Form->getSourceValue($field));
$hasError = $this->Form->isFieldError($field);
$describedBy = implode(' ', array_filter([$help ? $id . '-help' : null, $hasError ? $id . '-error' : null]));
$controlAttributes = static fn(string $target): string => sprintf(
    'id="%s-%s" data-quarter-hour-datetime-target="%s" data-action="change->quarter-hour-datetime#compose"%s%s%s',
    h($id),
    $target,
    $target,
    $required ? ' required' : '',
    $describedBy ? ' aria-describedby="' . h($describedBy) . '"' : '',
    $hasError ? ' aria-invalid="true"' : '',
);
?>
<fieldset class="mb-3" data-controller="quarter-hour-datetime" data-datetime-field="<?= h($field) ?>"
    data-quarter-hour-datetime-required-value="<?= $required ? 'true' : 'false' ?>">
    <legend class="form-label fs-6 mb-1">
        <?= h($label) ?>
        <?php if ($required) : ?>
            <span class="visually-hidden"><?= __('(required)') ?></span>
        <?php endif; ?>
    </legend>
    <div class="row g-2">
        <div class="<?= $columns[0] ?>">
            <label class="form-label small mb-1" for="<?= h($id) ?>-date"><?= __('Date') ?></label>
            <input type="date" class="form-control<?= $hasError ? ' is-invalid' : '' ?>"
                value="<?= h($parts['date']) ?>" <?= $controlAttributes('date') ?>>
        </div>
        <div class="<?= $columns[1] ?>">
            <label class="form-label small mb-1" for="<?= h($id) ?>-time"><?= h($timeLabel) ?></label>
            <select class="form-select<?= $hasError ? ' is-invalid' : '' ?>" <?= $controlAttributes('time') ?>>
                <option value=""><?= __('Choose a time') ?></option>
                <?php foreach ($this->Timezone->quarterHourOptions($parts['time'] ?: null) as $time => $timeLabel) : ?>
                    <option value="<?= h($time) ?>"<?= $time === $parts['time'] ? ' selected' : '' ?>>
                        <?= h($timeLabel) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($trailing !== null) : ?>
            <div class="<?= $columns[2] ?>"><?= $trailing ?></div>
        <?php endif; ?>
    </div>
    <?= $this->Form->hidden($field, [
        'id' => $id . '-value',
        'value' => $parts['date'] && $parts['time'] ? $parts['date'] . 'T' . $parts['time'] : '',
        'data-quarter-hour-datetime-target' => 'value',
    ] + ($inputAttributes ?? [])) ?>
    <?php if ($help) : ?>
        <p class="form-text mb-0" id="<?= h($id) ?>-help"><?= h($help) ?></p>
    <?php endif; ?>
    <?php if ($hasError) : ?>
        <div class="invalid-feedback d-block" id="<?= h($id) ?>-error">
            <?= h(implode(' ', (array)$this->Form->getContext()->error($field))) ?>
        </div>
    <?php endif; ?>
</fieldset>
