<?php
declare(strict_types=1);

/**
 * One Guided Setup staff row. Rendered with key `__KEY__` inside a `<template>` for new rows.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $row Row from GatheringWizardForm::staffRows(), or a blank new row.
 * @var array<string, list<string>> $rowErrors Messages keyed by field ('' for the whole row).
 */
$key = (string)$row['key'];
$values = $row['values'] + [
    'role' => '', 'is_steward' => false, 'email' => '', 'phone' => '',
    'contact_notes' => '', 'show_on_public_page' => false,
];
$isExisting = !empty($row['id']);
$prefix = 'wizard-staff-' . $key;
$name = static fn(string $field): string => sprintf('staff[%s][%s]', $key, $field);
$label = $isExisting ? (string)$row['name'] : ((string)($row['name'] ?? '') ?: __('New staff member'));
$fieldError = static function (string $field) use ($rowErrors, $prefix): array {
    $messages = $rowErrors[$field] ?? [];

    return [
        $messages,
        $messages !== [] ? sprintf(' aria-invalid="true" aria-describedby="%s-%s-error"', h($prefix), h($field)) : '',
    ];
};
$rowMessages = $rowErrors[''] ?? [];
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
    <fieldset data-wizard-rows-fields<?= !empty($row['removed']) ? ' disabled hidden' : '' ?>>
        <legend class="h6" data-wizard-rows-legend><?= h($label) ?></legend>
        <?php if ($rowMessages !== []) : ?>
            <div class="alert alert-danger py-2" role="alert">
                <?= h(implode(' ', $rowMessages)) ?>
            </div>
        <?php endif; ?>
        <?php if ($isExisting) : ?>
            <p class="mb-2">
                <?= h((string)$row['name']) ?>
                <?php if (!empty($row['is_member'])) : ?>
                    <span class="text-muted">(<?= __('member') ?>)</span>
                <?php endif; ?>
            </p>
        <?php else : ?>
            <?php [$personErrors] = $fieldError('member_sca_name'); ?>
            <?= $this->KMP->autoCompleteControl(
                $this->Form,
                "staff.$key.member_sca_name",
                "staff.$key.member_public_id",
                $this->Url->build(['controller' => 'Members', 'action' => 'AutoComplete', 'plugin' => null]),
                __('Member or SCA name'),
                true,
                true,
                3,
                ['id' => $prefix . '-member', 'data-action' => 'autocomplete.change->wizard-rows#relabel'],
            ) ?>
            <p class="form-text mt-0" id="<?= h($prefix) ?>-member-help">
                <?= __('Search for a member, or type the SCA name of someone who is not in the system.') ?>
            </p>
            <?php foreach ($personErrors as $message) : ?>
                <div class="invalid-feedback d-block" id="<?= h($prefix) ?>-member_sca_name-error">
                    <?= h($message) ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <div class="row g-3">
            <div class="col-md-6">
                <?php [$roleErrors, $roleAria] = $fieldError('role'); ?>
                <label class="form-label" for="<?= h($prefix) ?>-role"><?= __('Role') ?></label>
                <input type="text" class="form-control<?= $roleErrors ? ' is-invalid' : '' ?>"
                    id="<?= h($prefix) ?>-role" name="<?= h($name('role')) ?>" required maxlength="255"
                    value="<?= h((string)$values['role']) ?>"
                    placeholder="<?= __('e.g., Head Cook, Gate, List Mistress') ?>"<?= $roleAria ?>>
                <?php foreach ($roleErrors as $message) : ?>
                    <div class="invalid-feedback" id="<?= h($prefix) ?>-role-error"><?= h($message) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="col-md-6 d-flex flex-column justify-content-end">
                <div class="form-check">
                    <input type="hidden" name="<?= h($name('is_steward')) ?>" value="0">
                    <input type="checkbox" class="form-check-input" id="<?= h($prefix) ?>-steward"
                        name="<?= h($name('is_steward')) ?>" value="1" data-wizard-rows-steward
                        data-action="change->wizard-rows#stewardChanged"<?= $values['is_steward'] ? ' checked' : '' ?>
                        aria-describedby="<?= h($prefix) ?>-steward-help">
                    <label class="form-check-label" for="<?= h($prefix) ?>-steward"><?= __('Steward') ?></label>
                </div>
                <p class="form-text mt-0 mb-1" id="<?= h($prefix) ?>-steward-help">
                    <?= __('Stewards always appear on the public page and need an email or phone number.') ?>
                </p>
                <div class="form-check">
                    <input type="hidden" name="<?= h($name('show_on_public_page')) ?>" value="0">
                    <input type="checkbox" class="form-check-input" id="<?= h($prefix) ?>-public"
                        name="<?= h($name('show_on_public_page')) ?>" value="1" data-wizard-rows-public
                        <?= $values['show_on_public_page'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="<?= h($prefix) ?>-public">
                        <?= __('Show on the public gathering page') ?>
                    </label>
                </div>
            </div>
            <div class="col-md-6">
                <?php [$emailErrors, $emailAria] = $fieldError('email'); ?>
                <label class="form-label" for="<?= h($prefix) ?>-email"><?= __('Email') ?></label>
                <input type="email" class="form-control<?= $emailErrors ? ' is-invalid' : '' ?>"
                    id="<?= h($prefix) ?>-email" name="<?= h($name('email')) ?>" maxlength="255"
                    value="<?= h((string)$values['email']) ?>" autocomplete="off"<?= $emailAria ?>>
                <?php foreach ($emailErrors as $message) : ?>
                    <div class="invalid-feedback" id="<?= h($prefix) ?>-email-error"><?= h($message) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="col-md-6">
                <?php [$phoneErrors, $phoneAria] = $fieldError('phone'); ?>
                <label class="form-label" for="<?= h($prefix) ?>-phone"><?= __('Phone') ?></label>
                <input type="tel" class="form-control<?= $phoneErrors ? ' is-invalid' : '' ?>"
                    id="<?= h($prefix) ?>-phone" name="<?= h($name('phone')) ?>" maxlength="50"
                    value="<?= h((string)$values['phone']) ?>" autocomplete="off"<?= $phoneAria ?>>
                <?php foreach ($phoneErrors as $message) : ?>
                    <div class="invalid-feedback" id="<?= h($prefix) ?>-phone-error"><?= h($message) ?></div>
                <?php endforeach; ?>
            </div>
            <div class="col-12">
                <label class="form-label" for="<?= h($prefix) ?>-notes"><?= __('Contact notes') ?></label>
                <textarea class="form-control" id="<?= h($prefix) ?>-notes" rows="2"
                    name="<?= h($name('contact_notes')) ?>"
                    placeholder="<?= __('e.g., Text only, no calls after 9 PM') ?>"><?=
                        h((string)$values['contact_notes']) ?></textarea>
            </div>
        </div>
        <?php if (!$isExisting) : ?>
            <p class="form-text">
                <?= __('A member steward left without contact details gets the email and phone from their '
                    . 'member record if you are allowed to see them; otherwise enter an email or phone number.') ?>
            </p>
        <?php endif; ?>
        <div class="text-end mt-2">
            <button type="button" class="btn btn-outline-secondary btn-sm"
                data-action="wizard-rows#remove" data-wizard-rows-remove>
                <?= __('Remove') ?> <span class="visually-hidden" data-wizard-rows-name><?= h($label) ?></span>
            </button>
        </div>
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
</div>
