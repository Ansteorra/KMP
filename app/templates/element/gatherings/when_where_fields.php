<?php
declare(strict_types=1);

/**
 * Start, end, event timezone and location for the create forms.
 *
 * @var \App\View\AppView $this
 * @var string|null $startValue Wall-clock start for a rerun, in the event timezone.
 * @var string|null $endValue Wall-clock end for a rerun, in the event timezone.
 */
$startValue = $startValue ?? null;
$endValue = $endValue ?? null;
?>
<div class="row">
    <div class="col-md-6">
        <?= $this->element('quarter_hour_datetime', [
            'field' => 'start_date',
            'label' => __('Start Date & Time'),
            'required' => true,
            'value' => $startValue,
            'inputAttributes' => [
                'data-gathering-form-target' => 'startDate',
                'data-action' => 'change->gathering-form#startDateChanged',
            ],
        ]) ?>
    </div>
    <div class="col-md-6">
        <?= $this->element('quarter_hour_datetime', [
            'field' => 'end_date',
            'label' => __('End Date & Time'),
            'help' => __('Leave blank to use the start time.'),
            'value' => $endValue,
            'inputAttributes' => [
                'data-gathering-form-target' => 'endDate',
                'data-action' => 'change->gathering-form#endDateChanged',
            ],
        ]) ?>
    </div>
</div>
<?= $this->Form->control('timezone', [
    'type' => 'select',
    'options' => $this->Timezone->getTimezoneOptions(),
    'empty' => __('Use your timezone ({0})', $this->Timezone->getUserTimezone()),
    'label' => __('Event Timezone'),
    'help' => __('Choose the timezone where the gathering takes place.'),
]) ?>
<?= $this->element('gatherings/location_field') ?>
