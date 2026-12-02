<?php

/**
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Gathering $gathering
 * @var array<\App\Model\Entity\Branch> $branches
 * @var array<\App\Model\Entity\GatheringType> $gatheringTypes
 * @var bool $lockBranch Whether the branch field should be locked (non-editable)
 * @var int $branchCount Number of branches available to the user
 */

$lockBranch = $lockBranch ?? false;
$branchCount = $branchCount ?? count($branches);
?>
<?php
$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': Edit Gathering - ' . $gathering->name;
$this->KMP->endBlock();
?>

<div class="gatherings form content">
    <?= $this->Form->create($gathering, [
        'data-controller' => 'gathering-form',
        'data-action' => 'submit->gathering-form#validateForm',
    ]) ?>
    <fieldset>
        <legend><?= $this->element('backButton') ?> <?= __('Edit Gathering') ?></legend>

        <div class="mb-3">
            <?= $this->Form->control('name', [
                'required' => true,
                'class' => 'form-control',
                'data-gathering-form-target' => 'name',
            ]) ?>
        </div>

        <div class="row">
            <div class="col-md-6 mb-3">
                <?php if ($lockBranch) : ?>
                    <?= $this->Form->control('branch_id', [
                        'options' => $branches,
                        'empty' => false,
                        'required' => true,
                        'class' => 'form-select',
                        'disabled' => true,
                    ]) ?>
                    <?= $this->Form->hidden('branch_id', ['value' => $gathering->branch_id]) ?>
                    <small class="form-text text-muted">
                        <?= __('Branch cannot be changed based on your permissions.') ?>
                    </small>
                <?php elseif ($branchCount > 1) : ?>
                    <?php
                    $acAttrs = [];
                    if (!empty($gathering->branch_id) && !empty($gathering->branch)) {
                        $acAttrs['data-ac-init-selection-value'] = json_encode([
                            'value' => $gathering->branch_id,
                            'text' => $gathering->branch->name,
                        ]);
                    }
                    echo $this->KMP->comboBoxControl(
                        $this->Form,
                        'branch_name',
                        'branch_id',
                        $branches,
                        __('Branch'),
                        true,
                        false,
                        $acAttrs,
                    );
                    ?>
                <?php else : ?>
                    <?= $this->Form->control('branch_id', [
                        'options' => $branches,
                        'empty' => __('-- Select Branch --'),
                        'required' => true,
                        'class' => 'form-select',
                    ]) ?>
                <?php endif; ?>
            </div>
            <div class="col-md-6 mb-3">
                <?= $this->Form->control('gathering_type_id', [
                    'options' => $gatheringTypes,
                    'empty' => __('-- Select Type --'),
                    'required' => true,
                    'class' => 'form-select',
                    'data-gathering-form-target' => 'gatheringTypeSelect',
                    'data-action' => 'change->gathering-form#gatheringTypeChanged',
                ]) ?>
                <small class="form-text text-muted d-none"
                       data-gathering-form-target="gatheringTypeDescription"></small>
            </div>
        </div>

        <div class="row">
            <div class="col-md-6 mb-3">
                <?= $this->element('quarter_hour_datetime', [
                    'field' => 'start_date',
                    'label' => __('Start Date & Time'),
                    'required' => true,
                    'value' => $this->getRequest()->getData('start_date')
                        ?? $this->Timezone->forInput($gathering->start_date, null, null, $gathering),
                    'help' => __('Times shown in {0}', !empty($gathering->timezone)
                        ? $gathering->timezone : __('your timezone')),
                    'inputAttributes' => [
                        'data-gathering-form-target' => 'startDate',
                        'data-action' => 'change->gathering-form#validateDates',
                    ],
                ]) ?>
            </div>
            <div class="col-md-6 mb-3">
                <?= $this->element('quarter_hour_datetime', [
                    'field' => 'end_date',
                    'label' => __('End Date & Time'),
                    'required' => true,
                    'value' => $this->getRequest()->getData('end_date')
                        ?? $this->Timezone->forInput($gathering->end_date, null, null, $gathering),
                    'help' => __('End date must be on or after start date.'),
                    'inputAttributes' => [
                        'data-gathering-form-target' => 'endDate',
                        'data-action' => 'change->gathering-form#validateDates',
                    ],
                ]) ?>
            </div>
        </div>

        <?= $this->element('gatherings/location_field') ?>

        <div class="mb-3">
            <?= $this->Form->control('timezone', [
                'type' => 'select',
                'options' => $this->Timezone->getTimezoneOptions(),
                'empty' => sprintf('(Use User Timezone: %s)', $this->Timezone->getUserTimezone()),
                'class' => 'form-select',
                'label' => 'Event Timezone',
            ]) ?>
            <small class="form-text text-muted">
                <?= __(
                    'Set the timezone for this event based on its location. '
                    . "If not set, times will display in each user's timezone.",
                ) ?>
            </small>
        </div>
    </fieldset>
    <?= $this->element('gatherings/public_details_form') ?>

    <div class="mt-3">
        <?= $this->Form->button(__('Save Changes'), [
            'class' => 'btn btn-primary',
            'data-gathering-form-target' => 'submitButton',
        ]) ?>
        <?= $this->Html->link(
            __('Cancel'),
            ['action' => 'view', $gathering->public_id],
            ['class' => 'btn btn-secondary'],
        ) ?>
    </div>
    <?= $this->Form->end() ?>
</div>